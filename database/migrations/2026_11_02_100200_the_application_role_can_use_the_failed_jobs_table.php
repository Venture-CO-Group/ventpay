<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\DB;

/**
 * HUMAN-QUEUE #81 (a), PR #91 review (S4): `failed_jobs` had no grant at
 * all for the application role.
 *
 * `ventpay:provision-db` revokes every default privilege on purpose (a
 * table with no policy must stay invisible, not become world-readable by
 * accident) — which means the STOCK `0001_01_01_000002_create_jobs_table.php`
 * migration, unlike every other table in this codebase, never granted the
 * application role anything on the table it created. Measured: the
 * application role could not even INSERT a failure
 * (`permission denied for table failed_jobs`), which means
 * `SafeFailedJobProvider` — the decorator that keeps a QueryException's
 * bound values out of the `exception` column — had nothing to decorate in
 * any real environment; the write it wraps was already failing.
 *
 * SELECT and INSERT only. No UPDATE — nothing in this codebase's path ever
 * updates a failed job row. No DELETE — `ventpay:prune-failed-jobs` runs on
 * the owner connection instead, the same reason `ventpay:prune-kernel` and
 * `ventpay:prune-gateway-events` do: a table the request path (here, a
 * queue worker recording an ordinary failure) can empty is not a retention
 * record, it is a variable.
 *
 * Not `TenantPolicy::apply()`: `failed_jobs` carries no `tenant_id` and is
 * not row-level-security scoped — it is Laravel's own stock table, global
 * across every tenant on this installation, same as `jobs`/`job_batches`.
 */
return new class extends Migration
{
    public function up(): void
    {
        $this->refuseApplicationRole();

        $role = (string) Config::get('ventpay.tenancy.app_role');

        if (preg_match('/^[a-z_][a-z0-9_]*$/', $role) !== 1) {
            throw new RuntimeException("Refusing to use '{$role}' as a SQL identifier.");
        }

        DB::statement("grant select, insert on failed_jobs to {$role}");

        // `id` is a bigserial (Laravel's own `$table->id()`): an INSERT that
        // leaves it to its default needs USAGE on the sequence behind it,
        // the same way every other identity column's owner already grants.
        DB::statement("grant usage on sequence failed_jobs_id_seq to {$role}");
    }

    public function down(): void
    {
        $role = (string) Config::get('ventpay.tenancy.app_role');

        if (preg_match('/^[a-z_][a-z0-9_]*$/', $role) === 1) {
            DB::statement("revoke usage on sequence failed_jobs_id_seq from {$role}");
            DB::statement("revoke select, insert on failed_jobs from {$role}");
        }
    }

    private function refuseApplicationRole(): void
    {
        /** @var object{me: string} $role */
        $role = DB::selectOne('select current_user as me');

        if ($role->me === (string) Config::get('ventpay.tenancy.app_role')) {
            throw new RuntimeException(
                'Refusing to migrate as the application role: this migration grants a privilege to '
                .'it. Use --database=pgsql_owner.'
            );
        }
    }
};
