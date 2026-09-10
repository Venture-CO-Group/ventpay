<?php

declare(strict_types=1);

namespace App\Modules\Identity\Domain;

use RuntimeException;

/**
 * An ID token was rejected. The message never carries the token.
 */
final class InvalidSsoToken extends RuntimeException
{
    public static function because(string $reason): self
    {
        return new self("ID token rejected: {$reason}.");
    }
}
