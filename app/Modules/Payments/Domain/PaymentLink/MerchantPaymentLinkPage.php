<?php

declare(strict_types=1);

namespace App\Modules\Payments\Domain\PaymentLink;

use App\Modules\Payments\Domain\MerchantPayment\MerchantPaymentPurpose;
use App\Modules\Payments\Domain\MerchantPayment\PlatformCardChoice;
use App\Modules\Platform\Domain\Money\Money;

/**
 * What `/m/pay/{token}` may show (ADR 0012 14. (d)): the merchant's name,
 * the amount and the purpose — and the mandate text the guest is asked to
 * accept. No guest name, e-mail or reference: the link may be forwarded.
 *
 * `state` is the link's, or `processing` when a hosted page of it was just
 * paid and the provider has not said so yet.
 */
final readonly class MerchantPaymentLinkPage
{
    public function __construct(
        public string $state,
        public string $merchantName,
        public Money $amount,
        public MerchantPaymentPurpose $purpose,
        public ?string $description,
        public ?string $mandateText,
        public bool $livemode,
        // How many charges a day the mandate allows (#161); null without one.
        public ?int $mandateChargesPerDay = null,
        /**
         * V6b: the guest's own platform cards the page offers, and the digest of
         * the mandate text shown beside them — empty and null unless the link
         * asked for it, has a mandate, and is open.
         *
         * @var list<PlatformCardChoice>
         */
        public array $savedCards = [],
        public ?string $mandateDigest = null,
    ) {}

    public function withState(string $state): self
    {
        return new self($state, $this->merchantName, $this->amount, $this->purpose, $this->description, $this->mandateText, $this->livemode, $this->mandateChargesPerDay, $this->savedCards, $this->mandateDigest);
    }
}
