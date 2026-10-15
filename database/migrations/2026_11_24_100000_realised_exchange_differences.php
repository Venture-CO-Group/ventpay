<?php

declare(strict_types=1);

use App\Support\Database\ModePolicy;
use App\Support\Database\TenantPolicy;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Realised exchange differences and the recovery of a written-off claim (ADR
 * 0011, owner decisions 2026-10-15; HUMAN-QUEUE #70 (b), #91).
 *
 * - The chart learns 4800 Árfolyamnyereség, 5400 Árfolyamveszteség and 4900
 *   Egyéb bevétel.
 * - A journal entry may name the billing document it moves
 *   (`billing_document_id`); an exchange-difference entry names the entry it
 *   realises (`realises_entry_id`) and the currency it realises
 *   (`realises_currency`) — it is booked in forints, beside the foreign one.
 * - `fx_lots`: each foreign-currency increase of a document's receivable
 *   (1200) or refund liability (2400) is a lot with its own forint value; a
 *   decrease consumes the oldest lots first (FIFO, owner decision). The
 *   difference between the forints a decrease is booked at and the forints
 *   the consumed lots carry is the realised difference.
 * - `billing_documents.recovered_minor` / `recovered_tax_minor`: what came in
 *   on a written-off claim, held on the document under its lock so a second
 *   payment cannot book the same income twice, and so a VAT reversal can take
 *   off only what was not recovered (#91, A13 reviews).
 */
return new class extends Migration
{
    private const ACCOUNTS = [
        ['code' => '4800', 'name' => 'Árfolyamnyereség', 'type' => 'revenue'],
        ['code' => '4900', 'name' => 'Egyéb bevétel', 'type' => 'revenue'],
        ['code' => '5400', 'name' => 'Árfolyamveszteség', 'type' => 'expense'],
    ];

    public function up(): void
    {
        foreach (self::ACCOUNTS as $account) {
            DB::table('ledger_accounts')->insert($account + ['active' => true, 'created_at' => now(), 'updated_at' => now()]);
        }

        Schema::table('journal_entries', function (Blueprint $table): void {
            $table->uuid('billing_document_id')->nullable();
            $table->uuid('realises_entry_id')->nullable();
            $table->char('realises_currency', 3)->nullable();
            $table->index(['tenant_id', 'billing_document_id']);
        });

        // A realised difference names its entry and currency; a period-end
        // revaluation names only the currency it revalues.
        DB::statement('alter table journal_entries add constraint journal_entries_realises_whole
            check (realises_entry_id is null or realises_currency is not null)');

        Schema::create('fx_lots', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignUuid('tenant_id')->constrained('tenants')->cascadeOnDelete();
            $table->boolean('livemode');
            $table->uuid('billing_document_id');
            $table->char('account_code', 4);
            $table->char('currency', 3);
            $table->uuid('journal_entry_id');
            $table->bigInteger('amount_remaining_minor');
            $table->bigInteger('huf_remaining_minor');
            $table->timestampsTz();

        });

        // The FIFO order, not the clock: two lots of one entry share a moment.
        DB::statement('alter table fx_lots add column seq bigint generated always as identity');
        DB::statement('create index fx_lots_fifo on fx_lots (tenant_id, livemode, billing_document_id, account_code, currency, seq)');

        DB::statement('alter table fx_lots add constraint fx_lots_remaining
            check (amount_remaining_minor >= 0 and huf_remaining_minor >= 0)');

        TenantPolicy::apply('fx_lots', ['select', 'insert', 'update']);
        ModePolicy::apply('fx_lots');

        Schema::table('billing_documents', function (Blueprint $table): void {
            $table->bigInteger('recovered_minor')->default(0);
            $table->bigInteger('recovered_tax_minor')->default(0);
        });

        // One row per payment that arrived on a written-off claim (#91): the
        // durable mark that it was recorded — an outbox row is pruned after 30
        // days, and a provider replay after that must not recover it twice.
        Schema::create('billing_document_recoveries', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignUuid('tenant_id')->constrained('tenants')->cascadeOnDelete();
            $table->boolean('livemode');
            $table->uuid('billing_document_id');
            $table->uuid('payment_id');
            $table->char('currency', 3);
            $table->bigInteger('amount_minor');
            $table->bigInteger('net_minor');
            $table->bigInteger('tax_minor');
            $table->bigInteger('excess_minor');
            $table->string('tax_target', 12);
            $table->timestampTz('created_at');

            $table->unique(['tenant_id', 'livemode', 'payment_id']);
        });

        DB::statement("alter table billing_document_recoveries add constraint billing_document_recoveries_target_known
            check (tax_target in ('receivable', 'restored'))");

        TenantPolicy::apply('billing_document_recoveries', ['select', 'insert']);
        ModePolicy::apply('billing_document_recoveries');

        DB::statement('alter table billing_documents add constraint billing_documents_recovered_fits
            check (recovered_minor >= 0 and recovered_tax_minor >= 0 and recovered_tax_minor <= recovered_minor)');

        DB::unprepared(<<<'SQL'
            create or replace function ventpay_billing_document_frozen()
            returns trigger
            language plpgsql
            as $$
            declare
                movable constant text[] := array[
                    'status',
                    'voided_at',
                    'written_off_at',
                    'updated_at',
                    'credited_total_minor',
                    'credited_tax_minor',
                    'vat_reversed_at',
                    'billing_run_id',
                    'paid_minor',
                    'paid_at',
                    'credit_applied_minor',
                    'recovered_minor',
                    'recovered_tax_minor'
                ];
            begin
                if new.status is distinct from old.status then
                    if not (
                        (old.status = 'draft' and new.status in ('open', 'void'))
                        or (old.status = 'open' and new.status in ('paid', 'void', 'uncollectible', 'credited'))
                    ) then
                        raise exception
                            'A billing document cannot go from % to %.', old.status, new.status
                            using errcode = 'restrict_violation';
                    end if;
                end if;

                if new.voided_at is distinct from old.voided_at and old.voided_at is not null then
                    raise exception
                        'Billing document % has already been voided.', old.id
                        using errcode = 'restrict_violation';
                end if;

                if new.written_off_at is distinct from old.written_off_at and old.written_off_at is not null then
                    raise exception
                        'Billing document % has already been written off.', old.id
                        using errcode = 'restrict_violation';
                end if;

                if new.vat_reversed_at is distinct from old.vat_reversed_at and old.vat_reversed_at is not null then
                    raise exception
                        'The VAT on billing document % has already been reversed.', old.id
                        using errcode = 'restrict_violation';
                end if;

                -- What was paid only grows, and only when an open document is
                -- paid: a credit note's split is read from it.
                if new.paid_minor < old.paid_minor then
                    raise exception
                        'What was paid on billing document % cannot go down.', old.id
                        using errcode = 'restrict_violation';
                end if;

                if new.paid_minor is distinct from old.paid_minor
                    and not (old.status = 'open' and new.status = 'paid')
                then
                    raise exception
                        'What was paid on billing document % moves only when it is paid.', old.id
                        using errcode = 'restrict_violation';
                end if;

                -- And WHEN it was paid (#88): written once, on that same
                -- transition, never moved afterwards.
                if new.paid_at is distinct from old.paid_at
                    and not (old.status = 'open' and new.status = 'paid' and old.paid_at is null)
                then
                    raise exception
                        'When billing document % was paid is written once, when it is paid.', old.id
                        using errcode = 'restrict_violation';
                end if;

                -- What came off as the customer's credit (#93 b) only grows, and
                -- only while the document is open — or on the move that pays it.
                if new.credit_applied_minor < old.credit_applied_minor then
                    raise exception
                        'The credit applied to billing document % cannot go down.', old.id
                        using errcode = 'restrict_violation';
                end if;

                if new.credit_applied_minor is distinct from old.credit_applied_minor
                    and not (old.status = 'open' and new.status in ('open', 'paid'))
                then
                    raise exception
                        'Credit is applied to billing document % only while it is open.', old.id
                        using errcode = 'restrict_violation';
                end if;

                -- What was recovered on a written-off claim (#91) only grows, and
                -- only while the document stays written off.
                if new.recovered_minor < old.recovered_minor or new.recovered_tax_minor < old.recovered_tax_minor then
                    raise exception
                        'What was recovered on billing document % cannot go down.', old.id
                        using errcode = 'restrict_violation';
                end if;

                if (new.recovered_minor is distinct from old.recovered_minor or new.recovered_tax_minor is distinct from old.recovered_tax_minor)
                    and not (old.status = 'uncollectible' and new.status = 'uncollectible')
                then
                    raise exception
                        'A recovery is recorded on billing document % only while it is written off.', old.id
                        using errcode = 'restrict_violation';
                end if;

                if old.status = 'draft' then
                    return new;
                end if;

                if new.billing_run_id is distinct from old.billing_run_id
                    and new.billing_run_id is not null
                then
                    raise exception
                        'Billing document % is %, so its amounts are frozen.', old.id, old.status
                        using errcode = 'restrict_violation';
                end if;

                if to_jsonb(new) - movable is distinct from to_jsonb(old) - movable then
                    raise exception
                        'Billing document % is %, so its amounts are frozen.', old.id, old.status
                        using errcode = 'restrict_violation';
                end if;

                return new;
            end;
            $$;
        SQL);
    }

    public function down(): void
    {
        DB::unprepared(<<<'SQL'
            create or replace function ventpay_billing_document_frozen()
            returns trigger
            language plpgsql
            as $$
            declare
                movable constant text[] := array[
                    'status',
                    'voided_at',
                    'written_off_at',
                    'updated_at',
                    'credited_total_minor',
                    'credited_tax_minor',
                    'vat_reversed_at',
                    'billing_run_id',
                    'paid_minor',
                    'paid_at',
                    'credit_applied_minor'
                ];
            begin
                if new.status is distinct from old.status then
                    if not (
                        (old.status = 'draft' and new.status in ('open', 'void'))
                        or (old.status = 'open' and new.status in ('paid', 'void', 'uncollectible', 'credited'))
                    ) then
                        raise exception
                            'A billing document cannot go from % to %.', old.status, new.status
                            using errcode = 'restrict_violation';
                    end if;
                end if;

                if new.voided_at is distinct from old.voided_at and old.voided_at is not null then
                    raise exception
                        'Billing document % has already been voided.', old.id
                        using errcode = 'restrict_violation';
                end if;

                if new.written_off_at is distinct from old.written_off_at and old.written_off_at is not null then
                    raise exception
                        'Billing document % has already been written off.', old.id
                        using errcode = 'restrict_violation';
                end if;

                if new.vat_reversed_at is distinct from old.vat_reversed_at and old.vat_reversed_at is not null then
                    raise exception
                        'The VAT on billing document % has already been reversed.', old.id
                        using errcode = 'restrict_violation';
                end if;

                -- What was paid only grows, and only when an open document is
                -- paid: a credit note's split is read from it.
                if new.paid_minor < old.paid_minor then
                    raise exception
                        'What was paid on billing document % cannot go down.', old.id
                        using errcode = 'restrict_violation';
                end if;

                if new.paid_minor is distinct from old.paid_minor
                    and not (old.status = 'open' and new.status = 'paid')
                then
                    raise exception
                        'What was paid on billing document % moves only when it is paid.', old.id
                        using errcode = 'restrict_violation';
                end if;

                -- And WHEN it was paid (#88): written once, on that same
                -- transition, never moved afterwards.
                if new.paid_at is distinct from old.paid_at
                    and not (old.status = 'open' and new.status = 'paid' and old.paid_at is null)
                then
                    raise exception
                        'When billing document % was paid is written once, when it is paid.', old.id
                        using errcode = 'restrict_violation';
                end if;

                -- What came off as the customer's credit (#93 b) only grows, and
                -- only while the document is open — or on the move that pays it.
                if new.credit_applied_minor < old.credit_applied_minor then
                    raise exception
                        'The credit applied to billing document % cannot go down.', old.id
                        using errcode = 'restrict_violation';
                end if;

                if new.credit_applied_minor is distinct from old.credit_applied_minor
                    and not (old.status = 'open' and new.status in ('open', 'paid'))
                then
                    raise exception
                        'Credit is applied to billing document % only while it is open.', old.id
                        using errcode = 'restrict_violation';
                end if;

                if old.status = 'draft' then
                    return new;
                end if;

                if new.billing_run_id is distinct from old.billing_run_id
                    and new.billing_run_id is not null
                then
                    raise exception
                        'Billing document % is %, so its amounts are frozen.', old.id, old.status
                        using errcode = 'restrict_violation';
                end if;

                if to_jsonb(new) - movable is distinct from to_jsonb(old) - movable then
                    raise exception
                        'Billing document % is %, so its amounts are frozen.', old.id, old.status
                        using errcode = 'restrict_violation';
                end if;

                return new;
            end;
            $$;
        SQL);

        DB::statement('alter table billing_documents drop constraint billing_documents_recovered_fits');

        Schema::table('billing_documents', function (Blueprint $table): void {
            $table->dropColumn(['recovered_minor', 'recovered_tax_minor']);
        });

        Schema::dropIfExists('billing_document_recoveries');
        Schema::dropIfExists('fx_lots');

        DB::statement('alter table journal_entries drop constraint journal_entries_realises_whole');

        Schema::table('journal_entries', function (Blueprint $table): void {
            $table->dropIndex(['tenant_id', 'billing_document_id']);
            $table->dropColumn(['billing_document_id', 'realises_entry_id', 'realises_currency']);
        });

        // Refused by the journal's foreign key once anything posted to them —
        // and that is the right answer: a chart row with history stays.
        DB::table('ledger_accounts')->whereIn('code', array_column(self::ACCOUNTS, 'code'))->delete();
    }
};
