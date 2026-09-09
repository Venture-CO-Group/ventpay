<?php

declare(strict_types=1);

namespace App\Modules\Identity\Infrastructure\Auth;

use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Contracts\Auth\Guard;
use LogicException;

/**
 * Every request is a guest until ventSSO answers.
 *
 * TODO ventSSO (M0.2): the OIDC guard replaces this. Its only job today is to
 * exist: a defined guard that can never produce a user, so anything resolving
 * the default guard gets "nobody" instead of a 500 — and so no local password
 * path can be reintroduced by accident.
 */
final class GuestGuard implements Guard
{
    public function check(): bool
    {
        return false;
    }

    public function guest(): bool
    {
        return true;
    }

    public function user(): ?Authenticatable
    {
        return null;
    }

    public function id(): null
    {
        return null;
    }

    /**
     * @param  array<string, mixed>  $credentials
     */
    public function validate(array $credentials = []): bool
    {
        return false;
    }

    public function hasUser(): bool
    {
        return false;
    }

    public function setUser(Authenticatable $user): static
    {
        throw new LogicException(
            'ventPay does not authenticate locally — identity belongs to ventSSO. TODO ventSSO (M0.2).'
        );
    }
}
