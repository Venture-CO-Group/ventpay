<?php

declare(strict_types=1);

namespace App\Modules\Platform\Domain\Tenancy;

/**
 * The little a scheduled job needs to know about a tenant it is about to bind.
 *
 * Deliberately a short field list. A job enumerating tenants has no business
 * reading their settings, and a fuller object here would be the thing that
 * makes it easy to.
 *
 * `offboarded` is the one addition past the original three (HUMAN-QUEUE #80
 * a): the admin tenant SELECTOR is the one request-path consumer of this list
 * (`AdminScope::selectableTenants()`, the contract test's named exception),
 * and it has to say which tenant has left — not hide it, not block picking
 * it, just mark it. A scheduled job reads the same field and ignores it; it
 * decides nothing here, `Tenants::isOffboarded()` does that for the bound
 * tenant inside `RunBillingCycle` and `RunDunning`.
 */
final readonly class TenantSummary
{
    public function __construct(
        public string $id,
        public string $slug,
        public string $timezone,
        public bool $offboarded = false,
    ) {}
}
