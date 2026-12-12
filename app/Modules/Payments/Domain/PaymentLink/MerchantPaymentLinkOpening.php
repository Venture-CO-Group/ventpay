<?php

declare(strict_types=1);

namespace App\Modules\Payments\Domain\PaymentLink;

/**
 * The answer to opening a link: where to send the guest (ventPay's own
 * `/r/` link to the hosted page), or the page to show instead.
 */
final readonly class MerchantPaymentLinkOpening
{
    public function __construct(
        public ?string $redirectUrl,
        public MerchantPaymentLinkPage $page,
    ) {}
}
