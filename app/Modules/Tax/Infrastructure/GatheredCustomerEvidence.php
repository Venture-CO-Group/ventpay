<?php

declare(strict_types=1);

namespace App\Modules\Tax\Infrastructure;

use App\Modules\Customers\Domain\Contracts\Customers;
use App\Modules\Payments\Domain\Contracts\Payments;
use App\Modules\Tax\Domain\Contracts\CustomerEvidence;
use App\Modules\Tax\Domain\CountryCode;
use App\Modules\Tax\Domain\Evidence;
use App\Modules\Tax\Domain\EvidenceKind;
use InvalidArgumentException;

/**
 * The evidence of a customer's place, from the modules that hold it.
 *
 * Moved here from `DocumentTax` (M7.3) unchanged in what it gathers and in
 * what order, so the document's tax and the price's country read the same
 * facts.
 */
final readonly class GatheredCustomerEvidence implements CustomerEvidence
{
    public function __construct(
        private Customers $customers,
        private Payments $payments,
    ) {}

    public function gather(string $customerId): array
    {
        $country = $this->customers->billingCountry($customerId);

        if ($country === null || ! $this->isCountry($country)) {
            return [];
        }

        $evidence = [new Evidence(EvidenceKind::BillingAddress, $country)];

        // Where the card was issued (#107 (a)): evidence a VPN does not move,
        // from the provider's own answer about the card. With it beside the
        // address, a cross-border consumer has the two pieces that agree; a
        // card from elsewhere is a contradiction a person looks at.
        $cardCountry = $this->payments->paymentMethodCountryFor($customerId);

        if ($cardCountry !== null && $this->isCountry($cardCountry)) {
            $evidence[] = new Evidence(EvidenceKind::PaymentMethodCountry, $cardCountry);
        }

        $mandateCountry = $this->payments->mandateCountryFor($customerId);

        if ($mandateCountry !== null && $this->isCountry($mandateCountry)) {
            // Where the customer gave consent — the request's country, never
            // the address (specifikáció 21.4). The second piece of location
            // evidence a cross-border consumer needs (11.2), and — since
            // HUMAN-QUEUE #46 (reopened) — the one piece of evidence a
            // non-Union consumer needs on its own.
            //
            // Recorded as `IpCountry` because `mandateCountryFor()` is
            // server-side BY CONTRACT (`Payments::acceptMandate()` is meant to
            // take the country from the request's IP, never from a field the
            // client sends and never copied from the billing address) — which
            // is what would make it independent. NOT YET ENFORCED: nothing
            // today stops a caller of `acceptMandate()` from passing a
            // client-supplied or checkout-metadata country instead, and this
            // class has no way to tell the difference once it is stored — see
            // HUMAN-QUEUE #107 (b), which asks for the contract test that
            // closes this. If that source ever changes (a provider-reported
            // card country, say), the KIND recorded here has to change with
            // it: the Tax engine's independent-evidence gate is an ALLOWLIST
            // of kinds it trusts for this (`IpCountry`, `PaymentMethodCountry`),
            // not "anything that is not the address".
            $evidence[] = new Evidence(EvidenceKind::IpCountry, $mandateCountry);
        }

        return $evidence;
    }

    private function isCountry(string $value): bool
    {
        try {
            CountryCode::parse($value);

            return true;
        } catch (InvalidArgumentException) {
            return false;
        }
    }
}
