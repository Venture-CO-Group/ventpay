<?php

declare(strict_types=1);

namespace App\Modules\Subscriptions\Domain;

use InvalidArgumentException;

/**
 * The lifecycle as a table (specifikáció 9.1).
 *
 * A table rather than conditions spread across the services that move a
 * subscription: with ifs, "can a canceled subscription become active again"
 * has as many answers as there are call sites, and the wrong one resurrects a
 * subscription somebody ended.
 *
 * Nothing may transition to itself. A self-transition writes an event saying
 * something happened when nothing did, and the dunning counters that read
 * those events drift.
 */
final class SubscriptionStateMachine
{
    /**
     * from => the states it may reach.
     *
     * @var array<string, list<SubscriptionState>>
     */
    private const TRANSITIONS = [
        'incomplete' => [SubscriptionState::Trialing, SubscriptionState::Active, SubscriptionState::IncompleteExpired],
        'trialing' => [SubscriptionState::Active, SubscriptionState::Canceled, SubscriptionState::Paused],
        'active' => [SubscriptionState::PastDue, SubscriptionState::Paused, SubscriptionState::Canceled],
        'past_due' => [SubscriptionState::Active, SubscriptionState::Unpaid, SubscriptionState::Canceled],
        'unpaid' => [SubscriptionState::Active, SubscriptionState::Canceled],
        // Back to whatever it was paused from, which is what resuming means
        // once a pause freezes the clock: a trial that pauses is still a trial
        // when it returns, with its remaining days intact.
        'paused' => [SubscriptionState::Active, SubscriptionState::Trialing, SubscriptionState::Canceled],
        // Terminal. Coming back is a new subscription, not a transition —
        // otherwise the new arrangement inherits the old one's history, its
        // discounts and its billing anchor.
        'canceled' => [],
        'incomplete_expired' => [],
    ];

    public function allows(SubscriptionState $from, SubscriptionState $to): bool
    {
        return in_array($to, self::TRANSITIONS[$from->value], true);
    }

    /**
     * @throws ForbiddenTransition
     */
    public function assert(SubscriptionState $from, SubscriptionState $to, string $reason): void
    {
        if (trim($reason) === '') {
            // Every transition writes an event with a reason (spec 9.1). An
            // empty one leaves a row that explains nothing, which is worse
            // than no row: it looks like an answer.
            throw new InvalidArgumentException('A subscription transition needs a reason.');
        }

        if (! $this->allows($from, $to)) {
            throw ForbiddenTransition::between($from, $to);
        }
    }
}
