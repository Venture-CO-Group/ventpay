<?php

declare(strict_types=1);

namespace App\Modules\Metering\Infrastructure;

use App\Modules\Metering\Domain\Contracts\UsageRecords;
use App\Modules\Metering\Domain\UnknownMeter;
use App\Modules\Metering\Domain\UsageRecord;
use App\Modules\Metering\Domain\UsageReferenceReused;
use App\Modules\Platform\Domain\Contracts\TenantContext;
use Illuminate\Database\DatabaseManager;
use Illuminate\Database\Query\Builder;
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
    public function __construct(
        private DatabaseManager $database,
        private TenantContext $tenants,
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
            // works, not an error.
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

        $existing = $this->records()->where('meter_key', $meterKey)->where('reference', $reference)->first();

        if ($existing !== null) {
            return $this->sameReportOrRefuse($existing, $subscriptionId, $quantity, $reference);
        }

        $id = (string) Str::uuid();
        $now = Date::now();

        try {
            $this->database->connection()->transaction(fn () => $this->records()->insert([
                'id' => $id,
                'tenant_id' => $this->tenants->id(),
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
            ]));
        } catch (UniqueConstraintViolationException) {
            // Two reports of the same batch at once. The index decided; this
            // one reads back what the winner wrote rather than billing twice.
            $winner = $this->records()->where('meter_key', $meterKey)->where('reference', $reference)->first();

            if ($winner === null) {
                throw new RuntimeException("The usage reference {$reference} collided with a row that is not there.");
            }

            return $this->sameReportOrRefuse($winner, $subscriptionId, $quantity, $reference);
        }

        return new UsageRecord($id, $subscriptionId, $meterKey, $quantity, $occurredAt, $reference);
    }

    public function unbilledFor(string $subscriptionId): array
    {
        $aggregations = $this->meters()->pluck('aggregation', 'key');

        $rows = $this->records()
            ->where('subscription_id', $subscriptionId)
            ->whereNull('billed_on_document_id')
            ->orderBy('meter_key')
            ->orderBy('occurred_at')
            ->orderBy('id')
            ->get();

        /** @var array<string, list<int>> $byMeter */
        $byMeter = [];

        foreach ($rows as $row) {
            $byMeter[(string) $row->meter_key][] = (int) $row->quantity;
        }

        $totals = [];

        foreach ($byMeter as $key => $quantities) {
            $totals[$key] = match ((string) ($aggregations[$key] ?? 'sum')) {
                // The highest single reading in the window: a gauge, like peak
                // seats or peak storage, where the customer pays for the worst
                // moment rather than for the sum of moments.
                'max' => max($quantities),
                // The last reading stands for the window, ordered by when it
                // happened — a level, not a count.
                'last' => $quantities[count($quantities) - 1],
                default => array_sum($quantities),
            };
        }

        return $totals;
    }

    public function markBilled(string $subscriptionId, array $meterKeys, string $documentId): int
    {
        if ($meterKeys === []) {
            return 0;
        }

        return $this->records()
            ->where('subscription_id', $subscriptionId)
            ->whereIn('meter_key', $meterKeys)
            ->whereNull('billed_on_document_id')
            ->update(['billed_on_document_id' => $documentId]);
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

    private function meters(): Builder
    {
        return $this->database->connection()->table('meters');
    }

    private function records(): Builder
    {
        return $this->database->connection()->table('usage_records');
    }
}
