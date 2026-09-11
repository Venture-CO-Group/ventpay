<?php

declare(strict_types=1);

namespace App\Modules\Catalog\Domain\Coupons;

use App\Modules\Platform\Domain\Money\Money;
use InvalidArgumentException;

/**
 * Applies coupons to a subtotal.
 *
 * Two rules from specifikáció 8.4, and both are money:
 *
 * One coupon per subscription unless every coupon involved says otherwise.
 * "Stackable" is a property of each coupon, so one non-stackable coupon in the
 * set refuses the whole combination — a coupon that says it cannot be combined
 * means it, whichever order the caller passed them in.
 *
 * Amounts first, then percentages, and inside each group by code. The order
 * shows up in the total: 1 000 off 10 000 and then 20 percent is 2 800; the
 * other way round it is 3 000. Two percentages differ more quietly — 5 and 25
 * percent off 1 002 is 288 or 289 depending which goes first — and the split
 * between the discount lines differs even when the total does not, which is
 * the number a credit note and a dispute are argued from. So the caller's
 * ordering is ignored entirely, not merely partitioned.
 *
 * Each coupon applies to what is left after the ones before it, and each
 * rounds its own result. Two stacked percentages therefore round twice — the
 * specification fixes the order but not the base, and this is the reading:
 * every discount is a real deduction from a real amount, so it rounds like
 * one. The alternative (summing the percentages first) would make two 5
 * percent coupons indistinguishable from one 10 percent coupon, which they
 * are not — they have separate durations and separate lines on the document.
 */
final class CouponApplier
{
    /**
     * @param  list<CouponTerms>  $coupons
     */
    public function apply(Money $subtotal, array $coupons): AppliedDiscounts
    {
        if ($subtotal->isNegative()) {
            // A credit note is not a thing to discount: the amount coupon
            // branch would hand back the whole negative remainder as a
            // "discount" and zero the credit.
            throw new InvalidArgumentException('A discount applies to a positive subtotal, not a credit.');
        }

        if ($coupons === []) {
            return new AppliedDiscounts(Money::zero($subtotal->currency), $subtotal, []);
        }

        if (count($coupons) > 1) {
            foreach ($coupons as $coupon) {
                if (! $coupon->isStackable) {
                    throw CouponNotApplicable::notStackable($coupon->code);
                }
            }
        }

        $remaining = $subtotal;
        $lines = [];

        foreach ($this->inFixedOrder($coupons) as $coupon) {
            $amount = $this->amountFor($coupon, $remaining);

            if ($amount->isZero()) {
                continue;
            }

            $lines[] = new DiscountLine($coupon->code, $amount);
            $remaining = $remaining->minus($amount);
        }

        return new AppliedDiscounts($subtotal->minus($remaining), $remaining, $lines);
    }

    /**
     * @param  list<CouponTerms>  $coupons
     * @return list<CouponTerms>
     */
    private function inFixedOrder(array $coupons): array
    {
        $amounts = array_values(array_filter($coupons, fn (CouponTerms $c): bool => ! $c->isPercentage()));
        $percentages = array_values(array_filter($coupons, fn (CouponTerms $c): bool => $c->isPercentage()));

        // By code inside each group: partitioning alone left the order of two
        // percentages — and therefore the price — in the caller's hands.
        $byCode = fn (CouponTerms $a, CouponTerms $b): int => strcmp($a->code, $b->code);

        usort($amounts, $byCode);
        usort($percentages, $byCode);

        return [...$amounts, ...$percentages];
    }

    private function amountFor(CouponTerms $coupon, Money $remaining): Money
    {
        if ($coupon->isPercentage()) {
            return $remaining->percentage($coupon->percentage);
        }

        $amount = $coupon->amount;

        if (! $amount->currency->is($remaining->currency)) {
            // Converting here would make the discount depend on the day's
            // exchange rate, while the figure on the document is fixed.
            throw CouponNotApplicable::wrongCurrency(
                $coupon->code,
                $amount->currency->code,
                $remaining->currency->code
            );
        }

        // Never below zero, and the discount is what it actually took: a
        // coupon larger than the subtotal that reported its full face value
        // would leave the credit note and the ledger disagreeing.
        return $amount->isGreaterThan($remaining) ? $remaining : $amount;
    }
}
