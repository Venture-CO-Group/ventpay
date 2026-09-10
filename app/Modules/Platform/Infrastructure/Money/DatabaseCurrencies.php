<?php

declare(strict_types=1);

namespace App\Modules\Platform\Infrastructure\Money;

use App\Modules\Platform\Domain\Contracts\Currencies;
use App\Modules\Platform\Domain\Money\Currency;
use App\Modules\Platform\Domain\Money\UnknownCurrency;
use Illuminate\Database\DatabaseManager;

/**
 * Reads the exponent table once per request.
 *
 * An exponent does not change while a request runs, and every money operation
 * needs one, so re-reading it per amount would put the table in the hot path
 * of the ledger.
 */
final class DatabaseCurrencies implements Currencies
{
    /** @var array<string, Currency>|null */
    private ?array $currencies = null;

    public function __construct(private readonly DatabaseManager $database) {}

    public function get(string $code): Currency
    {
        $code = strtoupper($code);

        return $this->load()[$code] ?? throw UnknownCurrency::code($code);
    }

    /**
     * @return list<Currency>
     */
    public function all(): array
    {
        return array_values($this->load());
    }

    /**
     * @return array<string, Currency>
     */
    private function load(): array
    {
        if ($this->currencies !== null) {
            return $this->currencies;
        }

        $rows = $this->database->connection()->table('currencies')->get(['code', 'exponent']);

        $currencies = [];

        foreach ($rows as $row) {
            $code = strtoupper((string) $row->code);
            $currencies[$code] = new Currency($code, (int) $row->exponent);
        }

        return $this->currencies = $currencies;
    }
}
