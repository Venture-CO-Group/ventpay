<?php

declare(strict_types=1);

namespace App\Modules\Invoicing\Domain\Invoicing;

/**
 * The buyer, as a fiscal document has to state them.
 *
 * All four fields are required, and that is not this module's opinion: the
 * provider's schema makes `nev`, `irsz`, `telepules` and `cim` mandatory on
 * every invoice, and a document missing one is REJECTED — a refusal this
 * system never retries. Refusing here, where the caller can still do
 * something about it, is the whole reason this object exists rather than four
 * nullable strings on the request.
 */
final readonly class FiscalParty
{
    public function __construct(
        public string $name,
        public string $postalCode,
        public string $city,
        public string $street,
        public string $country,
        /** Their HUNGARIAN tax number, when they have one. Printed, never validated here. */
        public ?string $taxNumber = null,
        /**
         * Their EU VAT number — a buyer elsewhere in the Union (#119). A
         * field of its own: an invoice carries the domestic and the
         * community number in different places, and the community one in the
         * domestic place is a wrong invoice.
         */
        public ?string $euVatNumber = null,
        /** Only a merchant's guest may carry one (Connect V7b): where the provider sends the document. */
        public ?string $email = null,
    ) {}
}
