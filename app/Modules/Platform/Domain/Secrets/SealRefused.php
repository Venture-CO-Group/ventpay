<?php

declare(strict_types=1);

namespace App\Modules\Platform\Domain\Secrets;

use RuntimeException;

/**
 * Anything wrong with sealing, opening or re-wrapping a secret: no library, no
 * key, a tampered or foreign envelope, another row's binding.
 *
 * One fixed message, no previous exception and nothing of the input: a caller
 * cannot tell the cases apart, and a log line cannot leak a key or a secret
 * (ADR 0014). The reason a sealer is unavailable is SecretSealer's
 * unavailableReason(), not this exception.
 */
final class SealRefused extends RuntimeException
{
    public function __construct()
    {
        parent::__construct('the secret could not be sealed or opened');
    }
}
