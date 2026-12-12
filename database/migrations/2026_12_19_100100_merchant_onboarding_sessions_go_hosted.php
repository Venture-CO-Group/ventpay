<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * The hosted onboarding (Connect V5a; ADR 0012 4., 14. (c)): a session is
 * `embedded` (the caller's page holds the component) or `hosted` (ventPay's
 * own `/m/onboarding/{token}` does). A hosted one names where the merchant
 * returns — checked against `tenant_return_urls` when issued and again when
 * opened, and kept only while the page can still use it (GDPR: pruned) — and is used once: `consumed_at` is set by the one request that
 * opens the page. `refreshes` counts the secrets the page has asked for; it
 * also makes each provider idempotency key (`…:hosted:<id>:<n>`).
 *
 * Two new route kinds: the landing token, and the page's refresh nonce. Both
 * are `OpaqueToken`s stored as their hash only.
 */
return new class extends Migration
{
    private const KINDS_BEFORE = ['merchant_payment_link'];

    private const KINDS = ['merchant_payment_link', 'merchant_onboarding', 'merchant_onboarding_refresh'];

    public function up(): void
    {
        Schema::table('merchant_onboarding_sessions', function (Blueprint $table): void {
            $table->string('mode', 16)->default('embedded');
            $table->string('return_url', 2048)->nullable();
            $table->string('locale', 8)->nullable();
            $table->timestampTz('consumed_at')->nullable();
            $table->unsignedInteger('refreshes')->default(0);
        });

        $checks = [
            'mode' => "mode in ('embedded','hosted')",
            // An embedded session never names a return; a hosted one does
            // until its retention ends (`ventpay:prune-onboarding-return-urls`).
            'return_url' => "return_url is null or mode = 'hosted'",
            'consumed' => "consumed_at is null or mode = 'hosted'",
            'refreshes' => 'refreshes >= 0 and (refreshes = 0 or consumed_at is not null)',
            'locale' => "locale is null or locale ~ '^[a-z]{2}\$'",
        ];

        foreach ($checks as $name => $expression) {
            DB::statement("alter table merchant_onboarding_sessions add constraint merchant_onboarding_sessions_{$name}_check check ({$expression})");
        }

        $this->kinds(self::KINDS);
    }

    public function down(): void
    {
        DB::statement("delete from public_link_routes where kind in ('merchant_onboarding','merchant_onboarding_refresh')");
        $this->kinds(self::KINDS_BEFORE);

        foreach (['mode', 'return_url', 'consumed', 'refreshes', 'locale'] as $name) {
            DB::statement("alter table merchant_onboarding_sessions drop constraint if exists merchant_onboarding_sessions_{$name}_check");
        }

        Schema::table('merchant_onboarding_sessions', function (Blueprint $table): void {
            $table->dropColumn(['mode', 'return_url', 'locale', 'consumed_at', 'refreshes']);
        });
    }

    /** @param  list<string>  $kinds */
    private function kinds(array $kinds): void
    {
        $list = implode(',', array_map(fn (string $k): string => "'{$k}'", $kinds));

        DB::statement('alter table public_link_routes drop constraint if exists public_link_routes_kind_check');
        DB::statement("alter table public_link_routes add constraint public_link_routes_kind_check check (kind in ({$list}))");
    }
};
