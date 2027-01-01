<?php

declare(strict_types=1);

namespace App\Modules\Ledger\Application;

use App\Modules\Billing\Domain\Documents\FinalizedEvent;
use App\Modules\Billing\Domain\Documents\TokenPackageEvents;
use App\Modules\Fx\Domain\Contracts\Fx;
use App\Modules\Ledger\Domain\AwaitingEarlierEvent;
use App\Modules\Ledger\Domain\HufNormalisation;
use App\Modules\Ledger\Domain\JournalEntryDraft;
use App\Modules\Ledger\Domain\LedgerMapper;
use App\Modules\Ledger\Domain\PostedEntry;
use App\Modules\Ledger\Domain\UnmappedLedgerEvent;
use App\Modules\Ledger\Infrastructure\LedgerPoster;
use App\Modules\Platform\Domain\Contracts\OutboxLookup;
use App\Modules\Platform\Domain\Contracts\TenantContext;
use App\Modules\Platform\Domain\Contracts\Tenants;
use App\Modules\Platform\Domain\Outbox\OutboxEvent;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Date;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use RuntimeException;

/**
 * The outbox event, booked (specifikáció 14.3).
 *
 * Three steps, and each of them is somewhere else on purpose: the mapping
 * table says which accounts, the normaliser fills the forint column, and the
 * poster writes. What is here is the order they happen in and the one thing
 * neither of them can decide — whether this event has already been booked.
 *
 * Idempotent by the event's own id rather than by anything derived. The relay
 * delivers at least once, and the fifth prohibition means a doubled entry
 * cannot be deleted afterwards: it has to be unwritable, which is a unique
 * index and not a check in this method. What this method does is turn that
 * index into a quiet no-op instead of an exception, because a redelivery is
 * normal and should not look like a failure.
 */
final readonly class PostLedgerEntries
{
    public function __construct(
        private LedgerMapper $mapper,
        private LedgerPoster $poster,
        private Fx $fx,
        private TenantContext $tenants,
        private Tenants $tenantRecords,
        private OutboxLookup $outboxLookup,
    ) {}

    /**
     * Events that correct a booked document (HUMAN-QUEUE #70). Each waits for
     * the entry that booked the document.
     *
     * @var list<string>
     */
    private const CORRECTIONS = [
        'billing_document.credited',
        'billing_document.voided',
        'billing_document.uncollectible',
        'billing_document.vat_reversed',
        'token_package.credited',
        'token_package.voided',
    ];

    /**
     * The corrections that convert at the booked entry's quotation — all but
     * the credit notes, which since the owner's decision of 2026-10-15 (#70 b,
     * ADR 0011) convert at their own day's rate; the forint difference that
     * leaves on the receivable is realised as an exchange difference.
     *
     * @var list<string>
     */
    private const CONVERT_AT_BOOKED_QUOTE = [
        'billing_document.voided',
        'billing_document.uncollectible',
        'billing_document.vat_reversed',
        'token_package.voided',
    ];

    /**
     * Events that release the token liability (2300). In a foreign currency
     * they convert nothing: what leaves the liability is the forints the sale
     * put there (M6.14), so they wait for the sale and cite its quotation.
     *
     * @var list<string>
     */
    private const RELEASES = ['tokens.consumed', 'tokens.expired'];

    public function handle(OutboxEvent $event): ?PostedEntry
    {
        if ($event->tenantId === null || $event->id === null) {
            // Not bookable, and not an error worth stopping the relay for: an
            // event with no tenant has nowhere to be written, and "the tenant
            // that happens to be bound" is the worst available answer.
            Log::warning('A domain event reached the ledger without a tenant or an id; it was not booked.', [
                'event' => $event->name,
            ]);

            return null;
        }

        if ($this->tenants->has() && $this->tenants->id() !== $event->tenantId) {
            // The relay binds each event's own tenant before dispatching, so
            // reaching here with a different one bound means the event was
            // constructed somewhere that is not the relay. Switching tenants
            // mid-flight is exactly what row level security cannot see —
            // runFor() sets the session variable, so the write would be
            // accepted into the other tenant's books.
            throw new RuntimeException(sprintf(
                'A ledger event for tenant %s arrived while tenant %s was bound; it was not booked.',
                $event->tenantId,
                $this->tenants->id(),
            ));
        }

        // The event's world: the relay's, when it is the relay calling (it
        // binds both); otherwise whatever the event carries. A book with no
        // world has nowhere to go, as one with no tenant does.
        $mode = $this->tenants->has() ? $this->tenants->mode() : $event->mode;

        if ($mode === null || ($event->mode !== null && $event->mode !== $mode)) {
            throw new RuntimeException(sprintf(
                'A ledger event for tenant %s arrived without a matching mode; it was not booked.',
                $event->tenantId,
            ));
        }

        return $this->tenants->runFor($event->tenantId, function () use ($event): ?PostedEntry {
            $draft = $this->mapper->map($event);

            if ($draft === null) {
                // Most domain events are not ledger events.
                return null;
            }

            if (in_array($event->name, self::RELEASES, true) && $draft->currency->code !== 'HUF') {
                return $this->release($event, $event->id ?? '', $draft);
            }

            // A correction books only against a document the ledger has
            // booked — asked of the JOURNAL, not the outbox, whose delivery
            // mark is set when a relay claims an event and before any listener
            // runs — and converts at the quotation that entry used.
            $bookedQuote = null;
            $bookedRate = null;

            if (in_array($event->name, self::CORRECTIONS, true)) {
                $documentId = $event->payload['billing_document_id'] ?? null;

                if (! is_string($documentId) || $documentId === '') {
                    throw UnmappedLedgerEvent::missingField($event->name, 'billing_document_id');
                }

                $booked = $this->poster->bookedEntryFor([
                    FinalizedEvent::idFor($documentId),
                    TokenPackageEvents::idFor('token_package.purchased', $documentId),
                ])
                    // A finalisation recorded before its id was deterministic
                    // (HUMAN-QUEUE #70), found through the outbox row that
                    // still names it — while the row is kept. Only when the
                    // deterministic ids found nothing: the lookup scans the
                    // outbox by a payload field.
                    ?? $this->poster->bookedEntryFor(
                        $this->outboxLookup->idsFor(FinalizedEvent::NAME, 'billing_document_id', $documentId),
                    );

                if ($booked === null) {
                    throw AwaitingEarlierEvent::for($event->name, 'finalisation', $documentId);
                }

                if (in_array($event->name, self::CONVERT_AT_BOOKED_QUOTE, true)) {
                    $bookedQuote = $booked['fx_quote_date'];
                    $bookedRate = $booked['fx_rate_id'];
                }
            }

            // The day the entry is for, which decides the quotation. Two
            // corrections in one line:
            //
            // The event's own moment rather than today, so a run catching up
            // after a weekend does not book Friday's revenue at Monday's rate.
            //
            // And the TENANT's day rather than UTC's. A document finalised at
            // 00:30 in Budapest is still the previous day in UTC — it would be
            // converted at yesterday's quotation and fall into the previous
            // business year, while the reconciliation, which already works in
            // the tenant's zone, puts it in this one.
            // The PERIOD follows when it happened; the CONVERSION, when the
            // event says so, follows an earlier moment — a void converts at
            // the finalisation's quotation, so its forint lines cancel the
            // ones that were booked (`VoidEvent::payload`).
            $moment = Carbon::instance($draft->occurredAt ?? Date::now()->toDateTimeImmutable());
            // The booked document's own quotation date when there is one: the
            // quote that date names is the one that entry cited, whatever may
            // have been loaded for the same day since.
            $onDate = $bookedQuote ?? $this->conversionMoment($event, $moment)
                ->setTimezone($this->tenantRecords->timezone())
                ->format('Y-m-d');

            $normalised = HufNormalisation::apply($draft, $this->fx, $onDate);

            if ($bookedRate !== null && ($normalised->rateIds[0] ?? null) !== $bookedRate) {
                // The same day, a different reading — a manual backfill or a
                // correction loaded after the finalisation converted. Booked
                // anyway, the correction would leave the forint residue the
                // rule exists to prevent; refused, it retries and reaches the
                // dead letter where a person sees it (PR #85 review).
                throw new RuntimeException(sprintf(
                    '%s for billing document %s would convert at another quotation than the finalisation it corrects (%s).',
                    $event->name,
                    (string) ($event->payload['billing_document_id'] ?? '?'),
                    $bookedQuote ?? '?',
                ));
            }

            // The document the entry moves, for its exchange positions (ADR
            // 0011): named by the event, or by a ledger-only field where the
            // event itself is about a payment.
            $documentId = $event->payload['billing_document_id'] ?? $event->payload['ledger_billing_document_id'] ?? null;

            return $this->poster->postForEvent(
                $normalised->entry,
                $event->id,
                $normalised->rateIds,
                $normalised->quoteDate,
                // A UUID or nothing: the column is one, and an event naming no
                // real document has no position to move.
                is_string($documentId) && Str::isUuid($documentId) ? $documentId : null,
            );
        }, $mode);
    }

    private function release(OutboxEvent $event, string $eventId, JournalEntryDraft $draft): ?PostedEntry
    {
        $documentId = $event->payload['billing_document_id'] ?? null;

        if (! is_string($documentId) || ! Str::isUuid($documentId)) {
            throw UnmappedLedgerEvent::missingField($event->name, 'billing_document_id');
        }

        $sale = $this->poster->bookedEntryFor([TokenPackageEvents::idFor('token_package.purchased', $documentId)])
            ?? throw AwaitingEarlierEvent::for($event->name, 'token sale', $documentId);

        return $this->poster->postRelease($draft, $eventId, '2300', $documentId, $sale['fx_rate_id'], $sale['fx_quote_date']);
    }

    /**
     * The moment whose quotation converts this entry: `ledger_fx_as_of` when
     * the event carries it, the entry's own moment otherwise.
     *
     * Present and unusable is an error, never a quiet fall back to the
     * entry's moment — that fall back is exactly the residue this exists to
     * prevent, arriving silently.
     */
    private function conversionMoment(OutboxEvent $event, Carbon $moment): Carbon
    {
        if (! array_key_exists('ledger_fx_as_of', $event->payload)) {
            return $moment;
        }

        $asOf = $event->payload['ledger_fx_as_of'];

        if (! is_string($asOf)) {
            throw UnmappedLedgerEvent::missingField($event->name, 'ledger_fx_as_of');
        }

        // STRICT ISO 8601, round-tripped — not `Carbon::parse`, which reads
        // '' and 'now' as today and would quietly convert at today's rate:
        // the residue this field exists to prevent, arriving without a sound.
        try {
            $parsed = Carbon::createFromFormat(\DateTimeInterface::ATOM, $asOf);
        } catch (\Throwable) {
            $parsed = null;
        }

        if (! $parsed instanceof Carbon || $parsed->format(\DateTimeInterface::ATOM) !== $asOf) {
            throw UnmappedLedgerEvent::missingField($event->name, 'ledger_fx_as_of');
        }

        return $parsed;
    }
}
