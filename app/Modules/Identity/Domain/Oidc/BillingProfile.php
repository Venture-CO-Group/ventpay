<?php

declare(strict_types=1);

namespace App\Modules\Identity\Domain\Oidc;

/**
 * The billing details ventSSO releases under `venture:billing` and
 * `venture:company` — only when the person consented to share them with
 * ventPay. Every field is optional: a missing one is asked for at checkout,
 * and ventSSO's progressive profiling keeps the answer for next time.
 *
 * Claim names are ventSSO's (config/claims.php there): billing_address
 * (OIDC address shape), company_name, tax_number, eu_vat_number.
 */
final readonly class BillingProfile
{
    /**
     * @param  array{street_address?: string, locality?: string, postal_code?: string, country?: string, region?: string}|null  $address
     */
    public function __construct(
        public ?array $address = null,
        public ?string $companyName = null,
        public ?string $taxNumber = null,
        public ?string $euVatNumber = null,
    ) {}

    /**
     * @param  array<string, mixed>  $claims
     */
    public static function fromClaims(array $claims): self
    {
        $string = static fn (string $key): ?string => is_string($claims[$key] ?? null) && trim($claims[$key]) !== ''
            ? trim($claims[$key])
            : null;

        $address = null;
        $raw = $claims['billing_address'] ?? null;

        if (is_array($raw)) {
            $address = [];
            foreach (['street_address', 'locality', 'postal_code', 'country', 'region'] as $part) {
                if (is_string($raw[$part] ?? null) && trim($raw[$part]) !== '') {
                    $address[$part] = trim($raw[$part]);
                }
            }
            $address = $address === [] ? null : $address;
        }

        return new self(
            address: $address,
            companyName: $string('company_name'),
            taxNumber: $string('tax_number'),
            euVatNumber: $string('eu_vat_number'),
        );
    }

    public function isEmpty(): bool
    {
        return $this->address === null && $this->companyName === null
            && $this->taxNumber === null && $this->euVatNumber === null;
    }

    /**
     * What the checkout still has to ask for before an invoice can be issued
     * to a business (a consumer needs only the address).
     *
     * @return list<string>
     */
    public function missingForBusiness(): array
    {
        $missing = [];

        if ($this->address === null || ! isset($this->address['country'], $this->address['postal_code'], $this->address['locality'], $this->address['street_address'])) {
            $missing[] = 'billing_address';
        }
        if ($this->companyName === null) {
            $missing[] = 'company_name';
        }
        if ($this->taxNumber === null && $this->euVatNumber === null) {
            $missing[] = 'tax_number';
        }

        return $missing;
    }
}
