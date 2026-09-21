<?php

declare(strict_types=1);

namespace App\Modules\Invoicing\Domain\Invoicing;

use App\Modules\Platform\Domain\Money\Money;
use InvalidArgumentException;

/**
 * What a fiscal document says about the money, in full.
 *
 * NET, VAT AND GROSS ALL THREE, because the provider states plainly that it
 * calculates nothing: *"Számlázz.hu does not calculate amounts from item data,
 * so all amounts shown on the invoice must be provided explicitly."* It then
 * validates that they add up.
 *
 * That sentence also settles an open question this packet inherited
 * (HUMAN-QUEUE #62 (c)). A credit note's VAT is apportioned from the
 * document's frozen tax by largest remainder, so that the parts add up to the
 * whole — a figure no rate could reproduce. The worry was that the provider
 * would derive its own and the VAT return would disagree with the ledger. It
 * does not derive anything: we send our figure, it prints our figure, and the
 * two agree by construction.
 *
 * THE RATE TRAVELS TOO, and separately from the amounts. On a zero-rated
 * supply the VAT is nothing and the rate is a legal basis — the two are not
 * the same fact, and deriving one from the other is how a reverse-charge
 * invoice ends up claiming a zero per cent domestic rate.
 */
final readonly class FiscalAmounts
{
    public function __construct(
        public Money $net,
        public Money $vat,
        public Money $gross,
        /**
         * The provider's word for the rate: "27" for a percentage, or a code
         * like "AAM" or "EU" where the supply is not taxed here. The mapping
         * from a treatment to that word is the adapter's, because the words
         * are the provider's dictionary.
         */
        public string $rate,
    ) {
        if (! $net->plus($vat)->equals($gross)) {
            // Refused here rather than at the provider. The document would be
            // rejected — the provider checks exactly this — and a rejection is
            // never retried, so the supply would go uninvoiced while the error
            // says something about arithmetic rather than about us.
            throw new InvalidArgumentException(sprintf(
                'A fiscal document must add up: %s net plus %s VAT is not %s gross.',
                $net->formatted(),
                $vat->formatted(),
                $gross->formatted(),
            ));
        }
    }
}
