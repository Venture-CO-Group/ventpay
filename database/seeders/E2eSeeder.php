<?php

declare(strict_types=1);

namespace Database\Seeders;

use App\Modules\Catalog\Domain\Contracts\Catalogue;
use App\Modules\Catalog\Domain\Contracts\Coupons;
use App\Modules\Catalog\Domain\Coupons\CouponDuration;
use App\Modules\Catalog\Domain\Pricing\PricingModel;
use App\Modules\Customers\Domain\Contracts\Customers;
use App\Modules\Ledger\Domain\Contracts\Ledger;
use App\Modules\Ledger\Domain\JournalEntryDraft;
use App\Modules\Ledger\Domain\JournalLineDraft;
use App\Modules\Metering\Domain\Contracts\TokenWallets;
use App\Modules\Platform\Domain\Contracts\TenantContext;
use App\Modules\Platform\Domain\Money\Currency;
use App\Modules\Platform\Domain\Money\Money;
use App\Modules\Platform\Domain\Money\Percentage;
use App\Modules\Platform\Domain\Tenancy\Mode;
use App\Modules\Platform\Infrastructure\Eloquent\Tenant;
use App\Modules\Subscriptions\Domain\Contracts\SaveOffers;
use App\Support\E2e\E2eRoutes;
use Illuminate\Database\Seeder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use RuntimeException;

/**
 * What the browser tests look at: one tenant with something on every one of
 * the eleven admin screens. EXAMPLE DATA — names say so — and only ever
 * written into the `_e2e` database by `ventpay:e2e-prepare`.
 *
 * Through the modules' own write paths where they exist (customers, the
 * catalogue, coupons, token wallets), raw rows where the path is a billing
 * run or a provider round-trip the browser tests are not about — the same
 * split the Pest fixtures make.
 */
final class E2eSeeder extends Seeder
{
    public function run(): void
    {
        // Its own gate, not only the prepare command's: `db:seed --class=` on
        // a real deployment would otherwise create example tenants, a live
        // dunning process and a Stripe account row.
        // Measured, not read from config: a DB_URL would point the writes
        // elsewhere without the config key showing it.
        $database = (string) (DB::selectOne('select current_database() as db')->db ?? '');

        if (! E2eRoutes::shouldRegister((string) app()->environment(), config('ventpay.e2e.enabled')) || ! str_ends_with($database, '_e2e')) {
            throw new RuntimeException('The e2e seeder runs only in testing, with VENTPAY_E2E=true, on a database ending in _e2e.');
        }

        $tenant = Tenant::create(['slug' => 'e2e-alfa', 'name' => 'E2E Alfa Kft. (példa)', 'timezone' => 'Europe/Budapest']);
        Tenant::create(['slug' => 'e2e-beta', 'name' => 'E2E Béta Kft. (példa)', 'timezone' => 'Europe/Budapest']);

        app(TenantContext::class)->runFor($tenant->id, fn () => $this->seedTenant($tenant->id), Mode::Test);
    }

    private function seedTenant(string $tenantId): void
    {
        $huf = new Currency('HUF', 0);
        $now = Carbon::now();

        // The catalogue: a published plan with a price and a feature, a draft behind it.
        $catalogue = app(Catalogue::class);
        $plan = $catalogue->createPlan('e2e-studio', 'pro', 'Pro (példa)');
        $v1 = $catalogue->draftVersion($plan->id);
        $catalogue->addPrice($v1->id, $huf, 'month', PricingModel::Flat, Money::of(11_900, $huf));
        $catalogue->setFeature($v1->id, 'projects', 50);
        $catalogue->publish($v1->id);
        $catalogue->draftVersion($plan->id);

        $couponId = app(Coupons::class)->create('E2E-HUSZ', CouponDuration::Once, percentage: Percentage::fromPercent(20));
        // M7.5: the save offer the hosted cancellation page shows (tests/e2e/cancellation.spec.ts).
        app(SaveOffers::class)->create($couponId, null);

        // A customer, through Customers.
        $customer = app(Customers::class)->create('Példa Ügyfél Kft.', 'pelda@example.test', 'e2e:customer_1');

        $addressId = (string) Str::uuid();
        DB::table('addresses')->insert([
            'id' => $addressId, 'tenant_id' => $tenantId, 'customer_id' => $customer->id,
            'country' => 'HU', 'postal_code' => '1114', 'city' => 'Budapest', 'line1' => 'Példa utca 1.',
            'created_at' => $now, 'updated_at' => $now,
        ]);
        DB::table('customer_billing_profiles')->insert([
            'id' => (string) Str::uuid(), 'tenant_id' => $tenantId, 'customer_id' => $customer->id,
            'currency' => 'HUF', 'billing_address_id' => $addressId, 'created_at' => $now, 'updated_at' => $now,
        ]);

        // A past-due subscription on the published version.
        $subscriptionId = (string) Str::uuid();
        DB::table('subscriptions')->insert([
            'id' => $subscriptionId, 'tenant_id' => $tenantId, 'customer_id' => $customer->id,
            'plan_version_id' => $v1->id, 'state' => 'past_due', 'currency' => 'HUF',
            'billing_interval' => 'month', 'interval_count' => 1, 'anchor_at' => $now->copy()->subDays(3)->subMonth(),
            // The window that closed is said with the one that opened (ClosedWindowWritesTest).
            'previous_period_start' => $now->copy()->subDays(3)->subMonth(),
            'current_period_start' => $now->copy()->subDays(3), 'current_period_end' => $now->copy()->addDays(27),
            'created_at' => $now->copy()->subMonth(), 'updated_at' => $now,
        ]);

        // M7.5: an active subscription of the same customer for the hosted
        // cancellation page (tests/e2e/cancellation.spec.ts) — the past-due
        // one above stays as the dunning screens expect it.
        DB::table('subscriptions')->insert([
            'id' => (string) Str::uuid(), 'tenant_id' => $tenantId, 'customer_id' => $customer->id,
            'plan_version_id' => $v1->id, 'state' => 'active', 'currency' => 'HUF',
            'billing_interval' => 'month', 'interval_count' => 1, 'anchor_at' => $now->copy()->subDays(10),
            // The first window: nothing closed before it (ClosedWindowWritesTest).
            'previous_period_start' => null,
            'current_period_start' => $now->copy()->subDays(10), 'current_period_end' => $now->copy()->addDays(20),
            'created_at' => $now->copy()->subDays(10), 'updated_at' => $now,
        ]);

        // An open, finalised invoice nobody has paid yet.
        $documentId = (string) Str::uuid();
        DB::table('billing_documents')->insert([
            'id' => $documentId, 'tenant_id' => $tenantId, 'subscription_id' => $subscriptionId,
            'customer_id' => $customer->id, 'status' => 'draft', 'currency' => 'HUF',
            'period_start' => $now->copy()->subDays(3), 'period_end' => $now->copy()->addDays(27),
            'created_at' => $now->copy()->subDays(3), 'updated_at' => $now,
        ]);
        DB::table('billing_documents')->where('id', $documentId)->update([
            'status' => 'open', 'finalized_at' => $now->copy()->subDays(3),
            'subtotal_minor' => 9_370, 'tax_minor' => 2_530, 'total_minor' => 11_900,
        ]);

        // Its booking, through the Ledger's own write path: receivable against
        // revenue and output VAT, as the finalisation books it.
        $money = fn (int $minor): Money => Money::of($minor, $huf);
        app(Ledger::class)->post(new JournalEntryDraft('E2E példa: számla véglegesítése', $huf, [
            JournalLineDraft::debit('1200', $money(11_900), $money(11_900)),
            JournalLineDraft::credit('4100', $money(9_370), $money(9_370)),
            JournalLineDraft::credit('2100', $money(2_530), $money(2_530)),
        ]));

        // A payment method and the declined charge that opened the chase.
        $methodId = (string) Str::uuid();
        DB::table('payment_methods')->insert([
            'id' => $methodId, 'tenant_id' => $tenantId, 'customer_id' => $customer->id,
            'gateway_token' => 'pm_e2e_example', 'provider' => 'null', 'brand' => 'visa', 'last_four' => '4242',
            'exp_month' => 10, 'exp_year' => 2027,
            'created_at' => $now, 'updated_at' => $now,
        ]);
        $paymentId = (string) Str::uuid();
        DB::table('payments')->insert([
            'id' => $paymentId, 'tenant_id' => $tenantId, 'billing_document_id' => $documentId,
            'customer_id' => $customer->id, 'payment_method_id' => $methodId, 'state' => 'failed',
            'amount_minor' => 11_900, 'currency' => 'HUF', 'failure_code' => 'insufficient_funds',
            'created_at' => $now->copy()->subDays(2), 'updated_at' => $now->copy()->subDays(2),
        ]);

        // The attempt the payment was, so the detail pages have a row to show.
        DB::table('payment_attempts')->insert([
            'id' => (string) Str::uuid(), 'tenant_id' => $tenantId, 'payment_id' => $paymentId, 'ordinal' => 1,
            'idempotency_key' => 'payment:'.$paymentId.':1', 'off_session' => true, 'state' => 'failed',
            'failure_code' => 'insufficient_funds', 'attempted_at' => $now->copy()->subDays(2),
            'created_at' => $now->copy()->subDays(2), 'updated_at' => $now->copy()->subDays(2),
        ]);

        $processId = (string) Str::uuid();
        DB::table('dunning_processes')->insert([
            'id' => $processId, 'tenant_id' => $tenantId, 'billing_document_id' => $documentId,
            'subscription_id' => $subscriptionId, 'customer_id' => $customer->id, 'state' => 'active',
            'attempts' => 1, 'started_at' => $now->copy()->subDays(2),
            'next_attempt_at' => $now->copy()->addDay()->setTime(8, 0), 'last_failure_code' => 'insufficient_funds',
            'created_at' => $now->copy()->subDays(2), 'updated_at' => $now,
        ]);
        DB::table('dunning_attempts')->insert([
            'id' => (string) Str::uuid(), 'tenant_id' => $tenantId, 'dunning_process_id' => $processId,
            'attempt' => 1, 'scheduled_for' => $now->copy()->subDays(2), 'attempted_at' => $now->copy()->subDays(2),
            'outcome' => 'failed', 'failure_code' => 'insufficient_funds', 'payment_id' => $paymentId,
            'created_at' => $now->copy()->subDays(2), 'updated_at' => $now->copy()->subDays(2),
        ]);

        // Tokens, through the wallet's own path.
        $wallets = app(TokenWallets::class);
        $wallet = $wallets->open($customer->id, 'e2e-tokens');
        $wallets->purchase($wallet->id, 1_000, 'e2e:package_1', $now->copy()->addMonths(2));
        $wallets->consume($wallet->id, 120, 'e2e:signature_1');

        // Connectors.
        DB::table('gateway_accounts')->insert([
            'id' => (string) Str::uuid(), 'tenant_id' => $tenantId, 'provider' => 'stripe',
            'external_account_id' => 'acct_e2e_example', 'livemode' => false, 'credential_source' => 'env',
            'display_name' => 'Példa sandbox', 'created_at' => $now, 'updated_at' => $now,
        ]);
        DB::table('invoicer_accounts')->insert([
            'id' => (string) Str::uuid(), 'tenant_id' => $tenantId, 'provider' => 'null',
            'active' => true, 'display_name' => 'Példa számlázó', 'created_at' => $now, 'updated_at' => $now,
        ]);

        $this->seedWizardFixtures($tenantId, $now);
    }

    /**
     * Two integration-wizard setups (ADR 0003 §2), RAW rows rather than
     * through `IntegrationSetups::start()`/`chooseScopes()`/…, the same split
     * this seeder already makes for the dunning process and the gateway
     * account above: the browser tests are about the LATER screens — the
     * signing-key reveal, and the owner-only completion — not about re-proving
     * a state machine the Pest suite (`IntegrationWizardTest`) already walks
     * end to end. Neither fixture's `webhook_endpoints.url` is ever actually
     * dialled by a browser test: the ONE live click this seeder enables
     * (`RevealStep`'s reveal button) derives the key from
     * `EndpointSecret`/HMAC, entirely in-process — the probe button, the one
     * step that is a real outbound HTTP request, is left untouched here and
     * in every wizard e2e test, by the same `Http::preventStrayRequests`
     * principle the Pest suite is held to.
     */
    private function seedWizardFixtures(string $tenantId, Carbon $now): void
    {
        $this->seedWizardFixture(
            tenantId: $tenantId,
            now: $now,
            prefix: 'e2e-wiz-reveal',
            appName: 'E2E Wizard — Reveal (példa)',
            state: 'endpoint_registered',
            version: 4,
            signingKeyVersion: null,
            signingKeyRevealedAt: null,
            probeOutcome: null,
        );

        $this->seedWizardFixture(
            tenantId: $tenantId,
            now: $now,
            prefix: 'e2e-wiz-complete',
            appName: 'E2E Wizard — Completion (példa)',
            state: 'tested',
            version: 6,
            signingKeyVersion: 1,
            signingKeyRevealedAt: $now->copy()->subMinutes(5),
            probeOutcome: 'passed',
        );
    }

    private function seedWizardFixture(
        string $tenantId,
        Carbon $now,
        string $prefix,
        string $appName,
        string $state,
        int $version,
        ?int $signingKeyVersion,
        ?Carbon $signingKeyRevealedAt,
        ?string $probeOutcome,
    ): void {
        DB::table('service_clients')->insert([
            'id' => (string) Str::uuid(), 'tenant_id' => $tenantId, 'client_id' => $prefix,
            'name' => $appName, 'scopes' => json_encode(['tokens.read']),
            'customer_ref_prefix' => $prefix, 'plan_allow_list' => null,
            'credential_status' => 'pending_ventsso', 'revoked_at' => null,
            'created_at' => $now, 'updated_at' => $now,
        ]);

        $endpointId = (string) Str::uuid();
        DB::table('webhook_endpoints')->insert([
            'id' => $endpointId, 'tenant_id' => $tenantId, 'url' => "https://example.test/e2e/{$prefix}",
            'description' => null, 'event_names' => json_encode(['subscription.changed']),
            'secret_version' => $signingKeyVersion ?? 1, 'active' => true, 'secret_rotated_at' => null,
            'customer_ref_prefix' => $prefix, 'created_at' => $now, 'updated_at' => $now,
        ]);

        DB::table('integration_setups')->insert([
            'id' => (string) Str::uuid(), 'tenant_id' => $tenantId, 'state' => $state, 'version' => $version,
            'app_name' => $appName, 'customer_ref_prefix' => $prefix,
            'scopes' => json_encode(['tokens.read']), 'plan_allow_list' => null,
            'service_client_id' => $prefix, 'webhook_endpoint_id' => $endpointId,
            'event_names' => json_encode(['subscription.changed']),
            'signing_key_version' => $signingKeyVersion, 'signing_key_revealed_at' => $signingKeyRevealedAt,
            'probe_outcome' => $probeOutcome, 'completed_at' => null, 'abandoned_at' => null,
            'abandon_reason' => null, 'created_by' => 'e2e-seed', 'created_at' => $now, 'updated_at' => $now,
        ]);
    }
}
