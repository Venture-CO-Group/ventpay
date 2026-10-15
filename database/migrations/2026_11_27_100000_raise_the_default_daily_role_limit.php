<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\DB;

/**
 * The owner's answer to HUMAN-QUEUE #128 (2026-10-16): the DAILY limit per
 * non-owner role is 500 000 HUF — five times the 100 000 HUF per-transaction
 * limit.
 *
 * Expand-only, and the shipped `create_role_limits` migration stays as it was:
 * it seeded existing tenants with a daily limit equal to the per-transaction
 * one, "the strictest sensible value until the owner decides". The owner has
 * decided, so the rows still sitting on that old default move to the new one.
 * A row whose daily figure is anything else was set by a person and is left
 * alone — this never overrides a choice, it only retires a placeholder.
 *
 * Row level security is FORCEd, so each tenant is bound for the length of its
 * own update (local to the transaction), as the table's own backfill does.
 */
return new class extends Migration
{
    private const OLD_DEFAULT_DAILY = 100000;

    private const NEW_DEFAULT_DAILY = 500000;

    public function up(): void
    {
        $this->move(self::OLD_DEFAULT_DAILY, self::NEW_DEFAULT_DAILY);
    }

    public function down(): void
    {
        // Only rows that still carry the new default AND a per-transaction
        // limit the old daily default can hold (the table's CHECK).
        $this->move(self::NEW_DEFAULT_DAILY, self::OLD_DEFAULT_DAILY, 'and per_transaction_limit_minor <= '.self::OLD_DEFAULT_DAILY);
    }

    private function move(int $from, int $to, string $and = ''): void
    {
        $variable = (string) Config::get('ventpay.tenancy.session_variable');

        if (preg_match('/^[a-z_][a-z0-9_.]*$/', $variable) !== 1) {
            throw new RuntimeException("Refusing to use '{$variable}' as a session variable.");
        }

        DB::unprepared(<<<SQL
            do \$\$
            declare t record;
            begin
                for t in select id from tenants loop
                    perform set_config('{$variable}', t.id::text, true);
                    update role_limits set daily_limit_minor = {$to}, updated_at = now()
                    where tenant_id = t.id and daily_limit_minor = {$from} {$and};
                end loop;
                perform set_config('{$variable}', '', true);
            end \$\$;
        SQL);
    }
};
