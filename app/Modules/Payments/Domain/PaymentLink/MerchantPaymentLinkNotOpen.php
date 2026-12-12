<?php

declare(strict_types=1);

namespace App\Modules\Payments\Domain\PaymentLink;

use App\Modules\Platform\Domain\Problem\Conflict;
use RuntimeException;

/** A paid, expired or revoked link cannot be revoked again. */
final class MerchantPaymentLinkNotOpen extends RuntimeException implements Conflict
{
    public static function in(MerchantPaymentLinkStatus $status): self
    {
        return new self("The payment link is {$status->value}.");
    }

    public function problemType(): string
    {
        return 'merchant-payment-link-not-open';
    }
}
