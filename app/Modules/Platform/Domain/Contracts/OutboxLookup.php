<?php

declare(strict_types=1);

namespace App\Modules\Platform\Domain\Contracts;

/**
 * The ids of recorded events, found by a payload field (PR #85 review).
 *
 * For events that were recorded before their id became deterministic: a
 * finalisation from before HUMAN-QUEUE #70 carries a random id, and a later
 * correction can only find the entry it booked through the outbox row that
 * still names it. Rows are pruned after the retention period, so an answer
 * may be empty for an old event; the caller decides what that means.
 */
interface OutboxLookup
{
    /**
     * @return list<string>
     */
    public function idsFor(string $eventName, string $payloadKey, string $value): array;
}
