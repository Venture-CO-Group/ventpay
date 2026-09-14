<?php

declare(strict_types=1);

namespace App\Modules\Platform\Domain\Contracts;

use App\Modules\Platform\Domain\Tenancy\TenantSummary;

/**
 * What the rest of the system needs to know about the current tenant.
 *
 * The timezone is here because billing boundaries are computed in it, and
 * because the alternative — every module querying the tenants table — is the
 * module boundary crossing that keeps reappearing in reviews.
 */
interface Tenants
{
    /**
     * The bound tenant's timezone. Never a silent UTC: a tenant with no
     * timezone would have every boundary quietly shifted.
     */
    public function timezone(): string;

    /**
     * Every tenant, for the jobs that have to visit all of them.
     *
     * A scheduled run — reconciliation, retention, a nightly report — has no
     * tenant of its own and cannot get one from a request. It binds each in
     * turn, and this is where the list comes from. The `tenants` table is
     * deliberately not scoped (a policy on it would have nothing to compare
     * against before a tenant is bound), so this is a read the application
     * role may make; every table it then touches is still behind its own
     * policy.
     *
     * @return list<TenantSummary>
     */
    public function all(): array;
}
