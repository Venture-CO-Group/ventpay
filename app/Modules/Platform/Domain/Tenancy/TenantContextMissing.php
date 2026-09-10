<?php

declare(strict_types=1);

namespace App\Modules\Platform\Domain\Tenancy;

use RuntimeException;

/**
 * A tenant-scoped query ran with no tenant bound.
 *
 * This is an error, never an empty result: a silent empty set reads as "no
 * data" and hides the missing scope until it hides a payment.
 */
final class TenantContextMissing extends RuntimeException
{
    public static function forQuery(string $model): self
    {
        return new self(
            "No tenant is bound, so {$model} cannot be queried. Bind one through TenantContext "
            .'(the tenant.scope middleware does it for requests).'
        );
    }

    public static function forWrite(string $model): self
    {
        return new self("No tenant is bound, so {$model} cannot be written.");
    }
}
