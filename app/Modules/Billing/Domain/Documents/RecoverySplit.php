<?php

declare(strict_types=1);

namespace App\Modules\Billing\Domain\Documents;

use App\Modules\Platform\Domain\Money\Allocator;
use App\Modules\Platform\Domain\Money\Money;

/**
 * How money arriving on a written-off claim is booked (HUMAN-QUEUE #91, owner
 * decision 2026-10-15: other income, and the VAT comes back).
 *
 * CUMULATIVE, against what the document already recovered (A13 reviews): the
 * claim's standing gross is split over its [net, tax] once, for everything
 * recovered so far, and this payment takes the difference — so two payments
 * never book the same income twice, the tax parts add up to the standing tax
 * to the unit, and anything beyond the claim is owed back.
 */
final readonly class RecoverySplit
{
    private function __construct(
        public Money $net,
        public Money $tax,
        public Money $excess,
    ) {}

    public static function of(DocumentRef $document, int $recoveredBefore, int $recoveredTaxBefore, Money $arrived): self
    {
        $currency = $arrived->currency;
        $standing = $document->outstanding()->amountMinor;
        $standingTax = $document->outstandingTax()->amountMinor;

        $room = max(0, $standing - $recoveredBefore);
        $base = min($arrived->amountMinor, $room);
        $cumulative = $recoveredBefore + $base;

        $taxSoFar = $standing > 0
            ? Allocator::largestRemainder($cumulative, [$standing - $standingTax, $standingTax])[1]
            : 0;
        $tax = max(0, $taxSoFar - $recoveredTaxBefore);

        return new self(
            net: Money::of($base - $tax, $currency),
            tax: Money::of($tax, $currency),
            excess: Money::of($arrived->amountMinor - $base, $currency),
        );
    }
}
