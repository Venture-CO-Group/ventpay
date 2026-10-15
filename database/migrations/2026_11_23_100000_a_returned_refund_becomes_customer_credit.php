<?php

declare(strict_types=1);

use App\Support\Database\ModePolicy;
use App\Support\Database\TenantPolicy;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * A refund that came back becomes the customer's credit, and the next document
 * is settled from it first (HUMAN-QUEUE #93 (b), owner decision 2026-10-15).
 *
 * `customer_credits` holds what is owed back to a customer — opened when a
 * refund returns (the card it went to is gone) — and what of it is left.
 * `billing_documents.credit_applied_minor` is how much of a document that
 * credit settled: the charge asks for the rest. A settlement, not a discount —
 * the invoice, its revenue and its VAT are what they were; the ledger moves
 * the amount from what we owe the customer (2400) to what they owe us (1200).
 *
 * The freeze trigger learns the one new movable column: it only grows, and only
 * while the document is open or on the move that pays it.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('billing_documents', function (Blueprint $table): void {
            $table->bigInteger('credit_applied_minor')->default(0);
        });

        DB::statement('alter table billing_documents add constraint billing_documents_credit_applied_fits
            check (credit_applied_minor >= 0 and credit_applied_minor <= total_minor)');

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

        Schema::create('customer_credits', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignUuid('tenant_id')->constrained('tenants')->cascadeOnDelete();
            $table->boolean('livemode');
            $table->uuid('customer_id');
            $table->char('currency', 3);
            $table->bigInteger('amount_minor');
            $table->bigInteger('remaining_minor');
            // The refund that came back. One credit per refund: a replayed
            // notification must not owe the customer twice.
            $table->uuid('source_refund_id');
            $table->timestampsTz();

            $table->unique(['tenant_id', 'livemode', 'source_refund_id']);
            $table->index(['tenant_id', 'livemode', 'customer_id', 'currency']);
        });

        DB::statement('alter table customer_credits add constraint customer_credits_amounts
            check (amount_minor > 0 and remaining_minor >= 0 and remaining_minor <= amount_minor)');

        TenantPolicy::apply('customer_credits', ['select', 'insert', 'update']);
        ModePolicy::apply('customer_credits');
    }

    public function down(): void
    {
        Schema::dropIfExists('customer_credits');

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
                    'paid_at'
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

        DB::statement('alter table billing_documents drop constraint billing_documents_credit_applied_fits');

        Schema::table('billing_documents', function (Blueprint $table): void {
            $table->dropColumn('credit_applied_minor');
        });
    }
};
