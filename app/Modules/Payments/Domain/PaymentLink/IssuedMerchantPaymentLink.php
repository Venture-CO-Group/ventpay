<?php

declare(strict_types=1);

namespace App\Modules\Payments\Domain\PaymentLink;

/**
 * A created link, and its address — once (ADR 0007): only the token's hash
 * is kept, so a repeat of the same request gets the link without `url`.
 */
final readonly class IssuedMerchantPaymentLink
{
    public function __construct(
        public MerchantPaymentLinkView $link,
        public ?string $url,
    ) {}
}
