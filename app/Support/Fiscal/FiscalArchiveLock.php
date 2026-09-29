<?php

declare(strict_types=1);

namespace App\Support\Fiscal;

use Illuminate\Database\ConnectionInterface;
use RuntimeException;

/**
 * The one lock `ventpay:prune-fiscal` and `ventpay:archive-pending-to-vault`
 * both take before touching a tenant's fiscal PDF references.
 *
 * Session-scoped (`pg_try_advisory_lock`/`pg_advisory_unlock`), not
 * transaction-scoped: neither command's per-tenant PDF work is one
 * transaction — the transfer command reads a file, calls an external-shaped
 * store(), and only then writes; the prune command discards a file and
 * updates a row as two separate steps. A `pg_advisory_xact_lock` held across
 * all of that would mean holding it across an external call, which is not
 * what a database transaction is for.
 *
 * Postgres advisory locks are visible to every session on the same server
 * regardless of which connection or role holds them, so this serialises the
 * two commands even though one runs on the application connection and the
 * other on the owner's — without them, `ventpay:prune-fiscal` marking a row
 * `[retention]` and discarding its file while `ventpay:archive-pending-to-
 * vault` is mid-move for the SAME row is exactly the interleaving that would
 * orphan a local, unencrypted copy or double-discard one.
 *
 * BOUNDED WAIT: `acquire()` polls `pg_try_advisory_lock` rather than blocking
 * on `pg_advisory_lock` — a command stuck holding this lock (a killed worker
 * mid-transfer, say) must not wedge every OTHER tenant's run behind it
 * forever. A timeout is a per-tenant failure a caller can log and move past,
 * exactly like a discard() or a store() failing.
 *
 * REQUIRES A DIRECT (or session/statement-pooled) CONNECTION, NOT
 * TRANSACTION-POOLED PGBOUNCER. A session-scoped advisory lock's "session" is
 * the underlying physical backend connection; under PgBouncer's transaction
 * pooling mode that connection can be handed to a DIFFERENT client between
 * two statements of what looks like one PHP request, which would silently
 * both drop the lock early and make `pg_advisory_unlock` release a lock this
 * process never actually held. Neither command's `--connection` may point at
 * a transaction-pooled route.
 *
 * (`DatabaseReconciliation::PERIOD_LOCK_NAMESPACE` is the same underlying
 * mechanism for the ledger's period lock, transaction-scoped there because
 * that lock's whole job fits inside one transaction.)
 */
final class FiscalArchiveLock
{
    public const NAMESPACE = 'ventpay:fiscal_archive';

    public const DEFAULT_MAX_WAIT_SECONDS = 30.0;

    private const POLL_INTERVAL_MICROSECONDS = 100_000;

    /**
     * @throws RuntimeException if the lock is still held by someone else after $maxWaitSeconds
     */
    public static function acquire(ConnectionInterface $connection, string $tenantId, float $maxWaitSeconds = self::DEFAULT_MAX_WAIT_SECONDS): void
    {
        $deadline = microtime(true) + $maxWaitSeconds;

        while (true) {
            $attempt = $connection->selectOne(
                'select pg_try_advisory_lock(hashtext(?), hashtext(?)) as taken',
                [self::NAMESPACE, $tenantId],
            );

            if ((bool) $attempt->taken) {
                return;
            }

            if (microtime(true) >= $deadline) {
                throw new RuntimeException(
                    "Could not acquire the fiscal archive lock for tenant '{$tenantId}' within {$maxWaitSeconds}s — another run is holding it."
                );
            }

            usleep(self::POLL_INTERVAL_MICROSECONDS);
        }
    }

    public static function release(ConnectionInterface $connection, string $tenantId): void
    {
        $connection->statement('select pg_advisory_unlock(hashtext(?), hashtext(?))', [self::NAMESPACE, $tenantId]);
    }
}
