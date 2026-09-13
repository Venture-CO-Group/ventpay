<?php

declare(strict_types=1);

namespace App\Modules\Platform\Domain\Contracts;

use App\Modules\Platform\Domain\Outbox\OutboxEvent;

/**
 * Records a domain event in the same transaction as the state change it
 * describes.
 *
 * Modules never dispatch to listeners directly. The whole point is that there
 * is no moment where the event left but the state did not, or the state
 * changed and the event vanished — and a direct dispatch reintroduces exactly
 * that gap.
 */
interface Outbox
{
    public function record(OutboxEvent $event): void;

    /**
     * Records an event that may be reported more than once but happened once.
     *
     * A payment confirmed by the call that made it and again by a webhook; a
     * settlement finished on a second attempt after the first was interrupted.
     * Announcing those twice makes the ledger book the money twice.
     *
     * Returns whether it was written. A caller that needs to know — to decide
     * whether to do the rest of the work — gets a straight answer rather than
     * a count it has to interpret.
     *
     * Most events are not like this: one per attempt is exactly what a history
     * is made of, and deduplicating those would drop the second refusal of the
     * same card.
     */
    public function recordOnce(OutboxEvent $event, string $dedupeKey): bool;
}
