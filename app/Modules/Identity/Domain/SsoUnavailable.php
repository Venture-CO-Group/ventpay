<?php

declare(strict_types=1);

namespace App\Modules\Identity\Domain;

use RuntimeException;

/**
 * ventSSO is not configured, cannot be reached, or refused the exchange.
 * The message never carries a code, a token or a secret.
 */
final class SsoUnavailable extends RuntimeException
{
    public static function because(string $reason): self
    {
        return new self("ventSSO sign-in unavailable: {$reason}.");
    }
}
