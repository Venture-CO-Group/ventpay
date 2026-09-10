<?php

declare(strict_types=1);

namespace App\Modules\Platform\Domain\Money;

use RuntimeException;

/**
 * An amount left the 64-bit integer range.
 *
 * PHP would answer an overflow with a float, silently, and a float amount is
 * precisely what this kernel refuses to hold. Better a loud stop than a ledger
 * entry nobody can explain.
 */
final class AmountOutOfRange extends RuntimeException
{
    public function __construct(string $value)
    {
        parent::__construct("The amount {$value} does not fit in a 64-bit integer of minor units.");
    }
}
