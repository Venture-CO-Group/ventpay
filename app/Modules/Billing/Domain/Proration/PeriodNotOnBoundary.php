<?php

declare(strict_types=1);

namespace App\Modules\Billing\Domain\Proration;

use App\Modules\Platform\Domain\Problem\Unprocessable;
use App\Modules\Subscriptions\Domain\Period;
use InvalidArgumentException;

/**
 * Proration was asked about a window this subscription never had.
 *
 * The calculator will price any window handed to it — a made-up ten-day span
 * comes back with a plausible credit and charge and no sign that it is
 * fiction. Since the billing run picks the window, a wrong one would invoice
 * a wrong amount quietly. Only the period the subscription is in and the one
 * it just left are real, so those are the only two that are accepted.
 */
final class PeriodNotOnBoundary extends InvalidArgumentException implements Unprocessable
{
    private readonly string $periodStart;

    private readonly string $periodEnd;

    public function __construct(string $subscriptionId, Period $period)
    {
        $this->periodStart = $period->start->toIso8601String();
        $this->periodEnd = $period->end->toIso8601String();

        parent::__construct(sprintf(
            'Subscription %s has no period running from %s to %s.',
            $subscriptionId,
            $period->start->toIso8601String(),
            $period->end->toIso8601String(),
        ));
    }

    public function problemType(): string
    {
        return 'period-not-on-boundary';
    }

    /**
     * @return array<string, scalar|null>
     */
    public function problemParameters(): array
    {
        return [
            'period_start' => $this->periodStart,
            'period_end' => $this->periodEnd,
        ];
    }
}
