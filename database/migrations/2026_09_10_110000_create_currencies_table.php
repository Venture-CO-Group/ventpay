<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * The minor-unit exponent per currency, as a table rather than an assumption.
 *
 * HUF is zero. A system that assumes hundredths is wrong about the forint, and
 * a hundredfold error in a ledger is not something a later test finds.
 *
 * Not tenant-scoped: ISO 4217 is the same for everyone.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('currencies', function (Blueprint $table): void {
            $table->char('code', 3)->primary();
            // smallint, never numeric: this is a count of decimal places.
            $table->smallInteger('exponent');
            $table->timestampsTz();
        });

        // The table refuses a malformed row: one bad exponent used to be able to
        // stop every currency, the forint included.
        DB::statement("alter table currencies add constraint currencies_code_shape check (code ~ '^[A-Z]{3}$')");
        DB::statement('alter table currencies add constraint currencies_exponent_range check (exponent between 0 and 4)');

        DB::statement('grant select on currencies to '.$this->appRole());

        /** @var array<string, int> $exponents */
        $exponents = Config::get('ventpay.money.exponents');

        foreach ($exponents as $code => $exponent) {
            DB::table('currencies')->insert([
                'code' => $code,
                'exponent' => $exponent,
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('currencies');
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
