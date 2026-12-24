<?php

declare(strict_types=1);

namespace App\Modules\Platform\Domain\Contracts;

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
     * Whether the bound tenant has left (M6.6c, `ventpay:offboard-tenant`).
     * Its records stay; nobody new may be let in.
     */
    public function isOffboarded(): bool;

    /**
     * The bound tenant's display name — what a customer-facing page names the
     * service by (the cancellation page, ADR 0009).
     */
    public function name(): string;
}
