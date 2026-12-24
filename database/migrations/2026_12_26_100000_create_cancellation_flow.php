<?php

declare(strict_types=1);

use App\Support\Database\ModePolicy;
use App\Support\Database\TenantPolicy;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/*
 * M7.5 (ADR 0009): the cancellation flow with a save offer.
 *
 * `save_offers` is the tenant's configuration — shared by both worlds, as the
 * catalogue and the coupon it names are. One row names one coupon and one
 * plan, or every plan (`plan_id` null); at most one active row per plan and
 * one tenant-wide, held by a partial unique index. (The ADR sketched a
 * `plan_ids jsonb`; a column per row keeps the "at most one active per plan"
 * rule in the database, where a list could not.)
 *
 * `cancellation_requests` is per world. One row per cancellation through
 * /v1, and one per hosted session — opened when the session is issued, closed
 * by the customer's one submit (`outcome`). A session that expires unanswered
 * is read as `abandoned`; nothing writes it. The customer's own words are not
 * here: `reason_ref` names a `reasons` row (730 days, pruned), never the text.
 *
 * Expand-only: two new tables and one more kind in the token-route check.
 */
return new class extends Migration
{
    private const REASONS = ['too_expensive', 'not_using', 'missing_features', 'switching_service', 'technical_issues', 'temporary_pause', 'other'];

    private const KINDS_BEFORE = ['merchant_payment_link', 'merchant_onboarding', 'merchant_onboarding_refresh'];

    public function up(): void
    {
        Schema::create('save_offers', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignUuid('tenant_id')->constrained('tenants')->cascadeOnDelete();
            $table->foreignUuid('coupon_id')->constrained('coupons');
            $table->foreignUuid('plan_id')->nullable()->constrained('plans');
            $table->boolean('active')->default(true);
            $table->timestampsTz();

            $table->index(['tenant_id', 'active']);
        });

        DB::statement("create unique index save_offers_one_active_per_plan on save_offers
            (tenant_id, coalesce(plan_id, '00000000-0000-0000-0000-000000000000'::uuid)) where active");

        Schema::create('cancellation_requests', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignUuid('tenant_id')->constrained('tenants')->cascadeOnDelete();
            $table->boolean('livemode');
            $table->uuid('subscription_id');
            // The plan at the time, for the statistics — no join across modules.
            $table->uuid('plan_id');
            $table->string('channel', 16);
            $table->string('reason_code', 32)->nullable();
            $table->uuid('reason_ref')->nullable();
            // The offer the customer was shown (hosted) or took (api); null: none.
            $table->uuid('save_offer_id')->nullable();
            $table->string('outcome', 16)->nullable();
            $table->string('cancel_mode', 16)->nullable();
            // Hosted only: where "back" leads, the page's language, its life.
            $table->string('return_url', 2048)->nullable();
            $table->string('locale', 8)->nullable();
            $table->timestampTz('expires_at')->nullable();
            $table->timestampTz('revoked_at')->nullable();
            // The caller's Idempotency-Key for a session, hashed with the
            // caller: a retry finds this session, never a second token.
            $table->char('request_key', 64)->nullable();
            $table->char('request_hash', 64)->nullable();
            $table->timestampTz('completed_at')->nullable();
            $table->timestampsTz();

            $table->unique(['tenant_id', 'livemode', 'id']);
            $table->unique(['tenant_id', 'livemode', 'request_key']);
            $table->index(['tenant_id', 'livemode', 'subscription_id']);
            $table->index(['tenant_id', 'livemode', 'created_at']);
        });

        // ADR 0009: an offer is accepted at most once per subscription.
        DB::statement("create unique index cancellation_requests_one_accepted_offer on cancellation_requests
            (tenant_id, livemode, subscription_id) where outcome = 'offer_accepted'");

        // The subscription's own world is the row's: both are written under the
        // same bound mode (`ModePolicy`), and `subscriptions` has no
        // (tenant, livemode, id) key to point at.
        DB::statement('alter table cancellation_requests add constraint cancellation_requests_subscription_fk
            foreign key (tenant_id, subscription_id) references subscriptions (tenant_id, id) on delete cascade');
        DB::statement('alter table cancellation_requests add constraint cancellation_requests_save_offer_fk
            foreign key (save_offer_id) references save_offers (id)');

        $reasons = implode(',', array_map(fn (string $r): string => "'{$r}'", self::REASONS));
        $checks = [
            'channel' => "channel in ('api','hosted','admin')",
            'reason_code' => "reason_code is null or reason_code in ({$reasons})",
            'outcome' => "outcome is null or outcome in ('cancelled','offer_accepted','abandoned')",
            'cancel_mode' => "cancel_mode is null or cancel_mode in ('at_period_end','immediate')",
            // A cancelled outcome says how; an accepted offer names it.
            'cancelled' => "(outcome = 'cancelled') = (cancel_mode is not null)",
            'accepted' => "outcome is distinct from 'offer_accepted' or save_offer_id is not null",
            'completed' => '(outcome is null) = (completed_at is null)',
            // Only a hosted session has a life, and only it starts open.
            'hosted' => "(channel = 'hosted') = (expires_at is not null) and (channel = 'hosted' or outcome is not null)",
            'return_url' => "return_url is null or return_url like 'https://%'",
            'request_key' => "request_key is null or request_key ~ '^[0-9a-f]{64}\$'",
        ];

        foreach ($checks as $name => $expression) {
            DB::statement("alter table cancellation_requests add constraint cancellation_requests_{$name}_check check ({$expression})");
        }

        TenantPolicy::apply('save_offers', ['select', 'insert', 'update']);
        TenantPolicy::apply('cancellation_requests', ['select', 'insert', 'update']);
        ModePolicy::apply('cancellation_requests');

        $this->kinds([...self::KINDS_BEFORE, 'cancellation']);
    }

    public function down(): void
    {
        DB::statement("delete from public_link_routes where kind = 'cancellation'");
        $this->kinds(self::KINDS_BEFORE);
        Schema::dropIfExists('cancellation_requests');
        Schema::dropIfExists('save_offers');
    }

    /** @param  list<string>  $kinds */
    private function kinds(array $kinds): void
    {
        $list = implode(',', array_map(fn (string $k): string => "'{$k}'", $kinds));

        DB::statement('alter table public_link_routes drop constraint if exists public_link_routes_kind_check');
        DB::statement("alter table public_link_routes add constraint public_link_routes_kind_check check (kind in ({$list}))");
    }
};
