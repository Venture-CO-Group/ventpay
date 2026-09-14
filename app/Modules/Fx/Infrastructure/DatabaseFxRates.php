<?php

declare(strict_types=1);

namespace App\Modules\Fx\Infrastructure;

use App\Modules\Fx\Domain\Contracts\FxProvider;
use App\Modules\Fx\Domain\Contracts\FxRates;
use App\Modules\Fx\Domain\StoredRate;
use App\Modules\Fx\Domain\UnknownFxCurrency;
use App\Modules\Platform\Domain\Contracts\Currencies;
use Illuminate\Database\DatabaseManager;
use Illuminate\Database\Query\Builder;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\Date;
use Illuminate\Support\Str;

/**
 * The stored quotations (specifikáció 7.3).
 *
 * Nothing here converts and nothing here estimates: it fetches, it writes once
 * per day and currency, and it answers which quotation applies. The separation
 * is deliberate — a converter that could fetch would fetch on the request path
 * the first time a rate was missing, and a customer would wait on a central
 * bank for a figure that should already be on disk.
 */
final readonly class DatabaseFxRates implements FxRates
{
    public function __construct(
        private DatabaseManager $database,
        private FxProviderFactory $providers,
        private Currencies $currencies,
    ) {}

    public function load(string $quoteDate): int
    {
        $provider = $this->provider();
        $source = (string) Config::get('ventpay.fx.provider');
        $stored = 0;

        foreach ($this->currencies->all() as $currency) {
            if ($currency->code === $this->ledgerCurrency()) {
                // The book currency does not need a quotation against itself,
                // and storing 1.0 would make "we have a rate" true for a
                // conversion that never consults one.
                continue;
            }

            try {
                $quote = $provider->quote($currency->code, $quoteDate);
            } catch (UnknownFxCurrency) {
                // The source does not publish this one. Not an error — the
                // registry holds what we can price in, the source holds what
                // it quotes, and the two are allowed to differ.
                continue;
            }

            try {
                // Through a transaction so the unique violation rolls back to
                // a savepoint rather than poisoning the caller's.
                $this->database->connection()->transaction(fn () => $this->table()->insert([
                    'id' => (string) Str::uuid(),
                    'currency' => $quote->currency,
                    'unit' => $quote->unit,
                    'rate' => $quote->rate,
                    'quote_date' => $quote->quoteDate,
                    'source' => $source,
                    'fetched_at' => Date::now(),
                    'created_at' => Date::now(),
                    'updated_at' => Date::now(),
                ]));

                $stored++;
            } catch (UniqueConstraintViolationException) {
                // Already loaded. The daily job run twice is the ordinary
                // case, not an error — and a quotation is a fact of a day, so
                // the second run has nothing to correct.
            }
        }

        return $stored;
    }

    public function applicableOn(string $currency, string $onDate): ?StoredRate
    {
        $row = $this->table()
            ->where('currency', strtoupper($currency))
            // Never a later one. A quotation published tomorrow is as invented
            // for today's performance as one we made up — interpolation in the
            // other direction.
            ->where('quote_date', '<=', $onDate)
            ->orderByDesc('quote_date')
            ->first();

        if ($row === null) {
            return null;
        }

        return new StoredRate(
            id: (string) $row->id,
            currency: (string) $row->currency,
            unit: (int) $row->unit,
            // As a string. Read as a float, a rate carries a binary rounding
            // error into an amount somebody pays.
            rate: (string) $row->rate,
            quoteDate: Str::before((string) $row->quote_date, ' '),
            source: (string) $row->source,
        );
    }

    private function provider(): FxProvider
    {
        return $this->providers->make();
    }

    private function ledgerCurrency(): string
    {
        return (string) Config::get('ventpay.money.ledger_currency');
    }

    private function table(): Builder
    {
        return $this->database->connection()->table('fx_rates');
    }
}
