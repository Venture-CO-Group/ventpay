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
 * A day and a currency may carry several rows: the table is append-only, there
 * is no UPDATE grant, and a publisher correcting a day publishes a new
 * observation rather than editing the old one. Which one stands is decided by
 * `fetched_at` — the moment the source was *asked*, set by the adapter before
 * the call — with the `sequence` counter underneath it as a tie-break. See both
 * columns for why that order and not the reverse.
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
            // Six digits, explicitly. Laravel's default timestamp precision is
            // *zero*, and Postgres ROUNDS to the second on the way into a
            // timestamptz(0) — so two readings a fraction apart would land on
            // the same instant and the order between them would fall through to
            // the counter below, which answers a different question (which row
            // arrived, not which reading is newer). This column is the one that
            // decides which quotation of a day stands; it needs the precision
            // the value actually carries.
            $table->timestampTz('fetched_at', 6);
            // And only here. `created_at` and `updated_at` below stay at the
            // framework's default of zero on purpose: they order nothing, and
            // a precision that exists because a neighbour has it is a precision
            // nobody can explain later.
            $table->timestampsTz();

        });

        // The tie-break underneath `fetched_at`, and only that.
        //
        // A counter cannot decide which observation is the newest, because it
        // is handed out when the row is INSERTED, not when the source was
        // asked: two loads can overlap — a manual backfill beside the scheduled
        // run — and the one that asked earlier can write later. Ordered by the
        // counter alone, the stale reading would then stand over the
        // correction, permanently, on a table with no UPDATE grant.
        //
        // What it is good for is making the order *total*. Two readings that
        // genuinely share a microsecond, or a load run against a frozen clock,
        // would otherwise be separated by a random UUID.
        DB::statement('create sequence fx_rates_sequence_seq as bigint');
        DB::statement(
            "alter table fx_rates add column sequence bigint not null
             default nextval('fx_rates_sequence_seq')"
        );
        DB::statement('alter sequence fx_rates_sequence_seq owned by fx_rates.sequence');
        DB::statement('alter table fx_rates add constraint fx_rates_sequence_unique unique (sequence)');
        // The read path in one index, in the order applicableOn() asks for it.
        // Created here rather than in the blueprint above because the last
        // column is added by a raw statement.
        DB::statement(
            'create index fx_rates_read_path_index on fx_rates
             (currency, source, quote_date desc, fetched_at desc, sequence desc)'
        );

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
        // Usage only: the application inserts, and the sequence is how the
        // order of observations is established.
        DB::statement("grant usage, select on sequence fx_rates_sequence_seq to {$role}");
    }

    public function down(): void
    {
        Schema::dropIfExists('fx_rates');
        DB::statement('drop sequence if exists fx_rates_sequence_seq');
    }
};
