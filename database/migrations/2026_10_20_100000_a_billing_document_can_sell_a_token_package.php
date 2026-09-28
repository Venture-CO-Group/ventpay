<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * A billing document can sell a token package (M6.4b PR 3).
 *
 * Until now a document belonged to a subscription and a billing period. A
 * token package is a one-off sale, so:
 *
 * - `source` says which it is, and `subscription_id` is required exactly when
 *   the source is a subscription. NOT PURELY AN EXTENSION: a document without
 *   a subscription is new, and a reader that assumed one will see a null. It
 *   is backwards compatible — no existing document changes — and it is said
 *   out loud here and in the PR.
 * - The PERIOD STAYS REQUIRED. For a one-off sale it is the day of supply in
 *   the tenant's zone — [the moment of the order, the next local midnight) —
 *   so `SupplyDate` and every reader of the period keep working unchanged.
 * - `tax_rate_kind`: the kind the Tax module is asked for. `standard` for
 *   every subscription document, as before; the package's kind for a token
 *   package, so a reassessment after a review asks for the same thing.
 * - The line keeps a SNAPSHOT of the package — product, count, lifetime. A
 *   published package can still be removed by the owner, and the document has
 *   to say what it sold without it. No foreign key into the catalogue for the
 *   same reason.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('billing_documents', function (Blueprint $table): void {
            $table->string('source', 20)->default('subscription');
            $table->string('tax_rate_kind', 16)->default('standard');
        });

        DB::statement('alter table billing_documents alter column subscription_id drop not null');
        DB::statement(
            "alter table billing_documents add constraint billing_documents_source_known
             check (source in ('subscription', 'token_package'))"
        );
        DB::statement(
            "alter table billing_documents add constraint billing_documents_subscription_matches_source
             check ((source = 'subscription') = (subscription_id is not null))"
        );
        DB::statement(
            "alter table billing_documents add constraint billing_documents_tax_rate_kind_known
             check (tax_rate_kind in ('standard', 'reduced', 'zero', 'exempt'))"
        );

        // Neither changes after the document is raised, not even on a draft:
        // the source decides how the ledger books it, and the kind is what
        // the tax was asked for. The freeze trigger covers the amounts of a
        // finalised document; this covers these two always.
        DB::unprepared(<<<'SQL'
            create or replace function ventpay_billing_document_source_fixed() returns trigger as $ventpay$
            begin
              if new.source is distinct from old.source or new.tax_rate_kind is distinct from old.tax_rate_kind then
                raise exception 'Billing document %: its source and tax rate kind are fixed when it is raised', old.id
                  using errcode = 'check_violation';
              end if;

              return new;
            end;
            $ventpay$ language plpgsql;

            create trigger billing_documents_source_fixed before update on billing_documents
              for each row execute function ventpay_billing_document_source_fixed();
        SQL);

        Schema::table('billing_document_lines', function (Blueprint $table): void {
            $table->uuid('token_package_id')->nullable();
            $table->string('token_product_key', 120)->nullable();
            $table->bigInteger('token_count')->nullable();
            $table->integer('token_expires_after_days')->nullable();
        });

        DB::statement('alter table billing_document_lines drop constraint billing_document_lines_kind_known');
        DB::statement(
            "alter table billing_document_lines add constraint billing_document_lines_kind_known
             check (kind in ('subscription', 'proration_credit', 'proration_debit', 'usage', 'one_time', 'discount', 'token_package'))"
        );
        // A token line carries the whole snapshot, and no other line carries
        // any of it. `coalesce`, because a CHECK passes on NULL: `token_count
        // > 0` alone let a token line without a count through.
        DB::statement(
            "alter table billing_document_lines add constraint billing_document_lines_token_snapshot
             check (
                 (kind = 'token_package'
                    and token_package_id is not null
                    and token_product_key is not null
                    and coalesce(token_count, 0) > 0
                    and coalesce(token_expires_after_days, 1) > 0)
                 or (kind <> 'token_package'
                    and token_package_id is null
                    and token_product_key is null
                    and token_count is null
                    and token_expires_after_days is null)
             )"
        );
    }

    public function down(): void
    {
        DB::statement('alter table billing_document_lines drop constraint if exists billing_document_lines_token_snapshot');
        DB::statement('alter table billing_document_lines drop constraint billing_document_lines_kind_known');
        DB::statement(
            "alter table billing_document_lines add constraint billing_document_lines_kind_known
             check (kind in ('subscription', 'proration_credit', 'proration_debit', 'usage', 'one_time', 'discount'))"
        );

        Schema::table('billing_document_lines', function (Blueprint $table): void {
            $table->dropColumn(['token_package_id', 'token_product_key', 'token_count', 'token_expires_after_days']);
        });

        DB::statement('drop trigger if exists billing_documents_source_fixed on billing_documents');
        DB::statement('drop function if exists ventpay_billing_document_source_fixed()');
        DB::statement('alter table billing_documents drop constraint if exists billing_documents_tax_rate_kind_known');
        DB::statement('alter table billing_documents drop constraint if exists billing_documents_subscription_matches_source');
        DB::statement('alter table billing_documents drop constraint if exists billing_documents_source_known');

        // Refuses, loudly, while a token-package document exists: rolling back
        // past this point would have to invent a subscription for it.
        DB::statement('alter table billing_documents alter column subscription_id set not null');

        Schema::table('billing_documents', function (Blueprint $table): void {
            $table->dropColumn(['source', 'tax_rate_kind']);
        });
    }
};
