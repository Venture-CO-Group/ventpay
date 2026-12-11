<?php

declare(strict_types=1);

namespace App\Modules\Payments\Domain\MerchantPayment;

use App\Modules\Platform\Domain\Problem\Conflict;
use RuntimeException;

/**
 * Only money that arrived can be given back.
 */
final class MerchantPaymentNotRefundable extends RuntimeException implements Conflict
{
    public static function in(MerchantPaymentStatus $status): self
    {
        return new self("A merchant payment in {$status->value} has no money to refund.");
    }

    public function problemType(): string
    {
        return 'merchant-payment-not-refundable';
    }
}
