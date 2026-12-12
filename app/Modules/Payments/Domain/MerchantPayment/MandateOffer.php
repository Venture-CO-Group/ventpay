<?php

declare(strict_types=1);

namespace App\Modules\Payments\Domain\MerchantPayment;

use App\Modules\Platform\Domain\Money\Money;
use InvalidArgumentException;

/**
 * The consent a guest is ASKED for when their card is saved for later
 * (12.3, ADR 0012 14. (a)): for this merchant, for these purposes, up to this
 * much per charge. The consumer app supplies only the text and its version;
 * it becomes a mandate only from the provider's read-back confirmation.
 */
final readonly class MandateOffer
{
    /**
     * The longest text a guest is shown: what the provider's hosted page can
     * carry beside its pay button (Stripe: 1200 characters). A longer one
     * would go through ventPay's own page (`/m/pay`, V4c), not cut short.
     */
    public const TEXT_LIMIT = 1200;

    /**
     * On ventPay's own page (`/m/pay`, V4c) the text is not squeezed beside a
     * provider's button: the limit the V0 draft set (ADR 0012 7., PLAN „A V4a
     * eltérései" 1.).
     */
    public const PAGE_TEXT_LIMIT = 4000;

    /**
     * @param  list<MerchantPaymentPurpose>  $purposes
     */
    public function __construct(
        public string $textVersion,
        public string $text,
        public array $purposes,
        public Money $maxAmount,
    ) {
        if ($purposes === [] || trim($text) === '' || trim($textVersion) === '' || ! $maxAmount->isPositive()) {
            throw new InvalidArgumentException('A mandate needs a text, a version, a purpose and a positive ceiling.');
        }
    }

    /**
     * @return list<string>
     */
    public function purposeValues(): array
    {
        return array_map(fn (MerchantPaymentPurpose $p): string => $p->value, $this->purposes);
    }
}
