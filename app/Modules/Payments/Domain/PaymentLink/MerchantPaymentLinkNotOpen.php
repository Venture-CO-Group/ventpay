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

    /** A payment on the link is with the provider: it may still succeed. */
    public static function processing(): self
    {
        return new self('A payment on the payment link is being processed; it cannot be revoked now.');
    }

    public function problemType(): string
    {
        return 'merchant-payment-link-not-open';
    }
}
