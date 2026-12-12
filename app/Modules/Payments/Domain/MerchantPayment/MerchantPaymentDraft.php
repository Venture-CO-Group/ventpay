<?php

declare(strict_types=1);

namespace App\Modules\Payments\Domain\MerchantPayment;

use App\Modules\Platform\Domain\Money\Money;

/**
 * A guest payment to mirror, as ventPay opened it on the merchant's account.
 *
 * The fee comes as the tenant's SCHEDULE, not as an amount: the mirror
 * computes it, so the one rounding happens in one place.
 *
 * The provider references are ventPay's own provider objects — the only keys
 * an incoming event may ever resolve this payment by (ADR 0012 11., security
 * review B1). They never reach `/v1`.
 */
final readonly class MerchantPaymentDraft
{
    public function __construct(
        public string $merchantId,
        public string $customerId,
        public MerchantPaymentPurpose $purpose,
        public Money $amount,
        public PlatformFeeSchedule $feeSchedule,
        public string $provider,
        public bool $offSession = false,
        public ?string $paymentMethodId = null,
        public ?string $externalRef = null,
        public ?string $checkoutReference = null,
        public ?string $intentReference = null,
        public ?string $chargeReference = null,
        /** Set when the card is to be saved for off-session use (12.3). */
        public ?MandateOffer $mandateOffer = null,
        /**
         * The hosted page's item name and return addresses (V4b): kept so a
         * guest the issuer wants back can be sent to a new page later.
         */
        public ?string $description = null,
        public ?string $successUrl = null,
        public ?string $cancelUrl = null,
        /**
         * An off-session charge is born `processing`, naming its account, and
         * committed BEFORE the provider call: a process that dies mid-call
         * leaves a row the sweeper settles with the same key (V4b review, B1).
         */
        public MerchantPaymentStatus $initialStatus = MerchantPaymentStatus::RequiresPaymentMethod,
        public ?string $accountReference = null,
        /** The caller's `Idempotency-Key`, bound to the record. */
        public ?string $requestKey = null,
    ) {}
}
