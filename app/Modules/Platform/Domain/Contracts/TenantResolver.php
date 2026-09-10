<?php

declare(strict_types=1);

namespace App\Modules\Platform\Domain\Contracts;

/**
 * Answers which tenant the current caller runs as, or null when there is none.
 *
 * Deliberately transport-free: the Domain layer does not know that a caller
 * arrives over HTTP. Identity implements it, and this interface is the only
 * thing that crosses between the two modules.
 */
interface TenantResolver
{
    public function resolve(): ?string;
}
