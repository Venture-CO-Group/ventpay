<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\DB;

/**
 * Row level security is the tenancy boundary.
 *
 * An application-level `where tenant_id = ?` is left out once, eventually. The
 * policy below reads the tenant from the database session, so raw SQL is bound
 * by the same rule as Eloquent.
 *
 * FORCE matters as much as ENABLE: without it the table's owner — and
 * migrations run as the owner — is exempt from its own policy, and the
 * isolation test would pass while proving nothing.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (DB::getDriverName() !== 'pgsql') {
            throw new RuntimeException('ventPay requires PostgreSQL: row level security is the tenancy boundary.');
        }

        $this->requireApplicationRole();

        foreach ($this->scopedTables() as $name) {
            $table = $this->identifier($name);
            $variable = $this->sessionVariable();

            DB::statement("alter table {$table} enable row level security");
            DB::statement("alter table {$table} force row level security");

            // nullif('') keeps an unset session variable as NULL, which makes
            // the comparison NULL and the row invisible — closed by default.
            DB::statement(
                "create policy tenant_isolation on {$table}
                 using (tenant_id = nullif(current_setting('{$variable}', true), '')::uuid)
                 with check (tenant_id = nullif(current_setting('{$variable}', true), '')::uuid)"
            );

            DB::statement("grant select, insert, update, delete on {$table} to {$this->role()}");
        }

        // No update, no delete. PostgreSQL runs referential integrity checks
        // bypassing row security, so a role that can delete a tenant cascades
        // into workspace_members and service_clients rows it cannot even read,
        // and update would let it rewrite another tenant's name or currency.
        // Insert stays, because onboarding creates tenants.
        DB::statement("grant select, insert on tenants to {$this->role()}");
    }

    public function down(): void
    {
        if (DB::getDriverName() !== 'pgsql') {
            return;
        }

        $roleExists = DB::selectOne('select 1 as ok from pg_roles where rolname = ?', [$this->role()]) !== null;

        foreach ($this->scopedTables() as $name) {
            $table = $this->identifier($name);
            DB::statement("drop policy if exists tenant_isolation on {$table}");
            DB::statement("alter table {$table} no force row level security");
            DB::statement("alter table {$table} disable row level security");

            if ($roleExists) {
                DB::statement("revoke all on {$table} from {$this->role()}");
            }
        }

        if ($roleExists) {
            DB::statement("revoke all on tenants from {$this->role()}");
        }
    }

    /**
     * The role is provisioning, not schema: `ventpay:provision-db` creates it.
     * A migration cannot, because the connection it runs on already exists.
     */
    private function requireApplicationRole(): void
    {
        $role = $this->role();

        $exists = DB::selectOne('select 1 as ok from pg_roles where rolname = ?', [$role]);

        if ($exists === null) {
            throw new RuntimeException(
                "The database role {$role} does not exist. Run `php artisan ventpay:provision-db` "
                .'before migrating (make init does).'
            );
        }
    }

    /**
     * Frozen on purpose: the tables that existed when this migration was
     * written. A later scoped table gets its policy in its own migration —
     * reading the live config here would make this migration fail the moment
     * M1 adds one, because it runs before that table exists.
     * tests/Contract/RowLevelSecurityTest.php is the net that catches a table
     * whose migration forgot the policy.
     *
     * @return list<string>
     */
    private function scopedTables(): array
    {
        return ['workspace_members', 'service_clients'];
    }

    private function role(): string
    {
        return $this->identifier((string) Config::get('ventpay.tenancy.app_role'));
    }

    private function sessionVariable(): string
    {
        return $this->identifier((string) Config::get('ventpay.tenancy.session_variable'), '.');
    }

    /**
     * These values reach SQL as identifiers, which cannot be bound as
     * parameters, so nothing but the expected shape is allowed through.
     */
    private function identifier(string $value, string $extra = ''): string
    {
        $pattern = '/^[a-z_][a-z0-9_'.preg_quote($extra, '/').']*$/';

        if (preg_match($pattern, $value) !== 1) {
            throw new RuntimeException("Refusing to use '{$value}' as a SQL identifier.");
        }

        return $value;
    }
};
