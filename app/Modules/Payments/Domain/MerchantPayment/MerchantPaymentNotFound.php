<?php

declare(strict_types=1);

namespace App\Modules\Payments\Domain\MerchantPayment;

use RuntimeException;

/**
 * No such merchant payment, refund or dispute on the bound tenant and world.
 */
final class MerchantPaymentNotFound extends RuntimeException
{
    public static function for(string $subject): self
    {
        return new self("No such merchant {$subject} on this tenant and world.");
    }
}
