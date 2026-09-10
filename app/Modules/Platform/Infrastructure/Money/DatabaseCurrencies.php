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
    /**
     * Codes and exponents, not Currency objects: a single malformed row used to
     * throw while constructing the whole map, so one bad seed value stopped
     * every currency — the forint included. Now a bad row breaks only itself.
     *
     * @var array<string, int>|null
     */
    private ?array $exponents = null;

    /** @var array<string, Currency> */
    private array $resolved = [];

    public function __construct(private readonly DatabaseManager $database) {}

    public function get(string $code): Currency
    {
        $code = strtoupper($code);

        if (isset($this->resolved[$code])) {
            return $this->resolved[$code];
        }

        $exponent = $this->load()[$code] ?? throw UnknownCurrency::code($code);

        return $this->resolved[$code] = new Currency($code, $exponent);
    }

    /**
     * @return list<Currency>
     */
    public function all(): array
    {
        return array_map(
            fn (string $code): Currency => $this->get($code),
            array_keys($this->load())
        );
    }

    /**
     * @return array<string, int>
     */
    private function load(): array
    {
        if ($this->exponents !== null) {
            return $this->exponents;
        }

        $rows = $this->database->connection()->table('currencies')->get(['code', 'exponent']);

        $exponents = [];

        foreach ($rows as $row) {
            $exponents[strtoupper((string) $row->code)] = (int) $row->exponent;
        }

        return $this->exponents = $exponents;
    }
}
