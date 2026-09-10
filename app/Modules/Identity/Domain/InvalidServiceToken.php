<?php

declare(strict_types=1);

namespace App\Modules\Identity\Domain;

use RuntimeException;

/**
 * A service token was rejected. The message never carries the token.
 */
final class InvalidServiceToken extends RuntimeException
{
    public static function because(string $reason): self
    {
        return new self("Service token rejected: {$reason}.");
    }
}
