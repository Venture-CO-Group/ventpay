<?php

declare(strict_types=1);

namespace App\Modules\Fx\Infrastructure;

use App\Modules\Fx\Domain\Contracts\FxProvider;
use App\Modules\Fx\Domain\FxQuote;
use App\Modules\Fx\Domain\UnknownFxCurrency;
use Illuminate\Support\Facades\Date;
use InvalidArgumentException;

/**
 * A fixed rate table, the same on every day.
 *
 * Round numbers on purpose: a test that expects 400 forint to the euro is
 * reading a fixture, not a market, and nobody will mistake these for real
 * quotations. The MNB adapter arrives in M3.
 */
final class NullFxProvider implements FxProvider
{
    /** @var array<string, string> */
    private const RATES = [
        'HUF' => '1.00',
        'EUR' => '400.00',
        'USD' => '370.00',
        'GBP' => '470.00',
        'CHF' => '420.00',
    ];

    public function quote(string $currency, string $quoteDate): FxQuote
    {
        if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $quoteDate) !== 1) {
            throw new InvalidArgumentException("'{$quoteDate}' is not a Y-m-d date.");
        }

        $currency = strtoupper($currency);

        if (! array_key_exists($currency, self::RATES)) {
            throw UnknownFxCurrency::of($currency);
        }

        return new FxQuote(
            currency: $currency,
            unit: 1,
            rate: self::RATES[$currency],
            // The requested day, every time: a fake that quietly moved the
            // date to "the last business day" would hide a caller asking for
            // the wrong moment.
            quoteDate: $quoteDate,
            source: 'null',
            observedAt: Date::now(),
        );
    }
}
