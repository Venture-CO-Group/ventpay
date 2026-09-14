<?php

declare(strict_types=1);

namespace App\Modules\Ledger\Domain\Reconciliation;

/**
 * What the run saw that is not this tenant's business.
 *
 * Kept off `ReconciliationResult` on purpose. One provider account serves every
 * tenant, so its ledger is the platform's — and a tenant's own result is the
 * one thing an admin screen is certain to render. Another tenant's references
 * arriving there would be the cross-tenant leak this packet's first review
 * found, returning through a different door.
 *
 * Operator data: the nightly command reads it, aggregates across tenants and
 * says something once.
 */
final readonly class ReconciliationDiagnostics
{
    /**
     * @param  list<string>  $unattributed  provider references no tenant claims
     */
    /**
     * @param  list<string>  $unattributed  provider references no tenant claims
     * @param  list<string>  $unreadable  provider movements the adapter could not read
     */
    public function __construct(
        public int $foreignCount = 0,
        public array $unattributed = [],
        public array $unreadable = [],
    ) {}
}
