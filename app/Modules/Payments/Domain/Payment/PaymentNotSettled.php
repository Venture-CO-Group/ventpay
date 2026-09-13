<?php

declare(strict_types=1);

namespace App\Modules\Payments\Domain\Payment;

use App\Modules\Platform\Domain\Problem\Conflict;
use RuntimeException;

/**
 * Refunding something that never arrived.
 *
 * The provider would refuse it too, in its own words about its own object.
 * Refused here so the answer names the payment and its state.
 */
final class PaymentNotSettled extends RuntimeException implements Conflict
{
    public static function of(string $paymentId, PaymentState $state): self
    {
        return new self(
            "Payment {$paymentId} is {$state->value}, not settled. There is nothing to give back."
        );
    }

    public function problemType(): string
    {
        return 'payment-not-settled';
    }
}
