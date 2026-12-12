<?php

declare(strict_types=1);

use App\Modules\Customers\Domain\Contracts\Customers;
use App\Modules\Platform\Domain\Contracts\TenantContext;
use App\Modules\Platform\Domain\Tenancy\Mode;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/*
 * Shared by the Connect V4b API tests (refunds, saved cards): a merchant made
 * through /v1, a guest's card saved there with a mandate, an off-session
 * charge on it.
 */

const MR_SCOPES = 'merchants.read merchants.write merchant_payments.read merchant_payments.write merchant_refunds.write';

function mr_headers(string $client = 'vemoa', ?string $tenant = null, string $scope = MR_SCOPES): array
{
    return ['Authorization' => 'Bearer dev.'.base64_encode((string) json_encode([
        'aud' => 'ventpay', 'azp' => $client, 'tenant_id' => $tenant ?? test()->tenant->id, 'scope' => $scope,
    ])), 'Accept' => 'application/json'];
}

function mr_as_tenant(callable $read, ?string $tenant = null): mixed
{
    $context = app(TenantContext::class);
    $context->bind($tenant ?? test()->tenant->id, Mode::Test);

    try {
        return $read();
    } finally {
        $context->forget();
    }
}

function mr_merchant(string $ref, string $client = 'vemoa', ?string $tenant = null): string
{
    $id = (string) test()->withHeaders(mr_headers($client, $tenant) + ['Idempotency-Key' => 'm-'.Str::random(12)])
        ->postJson('/v1/merchants', [
            'external_ref' => $ref, 'legal_form' => 'company', 'legal_name' => 'Szalon Kft.',
            'display_name' => 'Anna Szalon', 'email' => 'salon@example.test', 'business_category' => 'hair_salon',
            'country' => 'HU', 'currency' => 'HUF',
        ])->assertCreated()->json('data.id');

    mr_as_tenant(fn () => DB::table('merchants')->where('id', $id)->update(['status' => 'active', 'charges_enabled' => true]), $tenant);

    return $id;
}

function mr_saved_card(string $merchant, string $customerRef, ?string $tenant = null): string
{
    return mr_as_tenant(function () use ($merchant, $customerRef, $tenant) {
        $customers = app(Customers::class);
        $customer = $customers->findByExternalRef($customerRef) ?? $customers->create($customerRef, null, $customerRef);
        $now = Carbon::now();
        $tenantId = $tenant ?? test()->tenant->id;

        DB::table('merchant_customers')->where('merchant_id', $merchant)->where('customer_id', $customer->id)->exists() || DB::table('merchant_customers')->insert([
            'id' => (string) Str::uuid(), 'tenant_id' => $tenantId, 'livemode' => false, 'merchant_id' => $merchant,
            'customer_id' => $customer->id, 'provider_reference' => 'null_cus_'.Str::random(10), 'created_at' => $now, 'updated_at' => $now,
        ]);
        $mandate = (string) Str::uuid();
        DB::table('merchant_mandates')->insert([
            'id' => $mandate, 'tenant_id' => $tenantId, 'livemode' => false, 'merchant_id' => $merchant, 'customer_id' => $customer->id,
            'text_version' => 'v1', 'text' => 'A szalon terhelheti.', 'purposes' => json_encode(['balance']),
            'max_amount_minor' => 100000, 'currency' => 'HUF', 'accepted_at' => $now, 'created_at' => $now, 'updated_at' => $now,
            // The money-rail tests charge one card several times a day; the
            // daily limit itself is MerchantOffSessionApiTest's (#161).
            'max_charges_per_day' => 10,
        ]);
        $card = (string) Str::uuid();
        DB::table('merchant_payment_methods')->insert([
            'id' => $card, 'tenant_id' => $tenantId, 'livemode' => false, 'merchant_id' => $merchant, 'customer_id' => $customer->id,
            'mandate_id' => $mandate, 'scope' => 'merchant', 'type' => 'card', 'brand' => 'visa', 'last4' => '4242',
            'exp_month' => 12, 'exp_year' => 2030, 'provider_reference' => 'null_pm_'.Str::random(10), 'created_at' => $now, 'updated_at' => $now,
        ]);

        return $card;
    }, $tenant);
}

function mr_charge(string $merchant, string $card, int $amount, string $client = 'vemoa', string $customerRef = 'vemoa:guest_1', ?string $tenant = null): string
{
    return (string) test()->withHeaders(mr_headers($client, $tenant) + ['Idempotency-Key' => 'c-'.Str::random(12)])
        ->postJson('/v1/merchant-payments', [
            'merchant' => $merchant, 'customer_ref' => $customerRef, 'purpose' => 'balance',
            'amount' => ['amount_minor' => $amount, 'currency' => 'HUF'], 'off_session' => true, 'payment_method' => $card,
            'success_url' => 'https://vemoa.test/ok', 'cancel_url' => 'https://vemoa.test/no',
        ])->assertCreated()->assertJsonPath('data.status', 'succeeded')->json('data.id');
}

function mr_refund(string $payment, array $body = [], string $client = 'vemoa', ?string $key = null, string $scope = MR_SCOPES)
{
    return test()->withHeaders(mr_headers($client, scope: $scope) + ['Idempotency-Key' => $key ?? 'r-'.Str::random(12)])
        ->postJson("/v1/merchant-payments/{$payment}/refunds", $body);
}

/**
 * @return array{refunds: int, audits: int, outbox: int, refunded: int}
 */
function mr_counts(): array
{
    return mr_as_tenant(fn () => [
        'refunds' => DB::table('merchant_refunds')->count(),
        'audits' => DB::table('audit_logs')->count(),
        'outbox' => DB::table('outbox_events')->count(),
        'refunded' => (int) DB::table('merchant_payments')->where('id', test()->payment)->value('amount_refunded_minor'),
    ]);
}
