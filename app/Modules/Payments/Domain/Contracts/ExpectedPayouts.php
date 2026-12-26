<?php

declare(strict_types=1);

namespace App\Modules\Payments\Domain\Contracts;

use App\Modules\Payments\Domain\Gateway\ExpectedPayout;
use App\Modules\Payments\Domain\Payment\PaymentRef;

/**
 * The expected payout day of a payment, if its gateway can tell (M7.12).
 *
 * Read for the admin money rail only; no `/v1` endpoint carries it.
 */
interface ExpectedPayouts
{
    /**
     * Null when the payment has not succeeded, has no provider reference, or
     * its gateway does not declare `payout_reporting` — or could not answer
     * right now. The caller hides the field on null.
     */
    public function forPayment(PaymentRef $payment): ?ExpectedPayout;
}
