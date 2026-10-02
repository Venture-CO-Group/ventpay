<?php

declare(strict_types=1);

namespace App\Modules\Metering\Infrastructure;

use App\Modules\Metering\Domain\Contracts\UsageRecords;
use App\Modules\Metering\Domain\ReferenceDigest;
use App\Modules\Metering\Domain\UnknownMeter;
use App\Modules\Metering\Domain\UsageRecord;
use App\Modules\Metering\Domain\UsageReferenceReused;
use App\Modules\Platform\Domain\Contracts\AuditLog;
use App\Modules\Platform\Domain\Contracts\CurrentActor;
use App\Modules\Platform\Domain\Contracts\Reasons;
use App\Modules\Platform\Domain\Contracts\TenantContext;
use Illuminate\Database\DatabaseManager;
use Illuminate\Database\Query\Builder;
use Illuminate\Database\Query\JoinClause;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Date;
use Illuminate\Support\Str;
use InvalidArgumentException;
use RuntimeException;

/**
 * Usage, written down (specifikáció 3.4, 17).
 *
 * Two things carry the weight. The reference is unique per meter, enforced by
 * the index rather than by a check, because the reporter is somebody else's
 * service and everything out there retries — two concurrent reports of the
 * same batch both see "no row yet", and only the database can decide between
 * them. And a record knows which document billed it, rather than the run
 * asking "what happened between these dates": a report that arrives after its
 * own period was invoiced would otherwise be billed twice or never, depending
 * on which end of the range somebody wrote.
 */
final readonly class DatabaseUsageRecords implements UsageRecords
{
    /**
     * The same ceiling the schema carries. Far above any real meter, and far
     * enough below the 64-bit range that a unit price under about nine million
     * minor units can still multiply by it — which is every price anybody has.
     */
    private const MAX_QUANTITY = 1_000_000_000_000;

    /**
     * What a redacted reference begins with. A reporter may not send it.
     */
    public const REDACTED_PREFIX = '[retention]';

    public function __construct(
        private DatabaseManager $database,
        private TenantContext $tenants,
        private AuditLog $audit,
        private CurrentActor $actors,
        private ReferenceDigest $digests,
        private Reasons $reasons,
    ) {}

    public function defineMeter(string $key, string $unit, string $aggregation = 'sum'): void
    {
        $key = trim($key);

        if ($key === '') {
            throw new InvalidArgumentException('A meter needs a key.');
        }

        if (! in_array($aggregation, ['sum', 'max', 'last'], true)) {
            throw new InvalidArgumentException("Unknown aggregation '{$aggregation}'.");
        }

        $now = Date::now();

        try {
            // On a savepoint: the caller is usually inside a transaction, and
            // a failed insert aborts the whole of it in PostgreSQL.
            $this->database->connection()->transaction(fn () => $this->meters()->insert([
                'id' => (string) Str::uuid(),
                'tenant_id' => $this->tenants->id(),
                'key' => $key,
                'unit' => $unit,
                'aggregation' => $aggregation,
                'created_at' => $now,
                'updated_at' => $now,
            ]));
        } catch (UniqueConstraintViolationException) {
            // Already defined. Defining it again is how a deployment script
            // works — but defining it DIFFERENTLY is not idempotence, it is a
            // change that silently did not happen. A script switching a meter
            // from `sum` to `max` would believe it had, and every invoice
            // after it would still be added up.
            $existing = $this->meters()->where('key', $key)->first();

            if ($existing !== null
                && ((string) $existing->aggregation !== $aggregation || (string) $existing->unit !== $unit)) {
                throw new InvalidArgumentException(sprintf(
                    'Meter %s already exists as %s/%s; redefining it as %s/%s would silently re-price '
                    .'every unbilled record behind it.',
                    $key,
                    $existing->unit,
                    $existing->aggregation,
                    $unit,
                    $aggregation,
                ));
            }
        }
    }

    public function record(
        string $subscriptionId,
        string $meterKey,
        int $quantity,
        Carbon $occurredAt,
        string $reference,
    ): UsageRecord {
        $meterKey = trim($meterKey);
        $reference = trim($reference);

        if ($quantity > self::MAX_QUANTITY) {
            // The ceiling where the floor is. The HTTP validator catches this
            // on the request path; a future importer or batch loader coming in
            // through the contract would otherwise meet a raw QueryException
            // from the CHECK, which says nothing a caller can act on.
            throw new InvalidArgumentException(
                'A usage report of more than '.self::MAX_QUANTITY.' units cannot be priced.'
            );
        }

        if ($quantity <= 0) {
            // Zero is not a report, it is the absence of one, and a negative
            // would be a correction — which this table cannot express, because
            // it is append-only and a correction has to be visible as its own
            // row with its own reason.
            throw new InvalidArgumentException('A usage report counts something; the quantity must be positive.');
        }

        if ($reference === '') {
            // Without a reference there is no idempotency, and the reporter
            // retries. A caller with nothing to name the batch by has not
            // decided what it is reporting.
            throw new InvalidArgumentException('A usage report needs a reference that names the batch.');
        }

        if (! $this->meters()->where('key', $meterKey)->exists()) {
            throw new UnknownMeter($meterKey);
        }

        if (str_starts_with($reference, self::REDACTED_PREFIX)) {
            // A reporter naming its batch `[retention]-…` would opt itself out
            // of the redaction sweep, which selects on exactly that prefix —
            // and so keep somebody's string in our tables for ever. Refused
            // where the name is chosen, not where the sweep runs.
            throw new InvalidArgumentException(
                'A usage reference may not begin with '.self::REDACTED_PREFIX.'.'
            );
        }

        $tenantId = $this->tenants->id();

        if ($tenantId !== strtolower($tenantId)) {
            // `ReferenceDigest` signs what it is handed, which is right — a KAT
            // vector pins the construction, not the caller's hygiene. So the
            // caller has to hand it the canonical spelling, and a uuid has more
            // than one. `TenantContext::bind()` canonicalises today; a future
            // implementation or a test double that does not would silently give
            // one batch two identities and bill it twice. Loud instead.
            throw new RuntimeException(
                'The bound tenant id is not in its canonical lowercase form; a usage identity '
                .'derived from it would not match the one already stored.'
            );
        }
        // Every configured key's spelling of this identity. Not just the
        // current one: a report made before a rotation has to be recognised
        // afterwards, and a redacted reference can never be re-digested.
        $digests = $this->digests->underEveryKey($tenantId, $meterKey, $reference);

        $existing = $this->existingReport($meterKey, $digests);

        if ($existing !== null) {
            return $this->sameReportOrRefuse($existing, $subscriptionId, $quantity, $reference);
        }

        $id = (string) Str::uuid();
        $now = Date::now();

        try {
            $this->database->connection()->transaction(function () use ($id, $tenantId, $subscriptionId, $meterKey, $quantity, $occurredAt, $now, $reference, $digests): void {
                $this->records()->insert([
                    'id' => $id,
                    'tenant_id' => $tenantId,
                    'subscription_id' => $subscriptionId,
                    'meter_key' => $meterKey,
                    'quantity' => $quantity,
                    // When it happened, and when we heard. Two columns because a
                    // report can arrive after its period was invoiced, and "which
                    // period is this" and "could we have known" are different
                    // questions.
                    'occurred_at' => $occurredAt,
                    'recorded_at' => $now,
                    'reference' => $reference,
                ]);

                // The identity, which never changes — so the plaintext above
                // can be redacted without freeing the batch to be billed
                // again. One row per distinct SPELLING, because two keys spell
                // the same identity two ways and both spellings have to land
                // in the same unique index: otherwise a process that knows
                // only the older key writes the batch a second time.
                //
                // Per spelling, not per slot: two slots holding the same
                // secret spell it identically, and inserting that twice made
                // the statement collide with ITSELF on the unique index — an
                // operator pasting a secret into the next slot, which is the
                // first half of every rotation, took the endpoint down.
                $spellings = $this->oneRowPerSpelling($digests);

                $this->digestRows()->insert(array_map(
                    fn (string $digest, string $keyId): array => [
                        'tenant_id' => $tenantId,
                        'meter_key' => $meterKey,
                        'digest_key_id' => $keyId,
                        'reference_digest' => $digest,
                        'usage_record_id' => $id,
                        'created_at' => $now,
                    ],
                    array_keys($spellings),
                    array_values($spellings),
                ));
            });
        } catch (UniqueConstraintViolationException) {
            // Two reports of the same batch at once. The index decided; this
            // one reads back what the winner wrote rather than billing twice.
            $winner = $this->existingReport($meterKey, $digests);

            if ($winner === null) {
                // The reference itself is NOT in the message. It is a name the
                // reporter chose, and reporters put e-mail addresses and
                // usernames in such fields — which would land in an error log
                // with no retention rule of its own.
                throw new RuntimeException(
                    "A usage reference for meter {$meterKey} collided with a row that is not there."
                );
            }

            return $this->sameReportOrRefuse($winner, $subscriptionId, $quantity, $reference);
        }

        return new UsageRecord($id, $subscriptionId, $meterKey, $quantity, $occurredAt, $reference);
    }

    public function unbilledFor(string $subscriptionId, ?Carbon $from = null, ?Carbon $upTo = null): array
    {
        $aggregations = $this->meters()->pluck('aggregation', 'key');

        $rows = $this->records()
            ->where('subscription_id', $subscriptionId)
            ->whereNull('billed_on_document_id')
            ->whereNull('voided_at')
            // The upper bound, and it has to be here. A run never fires
            // exactly on the period boundary, so without it every metered
            // invoice would carry a slice of the NEXT period — with the last
            // period's dates and a tax point earlier than the usage it
            // charges for.
            ->when($upTo !== null, fn (Builder $q) => $q->where('occurred_at', '<=', $upTo))
            ->orderBy('meter_key')
            ->orderBy('occurred_at')
            // The monotonic sequence, not the id. `occurred_at` is
            // `timestamp(0)` — two readings in the same second are
            // indistinguishable by it — and the id is a random uuid, so `last`
            // was picking whichever uuid happened to sort first. Measured:
            // 10, 20 and 30 at the same moment returned 20.
            ->orderBy('sequence')
            ->get();

        /** @var array<string, array{quantity: list<int>, record_ids: list<string>}> $byMeter */
        $byMeter = [];

        foreach ($rows as $row) {
            $key = (string) $row->meter_key;
            $aggregation = (string) ($aggregations[$key] ?? 'sum');

            if ($aggregation !== 'sum'
                && $from !== null
                && Carbon::parse((string) $row->occurred_at)->lessThan($from)) {
                // A gauge reading from a period that has already been
                // invoiced. Rolled into this window it would become this
                // month's peak — a high-water mark this month never had, on a
                // fiscal document. Measured: 120, then a late 200, then 50
                // billed 320 where the right answer was 250. It stays
                // unbilled, and `lateGaugeReadingsFor()` is what says so.
                continue;
            }

            $byMeter[$key]['quantity'][] = (int) $row->quantity;
            $byMeter[$key]['record_ids'][] = (string) $row->id;
        }

        $totals = [];

        foreach ($byMeter as $key => $meter) {
            $quantities = $meter['quantity'];

            $totals[$key] = [
                'quantity' => match ((string) ($aggregations[$key] ?? 'sum')) {
                    // The highest single reading in the window: a gauge, like
                    // peak seats or peak storage, where the customer pays for
                    // the worst moment rather than for the sum of moments.
                    'max' => max($quantities),
                    // The last reading stands for the window, ordered by when
                    // it happened — a level, not a count.
                    'last' => $quantities[count($quantities) - 1],
                    default => array_sum($quantities),
                },
                // Every row that went into the number, named. A `max` or a
                // `last` still consumes the readings it chose between: they
                // have been accounted for, and leaving them unbilled would
                // make them count again next period against a different peak.
                'record_ids' => $meter['record_ids'],
            ];
        }

        return $totals;
    }

    public function lateGaugeReadingsFor(string $subscriptionId, Carbon $windowStart): array
    {
        $additive = $this->meters()->where('aggregation', 'sum')->pluck('key')->all();

        $rows = $this->records()
            ->where('subscription_id', $subscriptionId)
            ->whereNull('billed_on_document_id')
            ->whereNull('voided_at')
            ->where('occurred_at', '<', $windowStart)
            ->when($additive !== [], fn (Builder $q) => $q->whereNotIn('meter_key', $additive))
            ->orderBy('sequence')
            ->get();

        return $rows->map(fn (object $row): UsageRecord => new UsageRecord(
            id: (string) $row->id,
            subscriptionId: (string) $row->subscription_id,
            meterKey: (string) $row->meter_key,
            quantity: (int) $row->quantity,
            occurredAt: Carbon::parse((string) $row->occurred_at),
            reference: (string) $row->reference,
        ))->all();
    }

    public function markBilled(array $recordIds, string $documentId): int
    {
        if ($recordIds === []) {
            return 0;
        }

        // By id, not by predicate. A predicate would also catch whatever
        // committed between the caller's read and this write — rows stamped
        // with a document whose lines do not include them, which is money that
        // can never be billed again and a broken evidence chain besides.
        // Measured: five hundred units reported mid-run vanished exactly this
        // way.
        return $this->records()
            ->whereIn('id', $recordIds)
            ->whereNull('billed_on_document_id')
            ->update(['billed_on_document_id' => $documentId]);
    }

    public function void(string $recordId, string $reason): void
    {
        $reason = trim($reason);

        if ($reason === '') {
            // A void with no reason is a number that changed and nobody can
            // say why — which is the thing this table exists to prevent.
            throw new InvalidArgumentException('Voiding a usage report needs a reason.');
        }

        $row = $this->records()->where('id', $recordId)->first();

        if ($row === null) {
            throw new InvalidArgumentException("No usage record {$recordId} in this tenant.");
        }

        if ($row->billed_on_document_id !== null) {
            // It is on an invoice. Taking it out of the reckoning now would
            // leave the document claiming a quantity the evidence no longer
            // supports; a billed mistake is corrected with a credit note, not
            // by editing what it was made of.
            throw new InvalidArgumentException(
                "Usage record {$recordId} has already been billed; correct it with a credit note."
            );
        }

        // One transaction (coordinator SHOULD, PR #105 follow-up): three
        // writes — the row, the reason, the audit line — none of which may
        // survive alone. A failed audit write used to leave the row voided
        // and the reason stored with nothing pointing at it; now all three
        // go down together.
        $this->database->connection()->transaction(function () use ($recordId, $reason, $row): void {
            $this->records()->where('id', $recordId)->update([
                'voided_at' => Date::now(),
                'void_reason' => $reason,
            ]);

            // The reference only (HUMAN-QUEUE #72 extension, found via the
            // coordinator's source sweep for free text reaching `AuditLog`):
            // the text itself stays exactly where it already lived, on
            // `usage_records.void_reason` — this changes only what goes into
            // the append-only trail beside it, never the column.
            $reasonRef = $this->reasons->store('usage_record', $recordId, 'usage_record.voided', $reason);

            $this->audit->record(
                action: 'usage_record.voided',
                resourceType: 'usage_record',
                resourceId: $recordId,
                actor: $this->actors->actor(),
                changes: [
                    'meter_key' => (string) $row->meter_key,
                    'quantity' => (int) $row->quantity,
                    'reason_ref' => $reasonRef,
                ],
            );
        });
    }

    /**
     * The record this reference already has — if it is the same report.
     *
     * The same reference for a different subscription or a different quantity
     * is a programmer error, and answering it with the earlier record would
     * bill nobody for the second batch.
     */
    private function sameReportOrRefuse(
        object $existing,
        string $subscriptionId,
        int $quantity,
        string $reference,
    ): UsageRecord {
        if ((string) $existing->subscription_id !== $subscriptionId) {
            throw new UsageReferenceReused($reference, 'another subscription');
        }

        if ((int) $existing->quantity !== $quantity) {
            throw new UsageReferenceReused($reference, 'a different quantity');
        }

        return new UsageRecord(
            id: (string) $existing->id,
            subscriptionId: (string) $existing->subscription_id,
            meterKey: (string) $existing->meter_key,
            quantity: (int) $existing->quantity,
            occurredAt: Carbon::parse((string) $existing->occurred_at),
            reference: (string) $existing->reference,
            billedOnDocumentId: $existing->billed_on_document_id === null
                ? null
                : (string) $existing->billed_on_document_id,
        );
    }

    /**
     * The row this batch was already reported as, under ANY configured key.
     *
     * Every half of this was wrong once and each cost money. The lookup asked
     * for the digest alone while the unique index was on `(tenant, meter,
     * digest)`, so with the ambiguous message of the time it read back a
     * DIFFERENT meter's row and answered 201 with the wrong meter's name —
     * measured, a hundred units never billed. Asking only the current key made
     * a rotation free every past reference. And keeping one digest per record
     * meant two keys spelled one identity two ways, so a process holding only
     * the older key wrote the batch a second time during a rolling deploy —
     * measured again, two rows for one report.
     *
     * @param  array<string, string>  $digests  key id => digest
     */
    private function existingReport(string $meterKey, array $digests): ?object
    {
        return $this->records()
            ->join('usage_reference_digests as identity', function (JoinClause $join): void {
                // The tenant half is depth, not the tenant boundary: row level
                // security filters both tables already and the record id is a
                // globally unique uuid, so removing it breaks nothing today —
                // measured. It is here because the foreign key is composite,
                // and a join that matches the key it was declared on is the one
                // a reader can check against the schema.
                $join->on('identity.usage_record_id', '=', 'usage_records.id')
                    ->on('identity.tenant_id', '=', 'usage_records.tenant_id');
            })
            // EXACTLY the unique index's columns — the tenant excepted, which
            // row level security carries and which is inside the digest's
            // message besides. Not narrower, and the `digest_key_id` is what
            // made it narrower: that column is not in the index, so pairing it
            // with the digest asked for a row the index does not promise. Two
            // ordinary rotation steps then killed the endpoint outright — the
            // same secret pasted into two slots, or a slot renamed while its
            // secret stayed — because the write collided on the digest while
            // the lookup, keyed on the slot NAME, could not find what it had
            // hit. The error even said the row was not there.
            ->where('identity.meter_key', $meterKey)
            ->whereIn('identity.reference_digest', array_values(array_unique($digests)))
            // Deterministic, not load-bearing. The unique index means the join
            // normally matches exactly one record, so ordering changes nothing
            // — measured, removing it breaks no test. It matters in one
            // pathological state: a retired key whose secret somebody puts
            // back, which is what the retirement check's own message suggests
            // doing. Then two records can carry the same spelling, and an
            // unordered `first()` would answer differently on different days.
            ->orderBy('usage_records.sequence')
            ->select('usage_records.*')
            ->first();
    }

    /**
     * One row per distinct digest, named by the key that is most worth keeping.
     *
     * Two slots can hold the same secret — which is exactly what a rotation's
     * first step looks like — and then they spell one identity one way. The
     * current key wins the naming, so the retirement diagnostic does not report
     * a live identity as standing on an old key.
     *
     * @param  array<string, string>  $digests  key id => digest
     * @return array<string, string> digest => key id
     */
    private function oneRowPerSpelling(array $digests): array
    {
        $current = $this->digests->currentKeyId();
        $spellings = [];

        foreach ([$current => $digests[$current] ?? null] + $digests as $keyId => $digest) {
            if ($digest !== null && ! array_key_exists($digest, $spellings)) {
                $spellings[$digest] = $keyId;
            }
        }

        if ($spellings === []) {
            // `insert([])` returns true in silence, so an empty set would
            // commit a usage record with NO identity — a batch that can be
            // billed a second time, written by the very method that exists to
            // stop that. Unreachable today, because `underEveryKey()` asks for
            // the current key first and raises without one. Every other refusal
            // in this file is loud; this one has no reason to be the exception.
            throw new RuntimeException(
                'A usage report has no identity to write; no usage reference key is configured.'
            );
        }

        return $spellings;
    }

    private function digestRows(): Builder
    {
        return $this->database->connection()->table('usage_reference_digests');
    }

    private function meters(): Builder
    {
        return $this->database->connection()->table('meters');
    }

    private function records(): Builder
    {
        return $this->database->connection()->table('usage_records');
    }
}
