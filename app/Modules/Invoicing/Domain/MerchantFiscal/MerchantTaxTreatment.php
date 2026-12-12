<?php

declare(strict_types=1);

namespace App\Modules\Invoicing\Domain\MerchantFiscal;

use App\Modules\Invoicing\Domain\Invoicing\FiscalAmounts;
use App\Modules\Platform\Domain\Money\Money;
use App\Modules\Platform\Domain\Money\Percentage;
use Illuminate\Support\Facades\Config;
use InvalidArgumentException;

/**
 * How a merchant's gross payment splits into net and VAT (ADR 0012 8. (b)).
 *
 * The rate is NEVER a constant here (11th prohibition): it arrives as basis
 * points read from the ventPay tax-rate table on the day of supply. The gross
 * is the truth — the guest paid it — and the net comes out of it with ONE
 * rounding, so the two parts add up to the gross to the minor unit.
 */
final readonly class MerchantTaxTreatment
{
    private function __construct(
        public ?int $rateBps,
        public ?string $taxRateId,
    ) {}

    /** An alanyi adómentes merchant: no VAT on the document (the mandatory text is configuration). */
    public static function subjectExempt(): self
    {
        return new self(null, null);
    }

    public static function rated(int $rateBps, string $taxRateId): self
    {
        if ($rateBps < 0) {
            throw new InvalidArgumentException('A rate cannot be negative.');
        }

        return new self($rateBps, $taxRateId);
    }

    public function isExempt(): bool
    {
        return $this->rateBps === null;
    }

    public function amountsFor(Money $gross): FiscalAmounts
    {
        if ($this->rateBps === null) {
            return new FiscalAmounts(
                net: $gross,
                vat: Money::zero($gross->currency),
                gross: $gross,
                rate: (string) Config::get('ventpay.invoicing.merchant.subject_exempt_vat_code', 'AAM'),
            );
        }

        if ($this->rateBps % 100 !== 0) {
            // The provider takes a whole-percent code; rounding 13.5 to 13 would put a rate on the
            // document that its VAT amount contradicts.
            throw new InvalidArgumentException("A rate of {$this->rateBps} basis points cannot be stated as a whole-percent code.");
        }

        $rate = Percentage::ofBasisPoints($this->rateBps);
        $vat = $gross->taxOf($rate);

        return new FiscalAmounts(
            net: $gross->minus($vat),
            vat: $vat,
            gross: $gross,
            rate: (string) intdiv($this->rateBps, 100),
        );
    }
}
