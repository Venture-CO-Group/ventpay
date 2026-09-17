<?php

declare(strict_types=1);

namespace App\Modules\Reporting\Domain;

use App\Modules\Platform\Domain\Money\Currency;
use App\Modules\Platform\Domain\Money\Money;
use InvalidArgumentException;

/**
 * A monthly run-rate, accumulated exactly and rounded once (specifikáció 20.1).
 *
 * The subscriptions that make up MRR do not share a period. A yearly plan
 * contributes a twelfth, a quarterly plan a third, a weekly plan fifty-two
 * twelfths — and those divisions leave remainders. Rounding each subscription
 * first is the obvious implementation and the wrong one: a thousand yearly
 * plans at 100 000 lose a forint each, every month, always in the same
 * direction. The error is not noise, it is a bias, and it grows with the
 * business.
 *
 * So nothing is rounded until the end. Each charge is kept as an exact
 * fraction — an integer numerator over an integer denominator — bucketed by
 * denominator, and the buckets are combined over their least common multiple.
 * One division, one rounding, per currency.
 *
 * No floats anywhere: the numerators are bcmath integers, which is what makes
 * the exactness a fact rather than a hope.
 *
 * The weekly and daily multipliers are a CONVENTION, not a law of nature — a
 * week is 52/12 of a month here, a day 365/12. Someone else's dashboard uses
 * 4.345 weeks to the month and gets a different number; there is no way to
 * tell afterwards which one a figure came from, so it is stated here and
 * tested.
 */
final class MonthlyRecurringRevenue
{
    /**
     * Charge numerator and denominator per interval, monthly.
     *
     * @var array<string, array{int, int}>
     */
    private const PER_MONTH = [
        'day' => [365, 12],
        'week' => [52, 12],
        'month' => [1, 1],
        'year' => [1, 12],
    ];

    /**
     * currency code → denominator → summed numerator (bcmath integer strings).
     *
     * @var array<string, array<int, string>>
     */
    private array $buckets = [];

    public function add(Money $amount, string $interval, int $intervalCount): void
    {
        if (! array_key_exists($interval, self::PER_MONTH)) {
            throw new InvalidArgumentException("Unknown billing interval '{$interval}'.");
        }

        if ($intervalCount < 1) {
            // A period repeats a whole number of times or it is not a period.
            // Zero would be a division by zero; a negative would quietly
            // subtract from the run rate.
            throw new InvalidArgumentException('A billing interval repeats at least once.');
        }

        [$numerator, $denominator] = self::PER_MONTH[$interval];

        $code = $amount->currency->code;
        $denominator *= $intervalCount;

        $this->buckets[$code][$denominator] = bcadd(
            $this->buckets[$code][$denominator] ?? '0',
            bcmul((string) $amount->amountMinor, (string) $numerator),
        );
    }

    /**
     * The monthly run rate in one currency, rounded half-up, once.
     */
    public function total(Currency $currency): Money
    {
        return Money::of($this->rounded($currency, 1), $currency);
    }

    /**
     * The annual run rate: twelve times the monthly one, and computed from the
     * exact fraction rather than from the rounded month.
     *
     * 100 000 a year is 100 000 a year. Multiplying the rounded 8 333 by twelve
     * would report 99 996 — a figure that is wrong by construction, and wrong
     * in a way that gets worse the more customers there are.
     */
    public function annual(Currency $currency): Money
    {
        return Money::of($this->rounded($currency, 12), $currency);
    }

    /**
     * The currency codes that carry a charge, sorted.
     *
     * @return list<string>
     */
    public function currencies(): array
    {
        $codes = array_keys($this->buckets);
        sort($codes);

        return $codes;
    }

    /**
     * Sum the buckets over their least common multiple, then divide once.
     */
    private function rounded(Currency $currency, int $times): int
    {
        $buckets = $this->buckets[$currency->code] ?? [];

        if ($buckets === []) {
            return 0;
        }

        $common = 1;

        foreach (array_keys($buckets) as $denominator) {
            $common = self::lcm($common, $denominator);
        }

        $numerator = '0';

        foreach ($buckets as $denominator => $sum) {
            $numerator = bcadd($numerator, bcmul($sum, (string) intdiv($common, $denominator)));
        }

        $numerator = bcmul($numerator, (string) $times);

        return (int) self::divideHalfUp($numerator, (string) $common);
    }

    /**
     * Half-up on the magnitude, so a negative rounds away from zero the same
     * way a positive does — otherwise a refundable charge and its reversal
     * would not cancel.
     */
    private static function divideHalfUp(string $numerator, string $denominator): string
    {
        $negative = bccomp($numerator, '0') < 0;
        $magnitude = $negative ? bcmul($numerator, '-1') : $numerator;

        // (2n + d) / 2d, integer division: the textbook half-up without a float.
        $rounded = bcdiv(
            bcadd(bcmul($magnitude, '2'), $denominator),
            bcmul($denominator, '2'),
            0,
        );

        return $negative ? bcmul($rounded, '-1') : $rounded;
    }

    private static function lcm(int $a, int $b): int
    {
        return intdiv($a, self::gcd($a, $b)) * $b;
    }

    private static function gcd(int $a, int $b): int
    {
        while ($b !== 0) {
            [$a, $b] = [$b, $a % $b];
        }

        return $a;
    }
}
