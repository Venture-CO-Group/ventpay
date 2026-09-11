<?php

declare(strict_types=1);

namespace App\Modules\Fx\Domain;

use RuntimeException;

/**
 * No quote for that currency.
 *
 * Specifikáció 7.3: the system does not invent a rate. A guessed rate turns
 * into a real invoice with a real tax figure on it.
 */
final class UnknownFxCurrency extends RuntimeException
{
    public static function of(string $currency): self
    {
        return new self("No exchange rate is available for '{$currency}'.");
    }
}
