<?php

declare(strict_types=1);

namespace App\Modules\Invoicing\Domain\Contracts;

use App\Modules\Invoicing\Domain\Issuing\Issuer;

/**
 * Which company issues a tenant's invoices. Multi-company: a tenant may have
 * its own issuer; everyone else gets the default.
 */
interface Issuers
{
    /** @throws \InvalidArgumentException when the configuration names an issuer that does not exist */
    public function forTenant(string $tenantId): Issuer;

    /** The issuer of the tenant bound to the current context. */
    public function current(): Issuer;
}
