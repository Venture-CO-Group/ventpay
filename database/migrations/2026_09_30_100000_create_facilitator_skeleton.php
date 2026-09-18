<?php

declare(strict_types=1);

use App\Support\Database\TenantPolicy;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * The v2 skeleton (specifikáció 17.1, 23.3).
 *
 * Specifikáció 2.3 says what these tables are for: *"the schema, the ledger and
 * the KYC module already assume it, so that v2 is a SWITCH rather than a
 * migration."* The ledger half is already done — `1300 Bankszámla` and
 * `2500 Merchant tartozás` have sat in the chart of accounts as inactive rows
 * since M0. This is the schema half.
 *
 * WHAT CHANGES IN v2, in one sentence: today the money goes to the merchant's
 * own provider account and ventPay never holds it; in facilitator mode ventPay
 * is the merchant of record, holds the money, and owes it onward. That is the
 * difference between an orchestrator and a payment institution, and it is why
 * these three tables exist before anybody needs them: adding them later would
 * mean migrating live money.
 *
 * THREE TABLES, THREE DIFFERENT OWNERS, and that is the part worth getting
 * right now:
 *
 * - `platform_accounts` is OURS. The facilitator's own provider account, one
 *   per provider and currency. No tenant column, because it belongs to nobody's
 *   tenant — and a tenant column here would be the beginning of every tenant
 *   believing it owns a slice of the platform's balance.
 * - `kyc_profiles` is the TENANT'S IDENTITY, and holds the least that can
 *   answer "may this merchant be paid".
 * - `payouts` is the TENANT'S MONEY, on the way to it.
 *
 * EMPTY, AND REFUSING. The tables ship with no rows and the capability behind
 * them ships off: `FACILITATOR_LIVE` is false, and the `Payouts` contract's
 * Null implementation raises rather than answering an empty list. A skeleton
 * that answers "nothing to pay out" is indistinguishable from a working system
 * with nothing to pay out, and the day somebody wires a screen to it, that is
 * the answer it will show.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('platform_accounts', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            // Which provider, and which of its accounts. Matched to the closed
            // provider list the gateway accounts already use — one name, one
            // decision, and a typo here would be an account nobody reviewed.
            $table->string('provider', 32);
            $table->string('external_account_id', 190);
            // One settlement balance per currency, which is how every provider
            // holds money and therefore how it has to be reconciled.
            $table->char('currency', 3);
            // Live or test, the same distinction the gateway accounts draw, and
            // for the same reason: a test credential against a live account
            // moves real money.
            $table->boolean('livemode');
            $table->timestampsTz();

            // One account per provider, currency and world. Two rows for the
            // same triple would make "which balance is this" unanswerable, and
            // that question has money on it.
            $table->unique(['provider', 'currency', 'livemode'], 'platform_accounts_one_per_balance');
            // So a payout's foreign key can carry the currency with it. Without
            // this a HUF payout could cite a EUR balance and the row would be
            // perfectly valid — free to prevent while the table is empty, and a
            // migration over live money afterwards.
            $table->unique(['id', 'currency'], 'platform_accounts_id_carries_currency');
        });

        DB::statement(
            "alter table platform_accounts add constraint platform_accounts_provider_known
             check (provider in ('stripe', 'simplepay'))"
        );

        Schema::create('kyc_profiles', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->uuid('tenant_id');
            // WHAT THIS TABLE DELIBERATELY DOES NOT HOLD: document numbers,
            // document images, dates of birth, addresses, tax identifiers.
            // Those belong to a KYC provider and — if a copy ever has to exist
            // — to ventVault, which is the owner of file storage and
            // encryption. A column added now "to be filled in v2" is the same
            // privacy liability as a filled one: the schema is what a data
            // protection review reads, and it should say we do not keep this.
            //
            // What is here answers one question — MAY THIS MERCHANT BE PAID —
            // and nothing else.
            $table->string('status', 24);
            // Who decided, in their own namespace. Not the answer itself: the
            // provider's verdict is theirs to keep, and ours to point at.
            $table->string('provider', 32)->nullable();
            $table->string('provider_reference', 190)->nullable();
            // When the answer was given, and when it stops being usable. A KYC
            // verdict has a shelf life, and a system that does not record it
            // pays out on a five-year-old check.
            $table->timestampTz('decided_at')->nullable();
            $table->timestampTz('expires_at')->nullable();
            $table->timestampsTz();

            // One profile per tenant. A second one would mean two answers to
            // the same question, and a payout path would have to choose — and
            // this is strictly stronger than the usual `(tenant_id, id)` pair,
            // which would only be a second index saying less.
            $table->unique('tenant_id', 'kyc_profiles_one_per_tenant');
            $table->foreign('tenant_id')->references('id')->on('tenants')->cascadeOnDelete();
        });

        DB::statement(
            "alter table kyc_profiles add constraint kyc_profiles_known_status
             check (status in ('unstarted', 'pending', 'approved', 'rejected', 'expired'))"
        );

        DB::statement(
            "alter table kyc_profiles add constraint kyc_profiles_decision_has_a_decider
             check ((status in ('unstarted', 'pending') and decided_at is null)
                 or (status in ('approved', 'rejected', 'expired') and decided_at is not null))"
        );

        TenantPolicy::apply('kyc_profiles', ['select', 'insert', 'update']);

        Schema::create('payouts', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->uuid('tenant_id');
            // Money, the only way this system counts it: an integer of minor
            // units and a currency beside it. Never a fixed-point column — that
            // would be the first prohibition wearing a schema for a disguise,
            // and a contract test reads these migrations for exactly that. (It
            // reads them as TEXT, so it caught the example this comment used to
            // spell out. Narrowing the guard to skip comments would make it
            // weaker than the mistake it exists to stop; rewording costs
            // nothing.)
            $table->bigInteger('amount_minor');
            $table->char('currency', 3);
            $table->string('state', 24);
            // Which of the platform's balances it leaves from. Composite is
            // pointless here — the platform account has no tenant — but the
            // reference has to exist, or a payout cannot be reconciled against
            // the provider's own movement.
            $table->uuid('platform_account_id')->nullable();
            // The provider's name for the transfer, once it has one.
            $table->string('gateway_reference', 190)->nullable();
            // Derived from the internal operation, never random: the third
            // prohibition applies to money leaving as much as to money
            // arriving, and a retried payout that pays twice is the worst
            // failure this table can have.
            $table->string('idempotency_key', 190);
            $table->timestampTz('scheduled_for')->nullable();
            $table->timestampTz('paid_at')->nullable();
            $table->timestampsTz();

            $table->unique(['tenant_id', 'id']);
            $table->unique(['tenant_id', 'idempotency_key'], 'payouts_one_per_operation');
            $table->foreign('tenant_id')->references('id')->on('tenants')->cascadeOnDelete();
            // COMPOSITE, so the currency travels with the reference: a payout
            // may only leave a balance held in the same currency it is paid in.
            $table->foreign(['platform_account_id', 'currency'])
                ->references(['id', 'currency'])
                ->on('platform_accounts');
            $table->index(['tenant_id', 'state', 'scheduled_for'], 'payouts_due');
        });

        DB::statement(
            "alter table payouts add constraint payouts_known_state
             check (state in ('scheduled', 'sending', 'paid', 'failed', 'cancelled'))"
        );

        DB::statement(
            'alter table payouts add constraint payouts_amount_is_positive
             check (amount_minor > 0)'
        );

        DB::statement(
            "alter table payouts add constraint payouts_paid_has_a_time
             check ((state = 'paid') = (paid_at is not null))"
        );

        DB::statement(
            "alter table payouts add constraint payouts_in_flight_leaves_from_somewhere
             check (state not in ('sending', 'paid') or platform_account_id is not null)"
        );

        TenantPolicy::apply('payouts', ['select', 'insert', 'update']);
    }

    public function down(): void
    {
        Schema::dropIfExists('payouts');
        Schema::dropIfExists('kyc_profiles');
        Schema::dropIfExists('platform_accounts');
    }
};
