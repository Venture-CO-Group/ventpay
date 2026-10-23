<?php

declare(strict_types=1);

namespace App\Modules\Customers\Domain;

use App\Modules\Platform\Domain\Problem\Unprocessable;
use RuntimeException;

/**
 * A service client tried to create a customer under another app's
 * `customer_ref` prefix (ADR 0003 "Előtag-védelem").
 *
 * Without this guard one family app could create a customer in another's
 * name — nothing stopped `ventcookie`'s token from writing
 * `ventsign:tenant_1`, and the two apps would then disagree about who that
 * reference belongs to.
 *
 * The message never carries the `external_ref` the caller sent: like
 * `ExternalRef::assertValid()`'s own refusal, it travels to the log, to
 * `failed_jobs` and to error reports, and the value itself may be a mistyped
 * secret rather than an honest reference.
 */
final class ExternalRefPrefixMismatch extends RuntimeException implements Unprocessable
{
    public static function forClient(string $clientId): self
    {
        return new self("Service client '{$clientId}' may not create a customer under another app's customer_ref prefix.");
    }

    /**
     * A person naming a prefix no live service client of this tenant holds
     * (Vemoa M3.4, 2026-10-23).
     */
    public static function forMember(): self
    {
        return new self('A customer_ref may only be written under the prefix of a live service client of this tenant.');
    }

    public function problemType(): string
    {
        return 'external-ref-prefix-mismatch';
    }

    /**
     * Empty, deliberately: even the client id is not echoed back — the
     * caller already knows which client it authenticated as, and nothing
     * here needs to confirm a prefix exists for a client it does not hold.
     *
     * @return array<string, scalar|null>
     */
    public function problemParameters(): array
    {
        return [];
    }
}
