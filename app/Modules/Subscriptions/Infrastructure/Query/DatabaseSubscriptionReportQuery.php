<?php

declare(strict_types=1);

namespace App\Modules\Subscriptions\Infrastructure\Query;

use App\Modules\Subscriptions\Domain\Contracts\SubscriptionReportQuery;
use App\Modules\Subscriptions\Domain\Query\RecurringCharge;
use App\Modules\Subscriptions\Domain\SubscriptionState;
use Illuminate\Database\DatabaseManager;
use Illuminate\Support\Carbon;

/**
 * The reporting read side of subscriptions.
 *
 * Which states carry revenue is NOT decided here: it is
 * `SubscriptionState::hasDocumentForPeriod()`, the same answer the billing run
 * uses to decide whether a period gets a document. Writing `where state in
 * ('active','past_due')` would be that decision made a second time, in a file
 * nobody looks at when the first one changes — and the two would drift the day
 * somebody decides `unpaid` still owes for the period it has.
 *
 * A trial is therefore not revenue. It is the most common way a run rate
 * lies, and the rule that excludes it is the same rule that stops a trial
 * being invoiced.
 */
final readonly class DatabaseSubscriptionReportQuery implements SubscriptionReportQuery
{
    public function __construct(private DatabaseManager $database) {}

    public function recurringCharges(): array
    {
        $states = array_values(array_map(
            fn (SubscriptionState $state): string => $state->value,
            array_filter(
                SubscriptionState::cases(),
                fn (SubscriptionState $state): bool => $state->hasDocumentForPeriod(),
            ),
        ));

        $rows = $this->database->connection()
            ->table('subscription_items')
            ->join('subscriptions', 'subscriptions.id', '=', 'subscription_items.subscription_id')
            ->whereIn('subscriptions.state', $states)
            ->select([
                'subscription_items.subscription_id',
                'subscription_items.price_id',
                'subscription_items.quantity',
                'subscriptions.state',
                'subscriptions.currency',
                'subscriptions.billing_interval',
                'subscriptions.interval_count',
                'subscriptions.cancel_at_period_end',
            ])
            ->orderBy('subscription_items.subscription_id')
            ->orderBy('subscription_items.price_id')
            ->get();

        return $rows->map(fn (object $row): RecurringCharge => new RecurringCharge(
            subscriptionId: (string) $row->subscription_id,
            priceId: (string) $row->price_id,
            quantity: (int) $row->quantity,
            state: (string) $row->state,
            currency: (string) $row->currency,
            interval: (string) $row->billing_interval,
            intervalCount: (int) $row->interval_count,
            cancelAtPeriodEnd: (bool) $row->cancel_at_period_end,
        ))->all();
    }

    public function countsByState(): array
    {
        // Every state present, including the empty ones. A dashboard that
        // hides a zero cannot be read as "none in that state" — the reader
        // cannot tell it from a state nobody implemented.
        $counts = [];

        foreach (SubscriptionState::cases() as $state) {
            $counts[$state->value] = 0;
        }

        $rows = $this->database->connection()
            ->table('subscriptions')
            ->selectRaw('state, count(*) as total')
            ->groupBy('state')
            ->get();

        foreach ($rows as $row) {
            $counts[(string) $row->state] = (int) $row->total;
        }

        return $counts;
    }

    public function startedBetween(Carbon $from, Carbon $to): int
    {
        return $this->database->connection()
            ->table('subscriptions')
            ->where('created_at', '>=', $from)
            ->where('created_at', '<', $to)
            ->count();
    }

    public function endedBetween(Carbon $from, Carbon $to): int
    {
        // `ended_at`, not `canceled_at`: a cancellation scheduled for the end
        // of the period is not churn on the day it was requested — the customer
        // is still paying, and counting it early makes churn spike in the month
        // somebody ran a retention campaign.
        return $this->database->connection()
            ->table('subscriptions')
            ->whereNotNull('ended_at')
            ->where('ended_at', '>=', $from)
            ->where('ended_at', '<', $to)
            ->count();
    }
}
