<?php

declare(strict_types=1);

namespace App\Support\Drivers;

use RuntimeException;

/**
 * A live adapter was asked for while its switch is off.
 *
 * The switch is a human gate (the fourteen prohibitions, #9): flipping it is a
 * deployment decision with an owner behind it, never something code arranges
 * for itself. Refusing here is what makes "default false" mean anything.
 */
final class LiveDriverDisabled extends RuntimeException
{
    public static function for(string $driver, string $switch): self
    {
        return new self(
            "The '{$driver}' driver needs {$switch}=true, which is a human decision (HUMAN-QUEUE)."
        );
    }
}
