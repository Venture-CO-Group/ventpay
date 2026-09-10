<?php

declare(strict_types=1);

namespace App\Support\Database;

use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\DB;
use RuntimeException;

/**
 * Applies the tenant isolation policy to a table, from the migration that
 * creates it.
 *
 * Each scoped table gets its policy in its own migration rather than from a
 * central list: a migration is a frozen artefact, and one that reads the live
 * configuration breaks the moment a later migration adds a table it cannot see
 * yet. tests/Contract/RowLevelSecurityTest.php is the net that catches a table
 * whose migration forgot to call this.
 */
final class TenantPolicy
{
    /**
     * The only privileges a tenant-scoped table hands the application role.
     * Not an identifier check: 'all' and 'truncate' are valid identifiers, and
     * either would quietly undo an append-only table's guarantee.
     *
     * @var list<string>
     */
    private const ALLOWED_PRIVILEGES = ['select', 'insert', 'update', 'delete'];

    /**
     * @param  list<string>  $privileges  what the application role may do
     */
    public static function apply(string $table, array $privileges = ['select', 'insert', 'update', 'delete']): void
    {
        $table = self::identifier($table);
        $variable = self::identifier((string) Config::get('ventpay.tenancy.session_variable'), '.');
        $role = self::identifier((string) Config::get('ventpay.tenancy.app_role'));

        DB::statement("alter table {$table} enable row level security");
        // FORCE as well as ENABLE: without it the table's owner is exempt from
        // its own policy, and migrations run as the owner.
        DB::statement("alter table {$table} force row level security");

        DB::statement(
            "create policy tenant_isolation on {$table}
             using (tenant_id = nullif(current_setting('{$variable}', true), '')::uuid)
             with check (tenant_id = nullif(current_setting('{$variable}', true), '')::uuid)"
        );

        foreach ($privileges as $privilege) {
            if (! in_array($privilege, self::ALLOWED_PRIVILEGES, true)) {
                throw new RuntimeException("Refusing to grant '{$privilege}' on {$table}.");
            }
        }

        DB::statement('grant '.implode(', ', $privileges)." on {$table} to {$role}");
    }

    /**
     * Identifiers cannot be bound as parameters, so nothing but the expected
     * shape gets through.
     */
    private static function identifier(string $value, string $extra = ''): string
    {
        $pattern = '/^[a-z_][a-z0-9_'.preg_quote($extra, '/').']*$/';

        if (preg_match($pattern, $value) !== 1) {
            throw new RuntimeException("Refusing to use '{$value}' as a SQL identifier.");
        }

        return $value;
    }
}
