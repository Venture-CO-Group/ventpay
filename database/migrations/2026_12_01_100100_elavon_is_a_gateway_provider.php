<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * The provider list opens by one more name: Elavon (owner decision,
 * 2026-11-01). The same deliberate act as the second gateway's migration — a
 * provider nobody wrote down is a provider nobody reviewed — and the same two
 * closed lists: the gateway accounts, and the platform accounts that are
 * "matched to the closed provider list the gateway accounts already use".
 */
return new class extends Migration
{
    /** @var array<string, string> table => constraint */
    private const LISTS = [
        'gateway_accounts' => 'gateway_accounts_provider_known',
        'platform_accounts' => 'platform_accounts_provider_known',
    ];

    public function up(): void
    {
        foreach (self::LISTS as $table => $constraint) {
            DB::statement("alter table {$table} drop constraint {$constraint}");
            DB::statement("alter table {$table} add constraint {$constraint} check (provider in ('stripe', 'simplepay', 'elavon'))");
        }
    }

    public function down(): void
    {
        foreach (self::LISTS as $table => $constraint) {
            /** @var object{total: int}|null $rows */
            $rows = DB::selectOne("select count(*) as total from {$table} where provider = 'elavon'");

            if ($rows !== null && (int) $rows->total > 0) {
                throw new RuntimeException(
                    "{$table} still holds {$rows->total} row(s) naming 'elavon'; removing the name would leave "
                    .'them unreferenceable. Decide what happens to those accounts first.'
                );
            }
        }

        foreach (self::LISTS as $table => $constraint) {
            DB::statement("alter table {$table} drop constraint {$constraint}");
            DB::statement("alter table {$table} add constraint {$constraint} check (provider in ('stripe', 'simplepay'))");
        }
    }
};
