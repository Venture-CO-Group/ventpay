<?php

declare(strict_types=1);

namespace App\Modules\Payments\Domain\Gateway;

use App\Modules\Payments\Domain\Merchant\BusinessCategory;
use App\Modules\Payments\Domain\Merchant\LegalForm;

/**
 * A merchant's provider account, prefilled (ADR 0012 3.1, 4.).
 *
 * Prefill only: what is here goes on to the provider and is NOT kept by
 * ventPay — KYC is the provider's (owner decision 2026-12-11, D2). The
 * account's configuration (who collects requirements, who bears losses, who
 * pays the fee, which dashboard) is the adapter's fixed choice, not a field:
 * it cannot be changed once set, so no caller gets to vary it.
 */
final readonly class ConnectedAccountRequest
{
    /**
     * @param  array{line1: string, line2?: ?string, city: string, postal_code: string, country: string}|null  $registeredAddress
     * @param  array{first_name?: string, last_name?: string, email?: string, phone?: string}|null  $representative
     */
    public function __construct(
        /** The consumer's `external_ref`: stable across retries, a label on the provider's side to read back by. */
        public string $merchantId,
        public string $country,
        public string $currency,
        public LegalForm $legalForm,
        public string $legalName,
        public ?string $displayName,
        public string $email,
        public ?string $phone,
        public ?string $url,
        public BusinessCategory $businessCategory,
        public ?string $taxNumber,
        public ?string $euVatNumber,
        public ?array $registeredAddress,
        public ?array $representative,
        /** Derived from the merchant, never random (spec 12.4). */
        public string $idempotencyKey,
    ) {}
}
