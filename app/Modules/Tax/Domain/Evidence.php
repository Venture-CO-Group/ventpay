<?php

declare(strict_types=1);

namespace App\Modules\Tax\Domain;

use InvalidArgumentException;

/**
 * One indication of where the customer is (specifikáció 11.2).
 *
 * A country code and nothing else, and the constructor is where that is
 * enforced rather than at the database or at the caller. The IP-derived
 * evidence is the reason: an address reaches this boundary, a country leaves
 * it, and a type that accepted any string would make "we only store the
 * country" a thing people remember to do instead of a thing that is true.
 */
final readonly class Evidence
{
    /** Normalised, for the same reason the context's is. */
    public string $country;

    public function __construct(
        public EvidenceKind $kind,
        string $country,
    ) {
        // Case-insensitive, because normalising is CountryCode's job and this
        // check is about something else: the message. An IP address or an
        // e-mail arriving here is the failure this class exists to prevent, and
        // "not an assigned ISO code" would not tell the caller what they did.
        if (preg_match('/^[A-Za-z]{2}$/', trim($country)) !== 1) {
            throw new InvalidArgumentException(
                "'{$country}' is not an ISO 3166-1 alpha-2 country code. Evidence carries a country and "
                .'nothing else — an address, an IP or a phone number must be reduced before it gets here.'
            );
        }

        // And against the standard, through the same type the context uses. A
        // Greek customer whose evidence pipeline hands over the VAT prefix
        // would otherwise contradict their own GR country on every invoice, and
        // sit in the review queue for ever.
        $this->country = CountryCode::parse($country)->value;
    }
}
