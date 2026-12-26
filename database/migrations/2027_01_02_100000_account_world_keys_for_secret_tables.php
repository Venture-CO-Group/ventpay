<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\DB;

/**
 * M7.8b (ADR 0014): the parent key the stored-secret tables point at, so a secret row cannot name an account of
 * another world. Expand only: a unique index built CONCURRENTLY and attached with USING INDEX, as U2b did.
 */
return new class extends Migration
{
    public $withinTransaction = false;

    private const TABLES = ['gateway_accounts', 'invoicer_accounts'];

    public function up(): void
    {
        if ((string) DB::selectOne('select current_user as me')->me === (string) Config::get('ventpay.tenancy.app_role')) {
            throw new RuntimeException('Refusing to migrate as the application role. Use --database=pgsql_owner.');
        }

        foreach (self::TABLES as $table) {
            $name = "{$table}_tenant_livemode_id_unique";
            DB::statement("create unique index concurrently if not exists {$name} on {$table} (tenant_id, livemode, id)");

            if (DB::selectOne('select 1 as x from pg_constraint where conrelid = ?::regclass and conname = ?', [$table, $name]) === null) {
                $this->retry(fn () => DB::transaction(function () use ($table, $name): void {
                    DB::statement("set local lock_timeout = '2s'");
                    DB::statement("alter table {$table} add constraint {$name} unique using index {$name}");
                }));
            }
        }
    }

    public function down(): void
    {
        foreach (self::TABLES as $table) {
            DB::statement("alter table {$table} drop constraint if exists {$table}_tenant_livemode_id_unique");
        }
    }

    private function retry(\Closure $work): void
    {
        for ($attempt = 1; ; $attempt++) {
            try {
                $work();

                return;
            } catch (QueryException $e) {
                if (! in_array($e->getCode(), ['55P03', '40P01'], true) || $attempt >= 5) {
                    throw $e;
                }

                usleep($attempt * 500_000);
            }
        }
    }
};
