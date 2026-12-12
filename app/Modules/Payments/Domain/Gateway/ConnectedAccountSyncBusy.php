<?php

declare(strict_types=1);

namespace App\Modules\Payments\Domain\Gateway;

use RuntimeException;

/**
 * Another sync of the same connected account is running (Connect V3b). Thrown
 * rather than waited out: the caller is a queued job, and its retry reads the
 * account again AFTER the other one has written — so an older read can never
 * be the last one committed.
 */
final class ConnectedAccountSyncBusy extends RuntimeException
{
    public static function make(): self
    {
        return new self('Another sync of this connected account is running; retry.');
    }
}
