<?php

declare(strict_types=1);

use App\Modules\Invoicing\Infrastructure\MerchantSecretBinding;
use App\Modules\Invoicing\Infrastructure\MerchantSecretBox;
use App\Modules\Platform\Domain\Contracts\TenantContext;
use App\Modules\Platform\Domain\Tenancy\Mode;
use App\Modules\Platform\Infrastructure\Eloquent\Tenant;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Tests\Concerns\RefreshesSchema;

uses(RefreshesSchema::class);

/*
 * HUMAN-QUEUE #155 (a), ADR 0012 14. (f): kulcsrotáció. A régi kulcs a
 * PREVIOUS_KEYS-ben olvasható marad; a parancs minden bérlőn és világon a
 * jelenlegire zár újra, és a kms megjöttekor ugyanez viszi át.
 */

function rot_key(): string
{
    return 'base64:'.base64_encode(random_bytes(32));
}

function rot_setup_merchant(string $tenantId, string $ref): string
{
    return (string) test()->withHeaders(['Authorization' => 'Bearer dev.'.base64_encode((string) json_encode([
        'aud' => 'ventpay', 'azp' => 'vemoa', 'tenant_id' => $tenantId, 'scope' => 'merchants.write merchants.invoicer.write',
    ])), 'Accept' => 'application/json', 'Idempotency-Key' => 'rot-'.Str::random(10)])->postJson('/v1/merchants', [
        'external_ref' => $ref, 'legal_form' => 'sole_proprietor', 'legal_name' => 'Kiss Anna e.v.', 'display_name' => 'Anna',
        'email' => 'anna@example.test', 'business_category' => 'hair_salon', 'country' => 'HU', 'currency' => 'HUF',
    ])->assertCreated()->json('data.id');
}

/**
 * The old rotation serves the rows still in the Encrypter's form (ADR 0014: one release). A write now goes to the
 * KMS, so the row is put back into the old form, as the previous release wrote it.
 */
function rot_put(string $tenantId, string $merchantId, string $agentKey): void
{
    rot_put_to_kms($tenantId, $merchantId, $agentKey);

    $context = app(TenantContext::class);
    $context->bind($tenantId, Mode::Test);
    $box = MerchantSecretBox::fromConfig();
    DB::table('merchant_invoicer_accounts')->where('merchant_id', $merchantId)->update([
        'key_sealed' => null, 'key_kid' => null,
        'key_ciphertext' => $box->seal(MerchantSecretBinding::agentKey($tenantId, false, $merchantId), $agentKey),
        'key_id' => $box->keyId(),
    ]);
    $context->forget();
}

function rot_put_to_kms(string $tenantId, string $merchantId, string $agentKey): void
{
    test()->withHeaders(['Authorization' => 'Bearer dev.'.base64_encode((string) json_encode([
        'aud' => 'ventpay', 'azp' => 'vemoa', 'tenant_id' => $tenantId, 'scope' => 'merchants.write merchants.invoicer.write',
    ])), 'Accept' => 'application/json', 'Idempotency-Key' => 'rot-'.Str::random(10)])->putJson("/v1/merchants/{$merchantId}/invoicer", [
        'api_key' => $agentKey,
        'settings' => ['language' => 'hu', 'send_email' => false],
        'tax_profile' => ['vat_status' => 'subject_exempt'],
    ])->assertOk();
}

beforeEach(function () {
    Http::preventStrayRequests();
    // M7.8b (ADR 0014): a merchant's agent key is sealed by the KMS; the double stands in for the ring.
    bind_in_memory_sealer();
    config()->set('ventpay.payments.driver', 'null');
    config()->set('ventpay.invoicing.merchant.driver', 'null');

    $this->context = app(TenantContext::class);
    $this->tenants = [];

    foreach (['rot-a', 'rot-b'] as $slug) {
        $tenant = Tenant::create(['slug' => $slug, 'name' => $slug, 'timezone' => 'Europe/Budapest']);
        $this->context->bind($tenant->id, Mode::Test);
        active_service_client(['client_id' => 'vemoa', 'name' => 'Vemoa', 'scopes' => ['merchants.write', 'merchants.invoicer.write'], 'customer_ref_prefix' => 'vemoa']);
        $this->context->forget();
        $this->tenants[] = $tenant->id;
    }
});

it('a régi kulccsal zárt kulcsokat minden bérlőn a jelenlegire zárja újra; a második futás már nem talál semmit', function () {
    $old = rot_key();
    config()->set('ventpay.invoicing.merchant.secrets_key', $old);

    $merchants = [];
    foreach ($this->tenants as $i => $tenantId) {
        $merchants[$tenantId] = rot_setup_merchant($tenantId, "vemoa:salon_{$i}");
        rot_put($tenantId, $merchants[$tenantId], "agentkulcs-{$i}-0123456789abcdef");
    }

    $new = rot_key();
    config()->set('ventpay.invoicing.merchant.secrets_key', $new);
    config()->set('ventpay.invoicing.merchant.previous_secrets_keys', $old);

    $this->artisan('ventpay:rotate-merchant-secrets')
        ->expectsOutputToContain('2 resealed, 0 unreadable')
        ->assertSuccessful();

    // Without the old key now: every key still opens — the test answers.
    config()->set('ventpay.invoicing.merchant.previous_secrets_keys', '');
    foreach ($merchants as $tenantId => $merchantId) {
        test()->withHeaders(['Authorization' => 'Bearer dev.'.base64_encode((string) json_encode([
            'aud' => 'ventpay', 'azp' => 'vemoa', 'tenant_id' => $tenantId, 'scope' => 'merchants.invoicer.write',
        ])), 'Accept' => 'application/json', 'Idempotency-Key' => 'rot-t-'.Str::random(8)])
            ->postJson("/v1/merchants/{$merchantId}/invoicer/test")->assertOk()
            ->assertJsonPath('data.status', 'verified');
    }

    $this->artisan('ventpay:rotate-merchant-secrets')
        ->expectsOutputToContain('0 resealed, 0 unreadable')
        ->assertSuccessful();

    $this->context->bind($this->tenants[0], Mode::Test);
    expect(DB::table('audit_logs')->where('action', 'merchant_invoicer.key_resealed')->count())->toBe(1)
        ->and(json_encode(DB::table('audit_logs')->get()))->not->toContain('agentkulcs');
});

it('egy olvashatatlan kulcsot nem töröl és nem ír felül — a futás bukik, a kulcs a kimenetben nincs', function () {
    $old = rot_key();
    config()->set('ventpay.invoicing.merchant.secrets_key', $old);
    $merchant = rot_setup_merchant($this->tenants[0], 'vemoa:salon_x');
    rot_put($this->tenants[0], $merchant, 'agentkulcs-x-0123456789abcdef');

    // The old key is NOT among the previous ones: nothing can open it.
    config()->set('ventpay.invoicing.merchant.secrets_key', rot_key());

    $this->context->bind($this->tenants[0], Mode::Test);
    $before = DB::table('merchant_invoicer_accounts')->where('merchant_id', $merchant)->value('key_ciphertext');
    $this->context->forget();

    $this->artisan('ventpay:rotate-merchant-secrets')
        ->expectsOutputToContain('0 resealed, 1 unreadable')
        ->expectsOutputToContain($merchant)
        ->doesntExpectOutputToContain('agentkulcs')
        ->assertFailed();

    $this->context->bind($this->tenants[0], Mode::Test);
    expect(DB::table('merchant_invoicer_accounts')->where('merchant_id', $merchant)->value('key_ciphertext'))->toBe($before);
});

it('titkosító kulcs nélkül nem fut', function () {
    config()->set('ventpay.invoicing.merchant.secrets_key', '');

    $this->artisan('ventpay:rotate-merchant-secrets')->assertFailed();
});

it('a kulcsállapot kulcsazonosítónként számol: jelenlegi, korábbi, ismeretlen — titok nélkül', function () {
    $old = rot_key();
    $gone = rot_key();
    $current = rot_key();

    config()->set('ventpay.invoicing.merchant.secrets_key', $old);
    $a = rot_setup_merchant($this->tenants[0], 'vemoa:salon_a');
    rot_put($this->tenants[0], $a, 'agentkulcs-a-0123456789abcdef');

    config()->set('ventpay.invoicing.merchant.secrets_key', $gone);
    $b = rot_setup_merchant($this->tenants[1], 'vemoa:salon_b');
    rot_put($this->tenants[1], $b, 'agentkulcs-b-0123456789abcdef');

    config()->set('ventpay.invoicing.merchant.secrets_key', $current);
    $c = rot_setup_merchant($this->tenants[1], 'vemoa:salon_c');
    rot_put($this->tenants[1], $c, 'agentkulcs-c-0123456789abcdef');

    config()->set('ventpay.invoicing.merchant.previous_secrets_keys', $old);

    $this->artisan('ventpay:merchant-secrets-status')
        ->expectsOutputToContain('current_rows=1 previous_rows=1 unknown_rows=1')
        ->doesntExpectOutputToContain('agentkulcs')
        ->doesntExpectOutputToContain(substr($old, 7, 16))
        ->assertSuccessful();

    // verify-deployment: a row on a key that is neither current nor previous stops it.
    config()->set('ventpay.webhooks.signing_secret', 'ventpay-test-platform-signing-secret-0001');
    config()->set('ventpay.metering.reference_key_id', 'v1');
    config()->set('ventpay.metering.reference_keys', ['v1' => 'ventpay-testing-usage-digest-key-000']);
    $this->artisan('ventpay:verify-deployment')
        ->expectsOutputToContain('1 merchant invoicer key(s) are sealed under a key that is neither current nor previous')
        ->assertFailed();
});
