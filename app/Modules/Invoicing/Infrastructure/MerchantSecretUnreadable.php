<?php

declare(strict_types=1);

namespace App\Modules\Invoicing\Infrastructure;

use RuntimeException;

/**
 * A stored merchant secret that cannot be opened: wrong key, tampered,
 * another row's, unknown format. The message is a fixed sentence and carries
 * no previous exception — nothing of the ciphertext or the secret reaches a
 * log through it.
 */
final class MerchantSecretUnreadable extends RuntimeException
{
    public static function make(): self
    {
        return new self('The stored merchant secret cannot be opened under this binding and these keys.');
    }
}
