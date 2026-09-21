<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * The way out of a close — HUMAN-QUEUE #33, owner decision of 2026-09-19.
 *
 * Closing was one-way, and deliberately: the application role has neither
 * `update` nor `delete` on `accounting_periods`, so a month closed by a
 * mistyped command or a misread report stayed closed for good, and every
 * later month's reconciliation rested on an endpoint that was never true.
 * The discipline was right; having no exit was not.
 *
 * WHAT THE OWNER GRANTED, and what they did not. Not an editable close: the
 * close row STAYS — not deleted, not overwritten — and the reopening writes
 * its own reason and its own name beside it. A reader of the books sees that
 * the month was closed, and then that somebody, for a stated reason, opened
 * it again. A reopening only a `psql` history knows about is the same defect
 * as a close that an UPDATE can undo: the absence of a trace.
 *
 * THREE COLUMNS AND A COLUMN-LEVEL GRANT. `grant update (…)` names exactly
 * the three columns a reopening touches, so "a close cannot be edited" stays
 * literally true at the database — the year, the month, `closed_at` and
 * `closed_by` remain beyond the application role's reach, and no application
 * bug can move them. The alternative was running the reopening on the owner
 * connection, which would have put it outside row level security and outside
 * the transaction that writes the audit line.
 *
 * AND THE UNIQUE INDEX BECOMES PARTIAL. A reopened month has to be closable
 * again, and closing inserts. Scoped to the rows that still stand
 * (`reopened_at is null`), the index goes on saying the thing worth saying —
 * a month is closed at most once at a time — while the history of closes and
 * reopenings accumulates underneath it.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('accounting_periods', function (Blueprint $table): void {
            $table->timestampTz('reopened_at')->nullable();
            // The ventSSO subject who reopened it. A reopening is a person's
            // act just as a close is.
            $table->string('reopened_by', 128)->nullable();
            // Why. Free text, and required by the service rather than by the
            // column, because a column cannot tell a reason from a full stop.
            $table->text('reopen_reason')->nullable();
        });

        DB::statement(
            'alter table accounting_periods add constraint accounting_periods_reopened_consistently
             check (
               (reopened_at is null and reopened_by is null and reopen_reason is null)
               or (reopened_at is not null and reopened_by is not null and reopen_reason is not null)
             )'
        );

        // The three columns move together or not at all, so the three-way
        // check above can never be the only thing standing between a
        // half-written reopening and a month that is neither open nor closed.
        DB::statement('alter table accounting_periods drop constraint accounting_periods_tenant_id_year_month_unique');

        DB::statement(
            'create unique index accounting_periods_one_standing_close
             on accounting_periods (tenant_id, year, month) where reopened_at is null'
        );

        $role = self::role();

        // COLUMN-LEVEL. Everything else on this row stays unwritable by the
        // application role, which is what makes "the close itself cannot be
        // edited" a fact rather than a convention.
        DB::statement(
            "grant update (reopened_at, reopened_by, reopen_reason) on accounting_periods to {$role}"
        );

        // And once. A reopening that already happened does not happen again,
        // and its moment does not move: the date is what says when the month
        // became writable, and a later run's items depend on it.
        DB::unprepared(<<<'SQL'
            create or replace function ventpay_accounting_period_reopened_once()
            returns trigger
            language plpgsql
            as $$
            begin
                if old.reopened_at is not null then
                    raise exception
                        'Accounting period %-% has already been reopened.', old.year, old.month
                        using errcode = 'restrict_violation';
                end if;

                return new;
            end;
            $$;

            create trigger accounting_period_reopened_once
            before update on accounting_periods
            for each row
            execute function ventpay_accounting_period_reopened_once();
        SQL);
    }

    public function down(): void
    {
        DB::unprepared(<<<'SQL'
            drop trigger if exists accounting_period_reopened_once on accounting_periods;
            drop function if exists ventpay_accounting_period_reopened_once();
        SQL);

        $role = self::role();

        DB::statement("revoke update on accounting_periods from {$role}");

        DB::statement('drop index accounting_periods_one_standing_close');

        DB::statement('alter table accounting_periods drop constraint accounting_periods_reopened_consistently');

        Schema::table('accounting_periods', function (Blueprint $table): void {
            $table->dropColumn(['reopened_at', 'reopened_by', 'reopen_reason']);
            $table->unique(['tenant_id', 'year', 'month']);
        });
    }

    /**
     * The application role's name, checked before it reaches a `grant`.
     *
     * An identifier cannot be bound as a parameter, so nothing but the
     * expected shape gets through — the same rule `TenantPolicy` applies, and
     * for the same reason.
     */
    private static function role(): string
    {
        $role = (string) Config::get('ventpay.tenancy.app_role');

        if (preg_match('/^[a-z_][a-z0-9_]*$/', $role) !== 1) {
            throw new RuntimeException("Refusing to use '{$role}' as a SQL identifier.");
        }

        return $role;
    }
};
