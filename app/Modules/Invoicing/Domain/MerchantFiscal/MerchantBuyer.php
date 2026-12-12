<?php

declare(strict_types=1);

namespace App\Modules\Invoicing\Domain\MerchantFiscal;

/**
 * A merchant's guest as an invoice names them (HUMAN-QUEUE #152 (e)): what the
 * consumer app gives, and what the provider requires — a name and a complete
 * address (postcode, city, street). PERSONAL DATA: it is never logged, audited
 * or put in an event.
 */
final readonly class MerchantBuyer
{
    public function __construct(
        public string $name,
        public string $country,
        public string $postalCode,
        public string $city,
        public string $street,
        public ?string $taxNumber = null,
        public ?string $euVatNumber = null,
        public ?string $email = null,
    ) {}

    /** @return array<string, string|null> */
    public function toArray(): array
    {
        return [
            'name' => $this->name,
            'country' => $this->country,
            'postal_code' => $this->postalCode,
            'city' => $this->city,
            'street' => $this->street,
            'tax_number' => $this->taxNumber,
            'eu_vat_number' => $this->euVatNumber,
            'email' => $this->email,
        ];
    }
}
