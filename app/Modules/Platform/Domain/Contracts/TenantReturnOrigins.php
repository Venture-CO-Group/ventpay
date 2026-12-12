<?php

declare(strict_types=1);

namespace App\Modules\Platform\Domain\Contracts;

use App\Modules\Platform\Domain\Tenancy\ReturnOrigin;

/**
 * The bound tenant's allowed return origins in the bound world
 * (`tenant_return_urls`, Connect V5a, ADR 0012 4. and 7.). Every method acts
 * on the BOUND tenant and world only — row level security keeps another's
 * list out of reach.
 *
 * An empty list allows nothing: there is no "any https" fallback.
 */
interface TenantReturnOrigins
{
    public const LIMIT = 20;

    /** @return list<ReturnOrigin> sorted by value */
    public function all(): array;

    /** Whether the browser may be sent back to this address. */
    public function allows(string $url): bool;

    /** @param  list<ReturnOrigin>  $origins */
    public function add(array $origins): void;

    /** @param  list<ReturnOrigin>  $origins */
    public function remove(array $origins): void;
}
