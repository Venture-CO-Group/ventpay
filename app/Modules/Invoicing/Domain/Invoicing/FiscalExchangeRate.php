<?php

declare(strict_types=1);

namespace App\Modules\Invoicing\Domain\Invoicing;

use App\Modules\Fx\Domain\AppliedRate;
use InvalidArgumentException;

/**
 * The quotation a foreign-currency fiscal document states (M6.16).
 *
 * Hungarian law wants the VAT of a foreign-currency invoice in forint, and the
 * provider computes that from this rate — so the document has to carry the
 * one the books convert at, by its id and its figure.
 *
 * `perUnit` is forint for ONE unit of the currency, as a decimal STRING: never
 * a float, and never one of the quotation's own hundred (the MNB quotes some
 * currencies per 100).
 */
final readonly class FiscalExchangeRate
{
    /** Who published it, by the name the invoice prints. */
    public const BANK = 'MNB';

    /** @param numeric-string $perUnit */
    private function __construct(public string $rateId, public string $perUnit) {}

    public static function of(AppliedRate $rate): self
    {
        if (preg_match('/^\d+(\.\d+)?\z/', $rate->rate) !== 1 || ! is_numeric($rate->rate) || $rate->unit < 1) {
            throw new InvalidArgumentException("Quotation {$rate->rateId} is not a decimal rate per a whole unit.");
        }

        // The unit is a power of ten, so the division is exact at this scale.
        $perUnit = bcdiv($rate->rate, (string) $rate->unit, 12);
        $perUnit = rtrim(rtrim($perUnit, '0'), '.');

        if (! is_numeric($perUnit) || bccomp($perUnit, '0', 12) !== 1) {
            throw new InvalidArgumentException("Quotation {$rate->rateId} is not a positive rate.");
        }

        return new self($rate->rateId, $perUnit);
    }
}
