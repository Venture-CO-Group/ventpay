<?php

declare(strict_types=1);

namespace App\Modules\Platform\Domain\Contracts;

use App\Modules\Platform\Domain\Money\Currency;
use App\Modules\Platform\Domain\Money\UnknownCurrency;

/**
 * Resolves a currency code to its minor-unit exponent.
 *
 * The Domain asks; Infrastructure reads the table. Nothing guesses.
 */
interface Currencies
{
    /**
     * @throws UnknownCurrency when the code has no registered exponent
     */
    public function get(string $code): Currency;

    /**
     * @return list<Currency>
     */
    public function all(): array;
}
