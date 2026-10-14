<?php

declare(strict_types=1);

namespace App\Support\Database;

use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\DB;
use RuntimeException;

/**
 * The test/live boundary on a mode-scoped table (ADR 0004, U2b), beside
 * `TenantPolicy`.
 *
 * Two statements, both reading the session variable `PostgresTenantContext`
 * sets with the tenant:
 *  - the column default, so a row written in a world carries that world
 *    without the application remembering the column — and a row written with
 *    no world bound fails NOT NULL instead of quietly landing in test;
 *  - a RESTRICTIVE policy for the application role. Restrictive policies AND
 *    with the permissive `tenant_isolation`; a permissive one would OR with it
 *    and open the table instead of narrowing it.
 *
 * The owner is outside the policy on purpose (ADR 0002: the boundary is the
 * application role). Owner commands choose their world explicitly.
 */
final class ModePolicy
{
    public static function apply(string $table): void
    {
        $table = self::identifier($table);
        $mode = self::mode();
        $role = self::identifier((string) Config::get('ventpay.tenancy.app_role'));

        DB::statement("alter table {$table} alter column livemode set default {$mode}");
        DB::statement("drop policy if exists mode_isolation on {$table}");
        DB::statement(
            "create policy mode_isolation on {$table} as restrictive to {$role}
             using (livemode = {$mode})
             with check (livemode = {$mode})"
        );
    }

    /**
     * Back to release A: the constant `false` default, no policy. Only sound
     * while no row is live — the caller checks.
     */
    public static function remove(string $table): void
    {
        $table = self::identifier($table);

        DB::statement("drop policy if exists mode_isolation on {$table}");
        DB::statement($table === 'gateway_customers'
            ? "alter table {$table} alter column livemode drop default"
            : "alter table {$table} alter column livemode set default false");
    }

    /** The mode the session is bound to; NULL when none is. */
    public static function mode(): string
    {
        $variable = self::identifier((string) Config::get('ventpay.tenancy.mode_variable'), '.');

        return "nullif(current_setting('{$variable}', true), '')::boolean";
    }

    private static function identifier(string $value, string $extra = ''): string
    {
        $pattern = '/^[a-z_][a-z0-9_'.preg_quote($extra, '/').']*$/';

        if (preg_match($pattern, $value) !== 1) {
            throw new RuntimeException("Refusing to use '{$value}' as a SQL identifier.");
        }

        return $value;
    }
}
