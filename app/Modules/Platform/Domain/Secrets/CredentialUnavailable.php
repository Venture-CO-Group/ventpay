<?php

declare(strict_types=1);

namespace App\Modules\Platform\Domain\Secrets;

use RuntimeException;

/**
 * An account whose stored credential cannot be used: the sealed row will not
 * open, the ring is gone, or the key was removed. Fail-closed (ADR 0014 6.):
 * the call stops, and nothing falls back to the environment key — that one may
 * belong to another account. The message is a fixed code.
 */
final class CredentialUnavailable extends RuntimeException
{
    public const NOT_OPENABLE = 'credential_unavailable';

    public const REMOVED = 'credential_removed';

    private function __construct(public readonly string $reason)
    {
        parent::__construct($reason);
    }

    public static function notOpenable(): self
    {
        return new self(self::NOT_OPENABLE);
    }

    public static function removed(): self
    {
        return new self(self::REMOVED);
    }
}
