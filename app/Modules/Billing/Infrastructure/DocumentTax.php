<?php

declare(strict_types=1);

namespace App\Modules\Billing\Infrastructure;

use App\Modules\Billing\Domain\Documents\LineTax;
use App\Modules\Billing\Domain\Documents\SupplyDate;
use App\Modules\Customers\Domain\Contracts\Customers;
use App\Modules\Payments\Domain\Contracts\Payments;
use App\Modules\Platform\Domain\Contracts\Tenants;
use App\Modules\Platform\Domain\Money\Money;
use App\Modules\Tax\Domain\Contracts\TaxEngine;
use App\Modules\Tax\Domain\Contracts\TaxRates;
use App\Modules\Tax\Domain\CountryCode;
use App\Modules\Tax\Domain\Evidence;
use App\Modules\Tax\Domain\EvidenceKind;
use App\Modules\Tax\Domain\TaxContext;
use App\Modules\Tax\Domain\TaxTreatment;
use App\Modules\Tax\Domain\UndeterminableTax;
use App\Modules\Tax\Domain\VatNumber;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Config;
use InvalidArgumentException;

/**
 * The tax on one billing document, asked of the Tax module (HUMAN-QUEUE #73).
 *
 * Billing gathers what the engine needs — where the customer is, whether it is
 * a business, the amount and the day of supply — through the other modules'
 * Domain contracts, and writes back what the engine decided. It decides
 * nothing itself: no rate, no treatment, no default. When the engine cannot
 * decide, the answer is a reason for a person, never a number.
 *
 * The tax is determined ONCE, on the document's net, and the lines get a split
 * of that one figure (`LineTax`): the fiscal document states one net and one
 * VAT amount, and one rounding in an amount's life is the rule.
 */
final readonly class DocumentTax
{
    public const RATE_CHANGED = 'rate_changed_within_document';

    public const INVALID_TAX_IDENTITY = 'invalid_tax_identity';

    public function __construct(
        private Customers $customers,
        private Payments $payments,
        private TaxEngine $engine,
        private TaxRates $rates,
        private Tenants $tenants,
    ) {}

    /**
     * @param  list<array{amount: Money, tax_point_at: Carbon}>  $lines
     * @param  Carbon  $periodEnd  the end of the window served; the day of
     *                             supply the fiscal document will state is
     *                             derived from it (`SupplyDate`)
     * @param  Carbon  $raisedAt  when the draft was raised: the day of supply
     *                            when that is earlier (billed in advance)
     */
    public function assess(string $customerId, Money $subtotal, array $lines, Carbon $periodEnd, Carbon $raisedAt, string $rateKind = 'standard', bool $withoutNetwork = false): AssessedTax
    {
        $country = $this->customers->billingCountry($customerId);

        if ($country === null || ! $this->isCountry($country)) {
            // Nowhere to put the supply. Not a consumer at home by default:
            // "HU unless told otherwise" is exactly the invented fact the
            // engine refuses to make, one layer further out.
            return AssessedTax::review('insufficient_evidence', $subtotal);
        }

        $identity = $this->customers->billingTaxIdentity($customerId);
        $vatNumber = null;

        if ($identity !== null && VatNumber::looksValid($identity->value)) {
            $vatNumber = $identity->value;
        } elseif ($identity !== null && $this->needsCommunityNumber($country, $identity->country)) {
            // A business in another member state — or a number from one
            // country with an address in another — whose identifier is not a
            // community VAT number. Reading it as a consumer would charge OSS
            // VAT to a company that may be reverse-charge eligible; reading it
            // as a business would leave the place of supply resting on a
            // number nobody can check. A Hungarian adószám with an Austrian
            // address used to fall through here to OSS at the Austrian rate:
            // a business treated as a consumer, at 20% instead of 27%.
            return AssessedTax::review(self::INVALID_TAX_IDENTITY, $subtotal);
        }
        // Otherwise either a domestic tax number at a domestic address (a
        // Hungarian adószám is not a community VAT number: a business, taxed
        // at home either way), or a business outside the Union (an EIN, a
        // Swiss UID), where the treatment is outside the scope whatever it is.

        // Whether anyone has actually confirmed this identity BELONGS to this
        // customer's own country (specifikáció 11.3) — never from
        // `VatNumber::looksValid()`, which only checks the SHAPE of what the
        // customer typed, and never from a live VIES check, which can only
        // ever answer for a community VAT number and cannot speak to a
        // non-Union identifier, or to whether a real EU number is actually
        // THIS customer's, at all (PR #104 second review, finding B1:
        // `isBusiness` alone used to be enough to skip the Tax engine's
        // independent-evidence gate outside the Union, and `isBusiness` is
        // nothing more than "a tax identity was recorded" — which
        // `setTaxIdentity()` accepts unvalidated, by design). `validated_at`
        // is the one thing on the stored identity that is NOT the customer's
        // own word; nothing sets it yet (the confirmation act specifikáció
        // 11.3 promises is not built), so today this is always false outside
        // the Union — which is the safe reading, not a bug this fixes around.
        $businessIdentityVerified = $identity !== null
            && $identity->validatedAt !== null
            && strtoupper($identity->country) === strtoupper($country);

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
            // client-supplied or checkout-metadata country instead, and
            // `DocumentTax` has no way to tell the difference once it is
            // stored — see HUMAN-QUEUE #107 (b), which asks for the
            // contract test that closes this. If that source ever changes (a
            // provider-reported card country, say), the KIND recorded here
            // has to change with it: the Tax engine's independent-evidence
            // gate is an ALLOWLIST of kinds it trusts for this (`IpCountry`,
            // `PaymentMethodCountry`), not "anything that is not the
            // address" — so a source change that keeps the old kind would
            // silently keep trusting a signal that is no longer what the
            // kind says it is.
            $evidence[] = new Evidence(EvidenceKind::IpCountry, $mandateCountry);
        }

        // The day the fiscal document will state as its fulfilment date, from
        // the same function the invoicer reads — the rate is asked for THAT
        // day. The lines' own tax points are checked against it below.
        $suppliedOn = SupplyDate::of($periodEnd, $this->tenants->timezone(), $raisedAt);
        $dates = $this->supplyDates($lines, $suppliedOn);

        try {
            $decision = $this->engine->determine(new TaxContext(
                customerCountry: $country,
                isBusiness: $identity !== null,
                vatNumber: $vatNumber,
                evidence: $evidence,
                amount: $subtotal,
                suppliedOn: $suppliedOn,
                rateKind: $rateKind,
                businessIdentityVerified: $businessIdentityVerified,
                // The name the buyer bills under, checked against the name
                // the VIES service holds for the number (#75).
                buyerName: $this->customers->find($customerId)->name,
                // A preview may not ask the VIES service (UI v2 U6, review).
                withoutNetwork: $withoutNetwork,
            ));
        } catch (UndeterminableTax $e) {
            return AssessedTax::review($e->reason, $subtotal);
        }

        if ($decision->treatment === TaxTreatment::ManualReview) {
            return AssessedTax::review((string) $decision->reviewReason?->value, $subtotal);
        }

        if ($decision->taxRateId !== null && $decision->placeOfSupply !== null) {
            foreach ($dates as $date) {
                $rate = $this->rates->inForce($decision->placeOfSupply, $rateKind, $date);

                if ($rate === null) {
                    // An earlier line's day has no rate on file at all: that is
                    // a missing rate, and the reviewer should start there.
                    return AssessedTax::review(UndeterminableTax::NO_RATE, $subtotal);
                }

                if ($rate->id !== $decision->taxRateId) {
                    // A rate changed inside the document's window — between a
                    // line's own tax point and the day the document states.
                    // One rate for both would be a false statement about one
                    // of them; two on one fiscal document is a split a person
                    // makes.
                    return AssessedTax::review(self::RATE_CHANGED, $subtotal);
                }
            }
        }

        return AssessedTax::decided(
            $decision,
            LineTax::split(
                $decision->taxAmount->amountMinor,
                array_map(fn (array $line): int => $line['amount']->amountMinor, $lines),
            ),
        );
    }

    /**
     * The lines' tax points as calendar days in the tenant's zone, oldest first.
     *
     * The tenant's day, not UTC's: midnight in Budapest is 23:00 the day before
     * in UTC, and a rate that starts on the first of the month would be missed
     * by the very document it was meant for.
     *
     * @param  list<array{amount: Money, tax_point_at: Carbon}>  $lines
     * @return non-empty-list<string>
     */
    private function supplyDates(array $lines, string $suppliedOn): array
    {
        if ($lines === []) {
            throw new InvalidArgumentException('A document without lines has no day of supply.');
        }

        $zone = $this->tenants->timezone();

        $dates = array_values(array_unique([
            $suppliedOn,
            ...array_map(
                fn (array $line): string => $line['tax_point_at']->copy()->setTimezone($zone)->toDateString(),
                $lines,
            ),
        ]));

        sort($dates);

        return $dates;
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

    /**
     * Whether a non-VAT-shaped identifier is not enough to act on: the
     * customer is in another member state, or the identifier's country is not
     * the address's.
     */
    private function needsCommunityNumber(string $billingCountry, string $identityCountry): bool
    {
        $billing = strtoupper($billingCountry);

        if (strtoupper($identityCountry) !== $billing) {
            return true;
        }

        $union = array_map('strtoupper', (array) Config::get('ventpay.tax.eu_member_states', []));

        return $billing !== $this->homeCountry() && in_array($billing, $union, true);
    }

    private function homeCountry(): string
    {
        return strtoupper((string) Config::get('ventpay.tax.home_country'));
    }
}
