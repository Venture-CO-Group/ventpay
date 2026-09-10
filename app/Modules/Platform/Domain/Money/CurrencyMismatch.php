<?php

declare(strict_types=1);

namespace App\Modules\Platform\Domain\Money;

use RuntimeException;

/**
 * Two amounts in different currencies met. There is no implicit conversion —
 * converting is the Fx module's job, and it records the rate it used.
 */
final class CurrencyMismatch extends RuntimeException
{
    public static function between(Currency $left, Currency $right): self
    {
        return new self(
            "Cannot combine {$left->code} (exponent {$left->exponent}) with "
            ."{$right->code} (exponent {$right->exponent})."
        );
    }
}
