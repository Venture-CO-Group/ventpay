<?php

declare(strict_types=1);

namespace App\Modules\Admin\Application;

use App\Modules\Payments\Domain\MerchantPayment\MerchantPaymentView;
use App\Modules\Payments\Domain\MerchantPayment\MerchantRefundView;
use App\Modules\Platform\Domain\Money\Money;

/**
 * What is still refundable on a merchant payment, as the admin dialog and the
 * admin refund's early "too much" answer read it (Connect V6a).
 *
 * The same rule the Domain enforces under its row lock: a pending refund
 * already counts (`MerchantRefundStatus::counts()`), a failed or canceled one
 * gives its share back. This is the HINT and the early refusal; the Domain's
 * own check stays the one that decides.
 *
 * Never below zero: a payment the provider over-refunded on its own dashboard
 * is "nothing left", not a negative amount.
 */
final class MerchantRefundCeiling
{
    /**
     * @param  list<MerchantRefundView>  $refunds
     */
    public static function of(MerchantPaymentView $payment, array $refunds): Money
    {
        $given = Money::zero($payment->amount->currency);

        foreach ($refunds as $refund) {
            if ($refund->status->counts()) {
                $given = $given->plus($refund->amount);
            }
        }

        $left = $payment->amount->minus($given);

        return $left->isPositive() ? $left : Money::zero($payment->amount->currency);
    }
}
