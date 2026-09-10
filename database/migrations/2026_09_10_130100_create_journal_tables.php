<?php

declare(strict_types=1);

use App\Support\Database\TenantPolicy;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Double-entry journal: entries and their lines.
 *
 * Four constraints from specifikáció 14.4, and each of them lives in the
 * database rather than in application logic:
 *
 * - Every entry balances. A DEFERRABLE INITIALLY DEFERRED constraint trigger
 *   checks it at commit, so the lines can be inserted one at a time and an
 *   unbalanced entry still cannot exist. Checking this in PHP would leave a
 *   raw insert, a data migration or a console script free to write one.
 * - Append-only: no UPDATE and no DELETE grant. A correction is a reversing
 *   entry, which is what an audit trail means.
 * - One entry, one currency, with a mandatory forint equivalent on every line:
 *   Hungarian bookkeeping reads the forint column, and a mixed-currency entry
 *   cannot be summed at all.
 * - A manual entry needs two people (created_by ≠ approved_by).
 */
return new class extends Migration
{
    public function up(): void
    {
        // A named sequence rather than bigIncrements: the latter also claims the
        // primary key, which left the self-referencing reversal foreign key
        // with no unique constraint to point at.
        DB::statement('create sequence journal_entries_sequence_seq as bigint');

        Schema::create('journal_entries', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->bigInteger('sequence')->unique();
            $table->foreignUuid('tenant_id')->constrained('tenants')->cascadeOnDelete();
            $table->timestampTz('occurred_at');
            $table->string('description');
            $table->char('currency', 3);
            // A correction is a counter-entry, never an edit. The foreign key
            // is added after the table exists, because it points at itself.
            $table->uuid('reverses_entry_id')->nullable();
            $table->boolean('manual')->default(false);
            $table->string('created_by');
            $table->string('approved_by')->nullable();
            $table->uuid('trace_id')->nullable();
            $table->timestampsTz();

            $table->index(['tenant_id', 'occurred_at']);
        });

        DB::statement(
            "alter table journal_entries
             alter column sequence set default nextval('journal_entries_sequence_seq'),
             alter column sequence set not null"
        );

        DB::statement('alter sequence journal_entries_sequence_seq owned by journal_entries.sequence');

        Schema::table('journal_entries', function (Blueprint $table): void {
            $table->foreign('reverses_entry_id')->references('id')->on('journal_entries');
        });

        // An entry may be reversed once: a second reversal would leave the
        // account balanced but the history unreadable.
        DB::statement(
            'create unique index journal_entries_one_reversal
             on journal_entries (reverses_entry_id) where reverses_entry_id is not null'
        );

        // Four eyes, in the schema: a manual entry without a second person, or
        // approved by the person who made it, cannot be stored.
        DB::statement(
            'alter table journal_entries add constraint journal_entries_four_eyes
             check (
               (manual = false and approved_by is null)
               or (manual = true and approved_by is not null and approved_by <> created_by)
             )'
        );

        Schema::create('journal_lines', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignUuid('tenant_id')->constrained('tenants')->cascadeOnDelete();
            $table->foreignUuid('journal_entry_id')->constrained('journal_entries')->cascadeOnDelete();
            $table->unsignedSmallInteger('line_number');
            $table->char('account_code', 4);
            $table->foreign('account_code')->references('code')->on('ledger_accounts');
            // Integer minor units, never DECIMAL. Direction is which column
            // holds the amount, so nothing here is ever negative.
            $table->bigInteger('debit_minor')->default(0);
            $table->bigInteger('credit_minor')->default(0);
            $table->char('currency', 3);
            // The forint equivalent, mandatory even on a forint line.
            $table->bigInteger('huf_amount_minor');
            $table->timestampTz('created_at');

            $table->unique(['journal_entry_id', 'line_number']);
            $table->index(['tenant_id', 'account_code']);
        });

        DB::statement(
            'alter table journal_lines add constraint journal_lines_amounts_non_negative
             check (debit_minor >= 0 and credit_minor >= 0)'
        );

        // One side per line: a line that is both a debit and a credit is two
        // lines someone merged, and it hides what happened.
        DB::statement(
            'alter table journal_lines add constraint journal_lines_one_side
             check ((debit_minor > 0 and credit_minor = 0) or (credit_minor > 0 and debit_minor = 0))'
        );

        $this->createBalanceTrigger();
        $this->createCurrencyTrigger();

        // Append-only: insert and read, nothing else. This is the grant the
        // specification asks for, and the reason a correction has to be an
        // entry of its own.
        TenantPolicy::apply('journal_entries', ['select', 'insert']);
        TenantPolicy::apply('journal_lines', ['select', 'insert']);

        DB::statement('grant usage, select on sequence journal_entries_sequence_seq to '.$this->appRole());
    }

    public function down(): void
    {
        DB::statement('drop trigger if exists journal_entries_balanced on journal_entries');
        DB::statement('drop trigger if exists journal_lines_currency on journal_lines');
        DB::statement('drop function if exists ventpay_assert_entry_balanced()');
        DB::statement('drop function if exists ventpay_assert_line_currency()');

        Schema::dropIfExists('journal_lines');
        Schema::dropIfExists('journal_entries');
        DB::statement('drop sequence if exists journal_entries_sequence_seq');
    }

    /**
     * Deferred to commit, because the lines arrive after the entry: an
     * immediate check would reject the first line of every entry.
     */
    private function createBalanceTrigger(): void
    {
        DB::unprepared(<<<'SQL'
            create or replace function ventpay_assert_entry_balanced() returns trigger as $ventpay$
            declare
              debit_total bigint;
              credit_total bigint;
              line_count integer;
            begin
              select coalesce(sum(debit_minor), 0), coalesce(sum(credit_minor), 0), count(*)
                into debit_total, credit_total, line_count
                from journal_lines
               where journal_entry_id = new.id;

              if line_count < 2 then
                raise exception 'A journal entry needs at least two lines, % has %', new.id, line_count
                  using errcode = 'check_violation';
              end if;

              if debit_total <> credit_total then
                raise exception 'Journal entry % is unbalanced: debits %, credits %',
                  new.id, debit_total, credit_total
                  using errcode = 'check_violation';
              end if;

              return new;
            end;
            $ventpay$ language plpgsql;
        SQL);

        DB::statement(
            'create constraint trigger journal_entries_balanced
             after insert on journal_entries
             deferrable initially deferred
             for each row execute function ventpay_assert_entry_balanced()'
        );
    }

    /**
     * One entry, one currency. A mixed-currency entry balances by accident at
     * best, and cannot be summed at all.
     */
    private function createCurrencyTrigger(): void
    {
        DB::unprepared(<<<'SQL'
            create or replace function ventpay_assert_line_currency() returns trigger as $ventpay$
            declare
              entry_currency char(3);
            begin
              select currency into entry_currency from journal_entries where id = new.journal_entry_id;

              if entry_currency is null then
                raise exception 'Journal line % references no entry', new.id
                  using errcode = 'foreign_key_violation';
              end if;

              if entry_currency <> new.currency then
                raise exception 'Journal line currency % does not match entry currency %',
                  new.currency, entry_currency
                  using errcode = 'check_violation';
              end if;

              return new;
            end;
            $ventpay$ language plpgsql;
        SQL);

        DB::statement(
            'create trigger journal_lines_currency
             before insert on journal_lines
             for each row execute function ventpay_assert_line_currency()'
        );
    }

    private function appRole(): string
    {
        $role = (string) config('ventpay.tenancy.app_role');

        if (preg_match('/^[a-z_][a-z0-9_]*$/', $role) !== 1) {
            throw new RuntimeException("Refusing to use '{$role}' as a SQL identifier.");
        }

        return $role;
    }
};
