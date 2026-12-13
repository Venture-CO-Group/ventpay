<?php

declare(strict_types=1);

namespace App\Modules\Payments\Domain\PaymentLink;

/**
 * How paying a link with a saved platform card ended (Connect V6b): where to
 * send the guest (ventPay's own done page, or its `/r/` link to a new hosted
 * page when the issuer wants the guest), or the page to show again — with the
 * reason in `problem` when something was refused.
 */
final readonly class MerchantPaymentLinkCardOutcome
{
    /** `mandate_not_accepted`, `card_not_available`, `card_declined`. */
    public function __construct(
        public ?string $redirectUrl,
        public MerchantPaymentLinkPage $page,
        public ?string $problem = null,
    ) {}
}
