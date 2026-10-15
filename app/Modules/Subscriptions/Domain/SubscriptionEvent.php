<?php

declare(strict_types=1);

namespace App\Modules\Subscriptions\Domain;

use Illuminate\Support\Carbon;

/**
 * One move in a subscription's life, as the timeline shows it (UI v2 U5).
 *
 * The reason is the machine code the state machine wrote, never a sentence;
 * the actor's identity stays in the table — a screen needs to know WHAT
 * changed and WHEN, and the audit trail answers who.
 */
final readonly class SubscriptionEvent
{
    public function __construct(
        public string $id,
        public ?SubscriptionState $from,
        public SubscriptionState $to,
        public string $reason,
        public Carbon $occurredAt,
    ) {}
}
