<?php

declare(strict_types=1);

namespace App\Modules\Tax\Domain;

use App\Modules\Platform\Domain\Money\Money;
use App\Modules\Platform\Domain\Money\Rounding;

/**
 * One amount shown three ways — net, tax, gross — at one rate (M7.4).
 *
 * For a screen that has to SHOW what a price comes to in a country: the same
 * two formulas the billing run uses (tax added on a net with one rounding;
 * extracted from a gross with one rounding, net = gross - tax), so the figure on
 * the wizard is the figure on the document. The rate is an argument, from the
 * tax-rate table; nothing here knows one.
 */
final readonly class TaxBreakdown
{
    private function __construct(
        public Money $net,
        public Money $tax,
        public Money $gross,
    ) {}

    public static function of(Money $amount, bool $inclusive, int $rateBps): self
    {
        if ($inclusive) {
            $tax = Money::of(InclusiveTax::within($amount->amountMinor, $rateBps), $amount->currency);

            return new self($amount->minus($tax), $tax, $amount);
        }

        $tax = Money::of(Rounding::halfUp($amount->amountMinor, $rateBps, 10_000), $amount->currency);

        return new self($amount, $tax, $amount->plus($tax));
    }
}
