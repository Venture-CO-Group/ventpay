<?php

declare(strict_types=1);

namespace App\Modules\Identity\Domain;

/**
 * How a service client holds its `customer_ref_prefix` (2026-12-26).
 *
 * - `Owner` — the one client of a tenant that OWNS the prefix: it may write
 *   (create, "pin" a customer under it) and read. Still one per prefix per
 *   tenant: `service_clients_tenant_customer_ref_prefix_unique` counts only
 *   owners.
 * - `Reader` — a strictly read-only companion of an owner (ventSSO reading
 *   the licences of ventHub's `venthub:` customers): it sees exactly what the
 *   owner sees on read endpoints, and can never write. Three independent
 *   guards hold that, any one of them enough on its own: the registration
 *   refuses a non-read scope, a CHECK constraint refuses one at the row, and
 *   `ServiceClientLookup` narrows the granted set through `ceiling()` on every
 *   request. On top, the prefix guards (`Customers`, `Merchants`) refuse a
 *   reader as a writer whatever its scopes.
 *
 * A reader is never promoted: revoking the owner leaves the reader a reader,
 * and the prefix free for a NEW owner, registered on purpose.
 */
enum PrefixRole: string
{
    case Owner = 'owner';
    case Reader = 'reader';

    /**
     * The most this role may be granted, out of `$scopes`: an owner keeps
     * everything, a reader only `ServiceScope::readOnly()`. Order kept.
     *
     * @param  list<string>  $scopes
     * @return list<string>
     */
    public function ceiling(array $scopes): array
    {
        if ($this === self::Owner) {
            return $scopes;
        }

        return array_values(array_intersect($scopes, ServiceScope::readOnly()));
    }
}
