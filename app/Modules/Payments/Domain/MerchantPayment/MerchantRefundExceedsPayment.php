<?php

declare(strict_types=1);

namespace App\Modules\Payments\Domain\MerchantPayment;

use App\Modules\Platform\Domain\Problem\Unprocessable;
use DomainException;

/**
 * The refunds would add up to more than the payment.
 */
final class MerchantRefundExceedsPayment extends DomainException implements Unprocessable
{
    public static function forPayment(): self
    {
        return new self('The refunds would exceed the merchant payment.');
    }

    public function problemType(): string
    {
        return 'refund-exceeds-payment';
    }

    public function problemParameters(): array
    {
        return [];
    }
}
