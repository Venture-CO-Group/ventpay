<?php

declare(strict_types=1);

namespace App\Modules\Payments\Domain\Merchant;

/**
 * What a consuming app hands in to create a merchant (POST /v1/merchants).
 * Of all this ventPay keeps the reference, the display name, the country,
 * the currency and the category; the rest is prefill for the provider's
 * onboarding (ADR 0012 4.: ventPay does no KYC and stores no KYC data).
 */
final readonly class MerchantDraft
{
    /**
     * @param  array{line1: string, line2?: ?string, city: string, postal_code: string, country: string}|null  $registeredAddress
     * @param  array{first_name?: string, last_name?: string, email?: string, phone?: string}|null  $representative
     */
    public function __construct(
        public string $externalRef,
        public LegalForm $legalForm,
        public string $legalName,
        public ?string $displayName,
        public string $email,
        public ?string $phone,
        public ?string $url,
        public BusinessCategory $businessCategory,
        public string $country,
        public string $currency,
        public ?string $taxNumber,
        public ?string $euVatNumber,
        public ?array $registeredAddress,
        public ?array $representative,
    ) {}
}
