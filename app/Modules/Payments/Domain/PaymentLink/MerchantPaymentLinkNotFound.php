<?php

declare(strict_types=1);

namespace App\Modules\Payments\Domain\PaymentLink;

use RuntimeException;

final class MerchantPaymentLinkNotFound extends RuntimeException
{
    public static function make(): self
    {
        return new self('No such payment link on this tenant and world.');
    }
}
