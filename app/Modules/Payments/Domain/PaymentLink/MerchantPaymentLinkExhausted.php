<?php

declare(strict_types=1);

namespace App\Modules\Payments\Domain\PaymentLink;

use RuntimeException;

/**
 * The link opened as many hosted pages as one link may (V4c review SHOULD 2):
 * final for this link — the guest needs a new one, not a retry.
 */
final class MerchantPaymentLinkExhausted extends RuntimeException
{
    public static function make(): self
    {
        return new self('The payment link opened as many payment pages as it may.');
    }
}
