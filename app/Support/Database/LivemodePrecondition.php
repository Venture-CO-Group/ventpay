<?php

declare(strict_types=1);

namespace App\Support\Database;

use Closure;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Database\QueryException;
use RuntimeException;

/**
 * Before `livemode` is added with a constant `false` (ADR 0004): that default
 * is a true statement about every existing row only if this deployment never
 * moved real money. Checked, not assumed — a migration that labelled live
 * payments as test would hide them from every report that defaults to live.
 *
 * READ WHERE ROW LEVEL SECURITY CANNOT HIDE IT (U2a review, BLOCKING). The
 * tables are under FORCE ROW LEVEL SECURITY, which binds the owner too, and a
 * migration binds no tenant: a plain SELECT sees zero rows on any deployment
 * whose owner is not a superuser — a check that passes because it looked at
 * nothing. Dev and CI never show it (their owner bypasses RLS), which is how
 * the same mistake shipped before (PR #101, round 2). FORCE is lifted for the
 * length of the read and restored in `finally`, as `2026_11_08_100000` does.
 */
final class LivemodePrecondition
{
    public static function assert(ConnectionInterface $owner, bool $paymentsLive): void
    {
        if ($paymentsLive) {
            throw new RuntimeException('livemode migration: PAYMENTS_LIVE is on — existing rows may be live; label them before migrating.');
        }

        foreach (['gateway_accounts', 'gateway_customers', 'platform_accounts'] as $table) {
            if (self::unforced($owner, $table, fn (): bool => $owner->table($table)->where('livemode', true)->exists())) {
                throw new RuntimeException("livemode migration: {$table} has a live row — existing rows may be live; label them before migrating.");
            }
        }
    }

    /**
     * Whether any of these tables holds a row with `livemode` true (or, for a
     * nullable column, any non-false value) — read past row level security.
     *
     * @param  list<string>  $tables
     */
    public static function anyLive(ConnectionInterface $owner, array $tables): ?string
    {
        foreach ($tables as $table) {
            if (self::unforced($owner, $table, fn (): bool => $owner->table($table)->where('livemode', true)->exists())) {
                return $table;
            }
        }

        return null;
    }

    /**
     * Runs the read with FORCE ROW LEVEL SECURITY lifted from one table, and
     * puts it back whatever happens. Loud when the role cannot lift it: a
     * role that is not the table's owner would read through the policy and
     * see nothing.
     *
     * @template T
     *
     * @param  Closure(): T  $read
     * @return T
     */
    private static function unforced(ConnectionInterface $owner, string $table, Closure $read): mixed
    {
        $forced = (bool) ($owner->selectOne('select relforcerowsecurity as f from pg_class where relname = ?', [$table])->f ?? false);

        if (! $forced) {
            return $read();
        }

        try {
            $owner->statement("alter table {$table} no force row level security");
        } catch (QueryException $exception) {
            throw new RuntimeException(
                "livemode migration: row level security hides part of {$table} from this role, so the check would see "
                .'nothing. Run this migration as the table owner. ('.$exception->getMessage().')'
            );
        }

        try {
            return $read();
        } finally {
            $owner->statement("alter table {$table} force row level security");
        }
    }
}
