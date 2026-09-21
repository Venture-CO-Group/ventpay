<?php

declare(strict_types=1);

namespace App\Modules\Customers\Domain;

/**
 * Where a customer is, as the rest of the system may see it.
 *
 * Read-only and separate from `CustomerRef`, which is deliberately thin —
 * "nothing about a person should travel further than it has to". An address
 * has to travel exactly once: onto the invoice, because the provider's schema
 * makes the postcode, the city and the street REQUIRED on every fiscal
 * document. Anyone asking for it is saying so.
 */
final readonly class BillingAddressRef
{
    public function __construct(
        public string $country,
        public ?string $postalCode = null,
        public ?string $city = null,
        public ?string $line1 = null,
        public ?string $line2 = null,
    ) {}

    /**
     * Whether this is enough to put on an invoice.
     *
     * The provider refuses a document without the three, and a rejection is
     * never retried — so the caller has to be able to ask BEFORE it sends,
     * rather than learn it from an error code.
     */
    public function isInvoiceable(): bool
    {
        return trim((string) $this->postalCode) !== ''
            && trim((string) $this->city) !== ''
            && trim((string) $this->line1) !== '';
    }

    public function street(): string
    {
        return trim($this->line1.' '.$this->line2);
    }
}
