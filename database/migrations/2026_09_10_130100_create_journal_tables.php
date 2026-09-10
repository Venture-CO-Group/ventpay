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
            // What this entry claims to contain. The lines have to match it
            // exactly, and neither column can be corrected afterwards — there
            // is no UPDATE grant — so an entry cannot quietly grow a line in a
            // later transaction.
            $table->unsignedSmallInteger('line_count');
            $table->bigInteger('total_minor');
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

        DB::statement(
            'alter table journal_entries add constraint journal_entries_declaration_sane
             check (line_count >= 2 and total_minor > 0)'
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
        $this->createRemovalGuard();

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
        DB::statement('drop trigger if exists journal_lines_balanced on journal_lines');
        DB::statement('drop trigger if exists journal_lines_currency on journal_lines');

        foreach (['journal_entries', 'journal_lines'] as $table) {
            DB::statement("drop trigger if exists {$table}_no_delete on {$table}");
            DB::statement("drop trigger if exists {$table}_no_truncate on {$table}");
        }

        DB::statement('drop function if exists ventpay_assert_entry_balanced()');
        DB::statement('drop function if exists ventpay_assert_line_balanced()');
        DB::statement('drop function if exists ventpay_assert_line_currency()');
        DB::statement('drop function if exists ventpay_refuse_journal_removal()');

        Schema::dropIfExists('journal_lines');
        Schema::dropIfExists('journal_entries');
        DB::statement('drop sequence if exists journal_entries_sequence_seq');
    }

    /**
     * Deferred to commit, because the lines arrive after the entry: an
     * immediate check would reject the first line of every entry.
     *
     * Two triggers, one check. The entry side catches an entry that never got
     * its lines; the line side catches a line added to an entry that already
     * committed — the balance rule is only a rule if it holds for the second
     * transaction as well as the first.
     */
    private function createBalanceTrigger(): void
    {
        DB::unprepared(<<<'SQL'
            create or replace function ventpay_assert_balanced(entry_id uuid) returns void as $ventpay$
            declare
              debit_total bigint;
              credit_total bigint;
              actual_lines integer;
              declared_lines integer;
              declared_total bigint;
            begin
              select coalesce(sum(debit_minor), 0), coalesce(sum(credit_minor), 0), count(*)
                into debit_total, credit_total, actual_lines
                from journal_lines
               where journal_entry_id = entry_id;

              select line_count, total_minor into declared_lines, declared_total
                from journal_entries where id = entry_id;

              if declared_lines is null then
                -- The entry is gone, or was never there: a line without one is
                -- not a bookkeeping record at all.
                raise exception 'Journal entry % does not exist', entry_id
                  using errcode = 'foreign_key_violation';
              end if;

              if debit_total <> credit_total then
                raise exception 'Journal entry % is unbalanced: debits %, credits %',
                  entry_id, debit_total, credit_total
                  using errcode = 'check_violation';
              end if;

              -- The entry declared its own shape when it was written. A line
              -- count or a total that no longer matches means the entry was
              -- added to afterwards — which is an edit, not a correction, even
              -- when the added lines balance among themselves.
              if actual_lines <> declared_lines or debit_total <> declared_total then
                raise exception
                  'Journal entry % does not match its declaration: % line(s) of %, declared % line(s) of %',
                  entry_id, actual_lines, debit_total, declared_lines, declared_total
                  using errcode = 'check_violation';
              end if;
            end;
            $ventpay$ language plpgsql;

            create or replace function ventpay_assert_entry_balanced() returns trigger as $ventpay$
            begin
              perform ventpay_assert_balanced(new.id);
              return new;
            end;
            $ventpay$ language plpgsql;

            create or replace function ventpay_assert_line_balanced() returns trigger as $ventpay$
            begin
              perform ventpay_assert_balanced(new.journal_entry_id);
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

        // Without this one the rule holds only for the transaction that
        // created the entry: a later insert of a single line into a committed
        // entry would pass every other constraint — same currency, one side,
        // non-negative, its own line_number — and leave the entry permanently
        // unbalanced, with no way to take the row back out again.
        DB::statement(
            'create constraint trigger journal_lines_balanced
             after insert on journal_lines
             deferrable initially deferred
             for each row execute function ventpay_assert_line_balanced()'
        );
    }

    /**
     * Append-only as a structural property, not a grant.
     *
     * PostgreSQL runs a foreign key's referential actions with the privilege
     * checks bypassed, so a cascading delete on `tenants` would take journal
     * rows with it even from a role that has no DELETE here. Today that path
     * is shut because the application role cannot delete a tenant either — but
     * that is one future grant away, and this is not a guarantee that should
     * depend on remembering.
     *
     * The owner is still allowed through: dropping a tenant's data (a GDPR
     * erasure, a test's cleanup) is a deliberate act on the owner connection.
     */
    private function createRemovalGuard(): void
    {
        DB::unprepared(<<<'SQL'
            create or replace function ventpay_refuse_journal_removal() returns trigger as $ventpay$
            begin
              -- session_user, not current_user: PostgreSQL runs a foreign
              -- key's referential actions as the owner of the table, so inside
              -- a cascaded delete current_user is already the owner and the
              -- check would pass for everyone. session_user stays whoever
              -- opened the connection.
              if session_user <> (select pg_get_userbyid(relowner) from pg_class where oid = tg_relid) then
                raise exception 'The journal is append-only: % on % is refused', tg_op, tg_table_name
                  using errcode = 'insufficient_privilege';
              end if;

              return case tg_op when 'DELETE' then old else null end;
            end;
            $ventpay$ language plpgsql;
        SQL);

        foreach (['journal_entries', 'journal_lines'] as $table) {
            // Row level, so a cascaded delete fires it too — a statement
            // trigger would not see the rows a foreign key removes.
            DB::statement(
                "create trigger {$table}_no_delete before delete on {$table}
                 for each row execute function ventpay_refuse_journal_removal()"
            );

            DB::statement(
                "create trigger {$table}_no_truncate before truncate on {$table}
                 for each statement execute function ventpay_refuse_journal_removal()"
            );
        }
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
