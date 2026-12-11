<?php

declare(strict_types=1);

namespace App\Modules\Payments\Domain\MerchantPayment;

use App\Modules\Platform\Domain\Money\Allocator;
use App\Modules\Platform\Domain\Money\CurrencyMismatch;
use App\Modules\Platform\Domain\Money\Money;
use InvalidArgumentException;

/**
 * How much of the platform fee one refund gives back (ADR 0012 2.).
 *
 * ventPay asks the provider to refund the fee with the charge, in proportion,
 * so a merchant pays no fee on a service it gave back. The mirror's own share
 * per refund: the fee NOT YET refunded, split by largest remainder between
 * this refund and the amount still not refunded after it.
 *
 * Splitting what is left — rather than re-splitting the whole fee across all
 * refunds so far — is what keeps a recorded share from ever changing. The
 * shares never exceed the fee, and when the whole amount has been refunded
 * the last share takes the rest, so they sum to the fee bit for bit. Each
 * share is one rounding of an exact quotient; no error accumulates.
 *
 * The provider's read-back fee refunds are the truth; a difference from
 * these shares is an alert for the reconciliation (V4b), not a correction.
 */
final class PlatformFeeRefund
{
    public static function share(
        Money $fee,
        Money $amount,
        Money $refundedSoFar,
        Money $feeRefundedSoFar,
        Money $refund,
    ): Money {
        foreach ([$amount, $refundedSoFar, $feeRefundedSoFar, $refund] as $money) {
            if ($money->currency->code !== $fee->currency->code) {
                throw CurrencyMismatch::between($fee->currency, $money->currency);
            }
        }

        if (! $refund->isPositive()) {
            throw new InvalidArgumentException('A refund is a positive amount.');
        }

        if ($fee->isNegative() || ! $fee->isLessThan($amount)) {
            throw new InvalidArgumentException('A platform fee is at least zero and less than its charge.');
        }

        if ($refundedSoFar->isNegative() || $refundedSoFar->plus($refund)->isGreaterThan($amount)) {
            throw new InvalidArgumentException('Refunds cannot exceed the charge.');
        }

        if ($feeRefundedSoFar->isNegative() || $feeRefundedSoFar->isGreaterThan($fee)) {
            throw new InvalidArgumentException('The fee refunded so far cannot exceed the fee.');
        }

        $remainingFee = $fee->minus($feeRefundedSoFar);

        if ($remainingFee->isZero()) {
            return Money::zero($fee->currency);
        }

        $notRefundedAfter = $amount->minus($refundedSoFar)->minus($refund);

        [$share] = Allocator::largestRemainder(
            $remainingFee->amountMinor,
            [$refund->amountMinor, $notRefundedAfter->amountMinor],
        );

        return Money::of($share, $fee->currency);
    }
}
