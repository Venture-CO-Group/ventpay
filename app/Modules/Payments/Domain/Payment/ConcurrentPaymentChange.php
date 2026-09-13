<?php

declare(strict_types=1);

namespace App\Modules\Payments\Domain\Payment;

use App\Modules\Platform\Domain\Problem\Conflict;
use RuntimeException;

/**
 * Somebody else moved the payment between the decision and the write.
 *
 * The conditional update is what notices. Without it the second writer would
 * put its own conclusion on top of a payment that has since settled or been
 * cancelled — and the conclusion it drew was about a payment that no longer
 * exists in that state.
 */
final class ConcurrentPaymentChange extends RuntimeException implements Conflict
{
    public function __construct(string $paymentId, PaymentState $expected)
    {
        parent::__construct(
            "Payment {$paymentId} is no longer {$expected->value}; the change was decided on stale state."
        );
    }

    public function problemType(): string
    {
        return 'concurrent-payment-change';
    }
}
