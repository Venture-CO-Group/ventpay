<?php

declare(strict_types=1);

namespace App\Modules\Reporting\Domain;

use RuntimeException;

/**
 * The statement was asked for, but the queue refused it (M7.11): the row is
 * marked failed, so it holds no key, and the caller may simply ask again.
 */
final class StatementCouldNotBeQueued extends RuntimeException
{
    public static function because(\Throwable $cause): self
    {
        return new self('The statement could not be queued.', 0, $cause);
    }
}
