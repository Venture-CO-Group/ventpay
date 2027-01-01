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
 * - `Consumer` — a companion bound to ONE product (M6.15): ventStudio using up
 *   the AI credits of ventHub's customers. It takes tokens from that product's
 *   wallets, sees their balance, reads entitlements, and nothing else: it
 *   grants no tokens, places no order, writes no customer. The same guards as
 *   a reader's, and `BindTokenProduct` holds the product.
 *
 * A companion is never promoted: revoking the owner leaves it what it was,
 * and the prefix free for a NEW owner, registered on purpose.
 */
enum PrefixRole: string
{
    case Owner = 'owner';
    case Reader = 'reader';
    case Consumer = 'consumer';

    /** All a consumer may hold; the CHECK on `service_clients` says the same. */
    public const CONSUMER_SCOPES = ['tokens.consume', 'entitlements.read'];

    /**
     * The most this role may be granted, out of `$scopes`: an owner keeps
     * everything, a reader only `ServiceScope::readOnly()`, a consumer only
     * `CONSUMER_SCOPES`. Order kept.
     *
     * @param  list<string>  $scopes
     * @return list<string>
     */
    public function ceiling(array $scopes): array
    {
        return match ($this) {
            self::Owner => $scopes,
            self::Reader => array_values(array_intersect($scopes, ServiceScope::readOnly())),
            self::Consumer => array_values(array_intersect($scopes, self::CONSUMER_SCOPES)),
        };
    }
}
