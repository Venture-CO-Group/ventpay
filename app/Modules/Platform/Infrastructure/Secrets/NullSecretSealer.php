<?php

declare(strict_types=1);

namespace App\Modules\Platform\Infrastructure\Secrets;

use App\Modules\Platform\Domain\Contracts\SecretSealer;
use App\Modules\Platform\Domain\Secrets\SealRefused;
use App\Modules\Platform\Domain\Secrets\Secret;
use App\Modules\Platform\Domain\Secrets\SecretBinding;

/**
 * Bound while the native library or the key ring is missing (ADR 0014): the
 * whole system builds and the whole suite runs with no credential and no
 * library, and anything that would need the real sealer finds out through
 * available() — with a reason — instead of failing half way. It seals and
 * opens nothing, ever.
 */
final class NullSecretSealer implements SecretSealer
{
    /** @param self::UNAVAILABLE_* $reason */
    public function __construct(private readonly string $reason) {}

    public function available(): bool
    {
        return false;
    }

    public function unavailableReason(): string
    {
        return $this->reason;
    }

    public function seal(Secret $secret, SecretBinding $binding): string
    {
        throw new SealRefused;
    }

    public function open(string $sealed, SecretBinding $binding): Secret
    {
        throw new SealRefused;
    }

    public function needsRewrap(string $sealed): bool
    {
        return false;
    }

    public function rewrap(string $sealed, SecretBinding $binding): string
    {
        throw new SealRefused;
    }

    public function keyIdOf(string $sealed): ?string
    {
        return null;
    }

    public function activeKeyId(): ?string
    {
        return null;
    }

    public function keyIds(): array
    {
        return [];
    }
}
