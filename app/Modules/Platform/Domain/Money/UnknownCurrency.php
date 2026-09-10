<?php

declare(strict_types=1);

namespace App\Modules\Platform\Domain\Money;

use RuntimeException;

/**
 * A currency code with no row in the exponent table. Guessing an exponent is
 * how a hundredfold error enters a ledger.
 */
final class UnknownCurrency extends RuntimeException
{
    public static function code(string $code): self
    {
        return new self("No exponent is registered for the currency '{$code}'.");
    }
}
