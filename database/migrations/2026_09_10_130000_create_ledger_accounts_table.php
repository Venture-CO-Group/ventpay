<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * The chart of accounts, from specifikáció 14.2.
 *
 * A proposal until an accountant has read it: LEDGER_AUTHORITATIVE cannot be
 * turned on before that review (HUMAN-QUEUE #1). Until then the ledger runs and
 * writes entries, and nothing treats it as the official source.
 *
 * Not tenant-scoped: every tenant posts against the same chart, and a
 * per-tenant chart would make consolidated reporting meaningless.
 */
return new class extends Migration
{
    /**
     * @var list<array{code: string, name: string, type: string}>
     */
    private const ACCOUNTS = [
        ['code' => '1100', 'name' => 'PSP követelés', 'type' => 'asset'],
        ['code' => '1200', 'name' => 'Vevőkövetelés', 'type' => 'asset'],
        ['code' => '1300', 'name' => 'Bankszámla', 'type' => 'asset'],
        ['code' => '2100', 'name' => 'Fizetendő ÁFA', 'type' => 'liability'],
        ['code' => '2200', 'name' => 'Halasztott bevétel', 'type' => 'liability'],
        ['code' => '2300', 'name' => 'Token-kötelezettség', 'type' => 'liability'],
        ['code' => '2400', 'name' => 'Visszatérítési kötelezettség', 'type' => 'liability'],
        ['code' => '2500', 'name' => 'Merchant tartozás', 'type' => 'liability'],
        ['code' => '4100', 'name' => 'Előfizetési bevétel', 'type' => 'revenue'],
        ['code' => '4200', 'name' => 'Token bevétel', 'type' => 'revenue'],
        ['code' => '4300', 'name' => 'Egyszeri díj bevétel', 'type' => 'revenue'],
        ['code' => '5100', 'name' => 'PSP díj', 'type' => 'expense'],
        ['code' => '5200', 'name' => 'Chargeback díj', 'type' => 'expense'],
        ['code' => '5300', 'name' => 'Árfolyam-különbözet', 'type' => 'expense'],
    ];

    public function up(): void
    {
        Schema::create('ledger_accounts', function (Blueprint $table): void {
            $table->char('code', 4)->primary();
            $table->string('name');
            $table->string('type');
            // v2 accounts (1300 bank, 2500 merchant) exist in the chart but
            // nothing posts to them yet; the flag says so out loud.
            $table->boolean('active')->default(true);
            $table->timestampsTz();
        });

        DB::statement("alter table ledger_accounts add constraint ledger_accounts_code_shape check (code ~ '^[1-9][0-9]{3}$')");
        DB::statement(
            "alter table ledger_accounts add constraint ledger_accounts_type_known
             check (type in ('asset', 'liability', 'revenue', 'expense', 'equity'))"
        );

        foreach (self::ACCOUNTS as $account) {
            DB::table('ledger_accounts')->insert($account + [
                'active' => ! in_array($account['code'], ['1300', '2500'], true),
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        }

        DB::statement('grant select on ledger_accounts to '.$this->appRole());
    }

    public function down(): void
    {
        Schema::dropIfExists('ledger_accounts');
    }

    private function appRole(): string
    {
        $role = (string) Config::get('ventpay.tenancy.app_role');

        if (preg_match('/^[a-z_][a-z0-9_]*$/', $role) !== 1) {
            throw new RuntimeException("Refusing to use '{$role}' as a SQL identifier.");
        }

        return $role;
    }
};
