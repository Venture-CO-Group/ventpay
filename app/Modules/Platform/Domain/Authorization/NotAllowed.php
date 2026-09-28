<?php

declare(strict_types=1);

namespace App\Modules\Platform\Domain\Authorization;

use RuntimeException;

/**
 * The caller may not do this (HUMAN-QUEUE #58).
 *
 * Raised BEHIND the contract, not by a screen: the second caller of an
 * operation — a command, a job, a new screen — is exactly the one a check at
 * the door forgets.
 */
final class NotAllowed extends RuntimeException
{
    public static function operation(string $operation, string $role): self
    {
        return new self("'{$operation}' needs the '{$role}' role.");
    }
}
