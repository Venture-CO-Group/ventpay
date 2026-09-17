<?php

declare(strict_types=1);

namespace App\Modules\Reporting\Infrastructure;

use App\Modules\Ledger\Domain\Contracts\Ledger;
use App\Modules\Reporting\Domain\Contracts\SubscriptionsReport;
use App\Modules\Reporting\Domain\SubscriptionsSnapshot;
use App\Modules\Subscriptions\Domain\Contracts\SubscriptionReportQuery;
use Illuminate\Support\Carbon;

final readonly class CompositeSubscriptionsReport implements SubscriptionsReport
{
    public function __construct(
        private SubscriptionReportQuery $subscriptions,
        private Ledger $ledger,
    ) {}

    public function between(Carbon $from, Carbon $to): SubscriptionsSnapshot
    {
        return new SubscriptionsSnapshot(
            asOf: Carbon::now()->toIso8601String(),
            windowStart: $from->toIso8601String(),
            windowEnd: $to->toIso8601String(),
            countsByState: $this->subscriptions->countsByState(),
            started: $this->subscriptions->startedBetween($from, $to),
            ended: $this->subscriptions->endedBetween($from, $to),
            // The churn denominator: how many were paying WHEN THE WINDOW
            // OPENED, read from the event log. The first version subtracted
            // this window's arrivals from today's count — two different
            // populations, since arrivals counted trials and the base did not,
            // so a month with many trials reported a base that was too small
            // and a churn rate that was too high. For a window in the past the
            // arithmetic described no moment at all.
            activeAtWindowStart: $this->subscriptions->payingAt($from),
            provisional: ! $this->ledger->isAuthoritative(),
        );
    }
}
