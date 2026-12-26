<?php

declare(strict_types=1);

namespace App\Modules\Platform\Application\Secrets;

use RuntimeException;

/**
 * The sealed-column commands read every tenant, both worlds. On the application role the RESTRICTIVE
 * `mode_isolation` policy (ADR 0004) hides every row the walk does not bind a mode for, so a count there is an
 * empty table — and "0 rows on k0" reads as "k0 may be removed from the ring": a data-loss trap. They refuse instead.
 */
final class OwnerConnectionRequired extends RuntimeException
{
    public static function for(string $connection): self
    {
        return new self("'{$connection}' is the application role's connection: the mode policy hides rows from it, so a count or a rewrap there is wrong. Run this on the owner connection (--connection=pgsql_owner) from the ops container.");
    }
}
