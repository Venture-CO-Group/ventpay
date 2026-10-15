<?php

declare(strict_types=1);

namespace App\Modules\Reporting\Domain;

use App\Modules\Platform\Domain\Money\Money;

/**
 * How the monthly run rate moved over a window, in forint.
 *
 * ONLY NEW AND CHURN, and that is a limit of the data, not a choice: the
 * lifecycle events record states, never amounts, and nothing records a plan
 * or quantity change (`ChangeReason::Upgrade` is never written). Expansion and
 * contraction would have to be invented, so they are not here. Both parts are
 * valued at the CURRENT prices of the subscriptions that crossed.
 */
final readonly class MrrMovement
{
    /**
     * @param  list<string>  $unconvertible  currencies left out for want of a usable quotation
     */
    public function __construct(
        public string $windowStart,
        public string $windowEnd,
        public Money $new,
        public Money $churn,
        public array $unconvertible,
        public bool $fxStale,
    ) {}

    public function net(): Money
    {
        return $this->new->minus($this->churn);
    }

    /**
     * The net movement as a signed percent (one decimal, e.g. "+4.2") of the
     * run rate at the START of the window — current rate less the net. Null
     * when there was no run rate to move from.
     */
    public function netPercent(Money $currentMonthly): ?string
    {
        $start = $currentMonthly->minus($this->net());

        if (! $start->isPositive()) {
            return null;
        }

        $change = bcdiv(bcmul((string) $this->net()->amountMinor, '100', 12), (string) $start->amountMinor, 12);
        $rounded = bcadd($change, bccomp($change, '0', 12) < 0 ? '-0.05' : '0.05', 1);

        if (bccomp($rounded, '0', 1) === 0) {
            return '0.0';
        }

        return (bccomp($rounded, '0', 1) > 0 ? '+' : '').$rounded;
    }
}
