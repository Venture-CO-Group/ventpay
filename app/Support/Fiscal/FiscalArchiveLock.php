<?php

declare(strict_types=1);

namespace App\Support\Fiscal;

use Illuminate\Database\ConnectionInterface;

/**
 * The one lock `ventpay:prune-fiscal` and `ventpay:archive-pending-to-vault`
 * both take before touching a tenant's fiscal PDF references.
 *
 * Session-scoped (`pg_advisory_lock`/`pg_advisory_unlock`), not transaction-
 * scoped: neither command's per-tenant PDF work is one transaction — the
 * transfer command reads a file, calls an external-shaped store(), and only
 * then writes; the prune command discards a file and updates a row as two
 * separate steps. A `pg_advisory_xact_lock` held across all of that would
 * mean holding it across an external call, which is not what a database
 * transaction is for.
 *
 * Postgres advisory locks are visible to every session on the same server
 * regardless of which connection or role holds them, so this serialises the
 * two commands even though one runs on the application connection and the
 * other on the owner's — without them, `ventpay:prune-fiscal` marking a row
 * `[retention]` and discarding its file while `ventpay:archive-pending-to-
 * vault` is mid-move for the SAME row is exactly the interleaving that would
 * orphan a local, unencrypted copy or double-discard one.
 *
 * (`DatabaseReconciliation::PERIOD_LOCK_NAMESPACE` is the same underlying
 * mechanism for the ledger's period lock, transaction-scoped there because
 * that lock's whole job fits inside one transaction.)
 */
final class FiscalArchiveLock
{
    public const NAMESPACE = 'ventpay:fiscal_archive';

    public static function acquire(ConnectionInterface $connection, string $tenantId): void
    {
        $connection->statement('select pg_advisory_lock(hashtext(?), hashtext(?))', [self::NAMESPACE, $tenantId]);
    }

    public static function release(ConnectionInterface $connection, string $tenantId): void
    {
        $connection->statement('select pg_advisory_unlock(hashtext(?), hashtext(?))', [self::NAMESPACE, $tenantId]);
    }
}
