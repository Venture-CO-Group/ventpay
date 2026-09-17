<?php

declare(strict_types=1);

namespace App\Modules\Reporting\Infrastructure;

use App\Modules\Ledger\Domain\Contracts\Ledger;
use App\Modules\Reporting\Domain\Contracts\SubscriptionsReport;
use App\Modules\Reporting\Domain\SubscriptionsSnapshot;
use App\Modules\Subscriptions\Domain\Contracts\SubscriptionReportQuery;
use App\Modules\Subscriptions\Domain\SubscriptionState;
use Illuminate\Support\Carbon;

final readonly class CompositeSubscriptionsReport implements SubscriptionsReport
{
    public function __construct(
        private SubscriptionReportQuery $subscriptions,
        private Ledger $ledger,
    ) {}

    public function between(Carbon $from, Carbon $to): SubscriptionsSnapshot
    {
        $counts = $this->subscriptions->countsByState();

        $active = 0;

        foreach (SubscriptionState::cases() as $state) {
            if ($state->hasDocumentForPeriod()) {
                $active += $counts[$state->value] ?? 0;
            }
        }

        $started = $this->subscriptions->startedBetween($from, $to);
        $ended = $this->subscriptions->endedBetween($from, $to);

        return new SubscriptionsSnapshot(
            asOf: Carbon::now()->toIso8601String(),
            windowStart: $from->toIso8601String(),
            windowEnd: $to->toIso8601String(),
            countsByState: $counts,
            started: $started,
            ended: $ended,
            // The base the window started from, reconstructed rather than
            // stored: today's count minus what arrived plus what left. A churn
            // denominator taken from today would divide by a number the month
            // did not have, and would move every time somebody signs up.
            activeAtWindowStart: max(0, $active - $started + $ended),
            provisional: ! $this->ledger->isAuthoritative(),
        );
    }
}
