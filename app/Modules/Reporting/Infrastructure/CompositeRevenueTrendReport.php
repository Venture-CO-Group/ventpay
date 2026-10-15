<?php

declare(strict_types=1);

namespace App\Modules\Reporting\Infrastructure;

use App\Modules\Ledger\Domain\Contracts\Journal;
use App\Modules\Ledger\Domain\Contracts\Ledger;
use App\Modules\Platform\Domain\Contracts\Currencies;
use App\Modules\Platform\Domain\Money\Money;
use App\Modules\Reporting\Domain\Contracts\RevenueTrendReport;
use App\Modules\Reporting\Domain\RevenueTrend;
use Illuminate\Support\Carbon;

final readonly class CompositeRevenueTrendReport implements RevenueTrendReport
{
    public function __construct(
        private Journal $journal,
        private Ledger $ledger,
        private Currencies $currencies,
    ) {}

    public function daily(Carbon $last, int $days): RevenueTrend
    {
        $days = max(1, $days);
        $end = $last->copy()->utc()->startOfDay()->addDay();
        $start = $end->copy()->subDays($days);

        $booked = $this->journal->revenueByDay($start, $end);

        $labels = [];
        $points = [];
        $total = 0;

        for ($day = $start->copy(); $day->lt($end); $day->addDay()) {
            $key = $day->toDateString();
            $minor = $booked[$key] ?? 0;
            $labels[] = $key;
            $points[] = $minor;
            $total += $minor;
        }

        return new RevenueTrend(
            days: $labels,
            points: $points,
            total: Money::of($total, $this->currencies->get('HUF')),
            provisional: ! $this->ledger->isAuthoritative(),
        );
    }
}
