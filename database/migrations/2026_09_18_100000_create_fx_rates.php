<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * The central bank's daily quotations (specifikáció 7.3).
 *
 * Not tenant-scoped, like `currencies` and `ledger_accounts`: a rate is a fact
 * about a day, the same for everybody, and a per-tenant copy would be a second
 * place for it to be wrong.
 *
 * The rate is stored as text and read as a string: a rate multiplies money, so
 * a binary rounding error here is a rounding error in an amount somebody pays,
 * and every conversion runs on bcmath. Storing it as NUMERIC would have been
 * the obvious choice and would have needed an exception to the "no DECIMAL in
 * a migration" rule — see the column for why the rule keeps its absoluteness
 * instead.
 *
 * The shape CHECK bounds the digits on both sides of the point. A text column
 * gives up what NUMERIC(p,s) enforces, and this is where that is bought back:
 * the rate ends up in a multiplier, and an unbounded scale there is a factor
 * that no longer fits anything.
 *
 * `unit` is on the row because the source quotes some currencies per hundred:
 * JPY is quoted as forint per 100 yen. Assuming one is the mistake that makes
 * an invoice a hundred times wrong and looks like nothing in the code.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('fx_rates', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->char('currency', 3);
            $table->unsignedInteger('unit');
            // A string, and this is the deliberate part.
            //
            // A NUMERIC column would be the obvious choice and it is the wrong
            // one here. The fourteen prohibitions say no DECIMAL and no FLOAT
            // in a migration, and a contract test enforces it without
            // exception — the moment that rule needs a carve-out it stops
            // being a rule, and the next carve-out is on a money column. A
            // rate is not money, but it is also never added or compared by the
            // database: the application reads it as a string and multiplies on
            // bcmath. So the column stores exactly what was published, and the
            // database is not invited to do arithmetic on it.
            //
            // What NUMERIC(p,s) would have given for free — a bound on the
            // precision and the scale — is written out as a CHECK below
            // instead. That bound is not decoration: an unbounded decimal
            // string reaches the converter's multiplier, and a rate with
            // twenty decimals would build a factor no integer holds.
            $table->string('rate', 24);
            $table->date('quote_date');
            $table->string('source', 32);
            $table->timestampTz('fetched_at');
            $table->timestampsTz();

            // Idempotent by construction: the daily job run twice writes one
            // row, because the second insert repeats every column in the key.
            //
            // The published *value* is in the key, and that is the deliberate
            // part. Keyed on (source, currency, quote_date) alone, a publisher
            // correcting a day would collide with its own earlier figure — and
            // the loader swallows a unique violation as "already loaded", so
            // ventPay would keep using the wrong rate for ever, silently, while
            // the run reported success. There is no UPDATE grant on this table
            // and there should not be: a correction is a new row, and
            // applicableOn() takes the latest fetch of the newest day.
            $table->unique(['source', 'currency', 'quote_date', 'rate', 'unit']);
            // The read path in one index: currency and source filtered, then
            // ordered by day and fetch.
            $table->index(['currency', 'source', 'quote_date', 'fetched_at']);
        });

        DB::statement('alter table fx_rates add constraint fx_rates_unit_positive check (unit > 0)');
        // The shape, checked here rather than trusted from the adapter: a
        // decimal with no sign and no exponent. A rate of zero divides by zero
        // on the way back and a negative one has no meaning — both are shapes
        // a broken feed produces, and both are refused by the pattern plus the
        // "not all zeroes" clause.
        DB::statement(
            "alter table fx_rates add constraint fx_rates_rate_shape
             check (rate ~ '^[0-9]{1,12}(\.[0-9]{1,8})?\$' and rate !~ '^0+(\.0+)?\$')"
        );
        DB::statement("alter table fx_rates add constraint fx_rates_currency_shape check (currency ~ '^[A-Z]{3}$')");

        $role = (string) Config::get('ventpay.tenancy.app_role');

        // Read and insert. A quotation is a fact of a day: correcting one is
        // publishing a new row from a new fetch, not editing the old.
        DB::statement("grant select, insert on fx_rates to {$role}");
    }

    public function down(): void
    {
        Schema::dropIfExists('fx_rates');
    }
};
