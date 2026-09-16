<?php

declare(strict_types=1);

namespace App\Modules\Ledger\Application;

use App\Modules\Fx\Domain\Contracts\Fx;
use App\Modules\Ledger\Domain\HufNormalisation;
use App\Modules\Ledger\Domain\LedgerMapper;
use App\Modules\Ledger\Domain\PostedEntry;
use App\Modules\Ledger\Infrastructure\LedgerPoster;
use App\Modules\Platform\Domain\Contracts\TenantContext;
use App\Modules\Platform\Domain\Outbox\OutboxEvent;
use Illuminate\Support\Facades\Date;
use Illuminate\Support\Facades\Log;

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
    ) {}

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

        return $this->tenants->runFor($event->tenantId, function () use ($event): ?PostedEntry {
            $draft = $this->mapper->map($event);

            if ($draft === null) {
                // Most domain events are not ledger events.
                return null;
            }

            // The day the entry is for, which decides the quotation. The
            // event's own moment rather than today: a run that catches up
            // after a weekend must not book Friday's revenue at Monday's rate.
            $onDate = ($draft->occurredAt ?? Date::now()->toDateTimeImmutable())->format('Y-m-d');

            $normalised = HufNormalisation::apply($draft, $this->fx, $onDate);

            return $this->poster->postForEvent(
                $normalised->entry,
                $event->id,
                $normalised->rateIds,
                $normalised->quoteDate,
            );
        });
    }
}
