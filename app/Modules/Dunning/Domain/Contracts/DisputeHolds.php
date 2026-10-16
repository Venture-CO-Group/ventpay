<?php

declare(strict_types=1);

namespace App\Modules\Dunning\Domain\Contracts;

use Illuminate\Support\Carbon;

/**
 * A subscription a lost dispute moved to `unpaid`, on its own clock
 * (HUMAN-QUEUE #105, owner decision 2026-10-15).
 *
 * A lost dispute starts no dunning process — the document was paid — so
 * nothing ever moved such a subscription again: no cancellation, no billing
 * (`unpaid` is not billable), no way back. This holds it: (a) cancelled after
 * `cancel_after_days`, like the dunning ladder; (b) restored by an owner or
 * finance person, with a reason, never automatically.
 */
interface DisputeHolds
{
    /** Recorded once per dispute; a repeat is a no-op. */
    public function hold(string $subscriptionId, string $disputeId, ?string $billingDocumentId): void;

    /**
     * Back to `active`, by a person, with a reason (b). Refused without a
     * hold to end or with an empty reason.
     */
    public function restore(string $subscriptionId, string $reason): void;

    /**
     * Whether a hold is open on this subscription — what the admin's restore
     * button asks before it is offered, and before it is accepted.
     */
    public function isHeld(string $subscriptionId): bool;

    /**
     * The subscriptions an open hold keeps `unpaid` because of a dispute on a
     * payment of this billing document (the payment screen's restore button).
     *
     * @return list<string>
     */
    public function heldSubscriptionsForDocument(string $billingDocumentId): array;

    /**
     * Cancels every subscription held since before `cancel_after_days` and
     * still `unpaid` (a); a hold whose subscription moved on is closed.
     *
     * @return int how many were cancelled
     */
    public function expire(Carbon $now): int;
}
