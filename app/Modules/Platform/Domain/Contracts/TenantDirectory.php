<?php

declare(strict_types=1);

namespace App\Modules\Platform\Domain\Contracts;

use App\Modules\Platform\Domain\Tenancy\TenantSummary;

/**
 * Every tenant, for the scheduled work that has to visit all of them.
 *
 * Separate from `Tenants`, and that separation is the point. `Tenants` is
 * injected all over the request path — subscriptions, the billing run, the
 * proration planner — and adding an enumeration to it would hand every one of
 * them the ability to list every tenant's id, slug and timezone regardless of
 * which one is bound. The `tenants` table has no row level security to stop
 * that (a policy on it would have nothing to compare against before a tenant
 * is bound), so the contract is the boundary.
 *
 * A scheduled run has no tenant of its own and cannot get one from a request.
 * It binds each in turn, and this is where the list comes from; every table it
 * then touches is still behind its own policy.
 *
 * tests/Contract/TenantDirectoryTest.php holds the callers to console code.
 */
interface TenantDirectory
{
    /**
     * @return list<TenantSummary>
     */
    public function all(): array;
}
