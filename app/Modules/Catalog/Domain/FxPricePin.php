<?php

declare(strict_types=1);

namespace App\Modules\Catalog\Domain;

use InvalidArgumentException;

/**
 * An MNB-derived price, frozen (HUMAN-QUEUE #178 (e), specifikáció 7.4).
 *
 * The amount is the one conversion's rounded result in the requested currency's
 * minor unit; the rate ids and the quotation day are the evidence it was made
 * from. A phase stores it when it opens, and every later resolution on that
 * phase is handed it back — the resolver then asks no rate at all, so neither
 * the market nor the tenant's switch can move a running price.
 */
final readonly class FxPricePin
{
    /**
     * @param  list<string>  $rateIds  the `fx_rates` rows the conversion used (one when the base
     *                                 or the target is the book currency, two otherwise)
     * @param  string  $quoteDate  the OLDEST quotation's day, Y-m-d
     */
    public function __construct(
        public int $amountMinor,
        public array $rateIds,
        public string $quoteDate,
        /** The currency the amount is in — the one the phase was sold in. */
        public string $currency,
        /** The currency it was converted from, as the tenant had it when the phase opened. */
        public string $baseCurrency,
    ) {
        if ($amountMinor <= 0) {
            throw new InvalidArgumentException('A derived price is positive; one that rounds to nothing is not for sale.');
        }

        if ($currency === $baseCurrency) {
            throw new InvalidArgumentException('A derived price is in another currency than the one it is derived from.');
        }

        if ($rateIds === [] || preg_match('/^\d{4}-\d{2}-\d{2}$/', $quoteDate) !== 1) {
            throw new InvalidArgumentException('A derived price names the quotations it came from.');
        }
    }
}
