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
     */
    public function assess(string $customerId, Money $subtotal, array $lines, Carbon $periodEnd, string $rateKind = 'standard'): AssessedTax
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

        $evidence = [new Evidence(EvidenceKind::BillingAddress, $country)];
        $mandateCountry = $this->payments->mandateCountryFor($customerId);

        if ($mandateCountry !== null && $this->isCountry($mandateCountry)) {
            // Where the customer gave consent — the request's country, never
            // the address (specifikáció 21.4). The second piece of location
            // evidence a cross-border consumer needs (11.2).
            $evidence[] = new Evidence(EvidenceKind::IpCountry, $mandateCountry);
        }

        // The day the fiscal document will state as its fulfilment date, from
        // the same function the invoicer reads — the rate is asked for THAT
        // day. The lines' own tax points are checked against it below.
        $suppliedOn = SupplyDate::of($periodEnd, $this->tenants->timezone());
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
