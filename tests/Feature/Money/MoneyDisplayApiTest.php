<?php

declare(strict_types=1);

use App\Modules\Catalog\Domain\Contracts\TokenPackages;
use App\Modules\Platform\Domain\Contracts\TenantContext;
use App\Modules\Platform\Domain\Money\Currency;
use App\Modules\Platform\Domain\Money\Money;
use App\Modules\Platform\Domain\Tenancy\Mode;
use App\Modules\Platform\Infrastructure\Eloquent\Tenant;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Tests\Concerns\RefreshesSchema;

uses(RefreshesSchema::class);

/**
 * HUMAN-QUEUE #98 (owner decision, 2026-10-01): every Money object in a /v1
 * response gains `display`, additively — in the REQUEST's own language
 * (`Accept-Language`, the same pattern #86 chose for wording).
 *
 * This file proves the WIRING end to end, through the HTTP boundary: the
 * table of every locale × currency combination the formatter itself produces
 * is `tests/Unit/Money/MoneyDisplayTest.php`'s job, not this one's.
 */
beforeEach(function () {
    $this->context = app(TenantContext::class);
    $this->alpha = Tenant::create(['slug' => 'alpha', 'name' => 'Alpha Kft.', 'timezone' => 'Europe/Budapest']);

    $this->context->bind($this->alpha->id, Mode::Test);
    active_service_client([
        'client_id' => 'admin',
        'name' => 'Admin console',
        'scopes' => ['catalog.read', 'catalog.write', 'tokens.read'],
    ]);
    $this->context->forget();
});

function money_display_token(string $tenantId): string
{
    return 'dev.'.base64_encode((string) json_encode([
        'aud' => 'ventpay',
        'azp' => 'admin',
        'tenant_id' => $tenantId,
        'scope' => 'catalog.read catalog.write tokens.read',
    ]));
}

/**
 * @param  array<string, mixed>  $payload
 * @param  array<string, string>  $headers
 */
function money_display_post(string $uri, array $payload, string $tenantId, array $headers = []): TestResponse
{
    return test()->withHeaders(array_merge([
        'Authorization' => 'Bearer '.money_display_token($tenantId),
        'Idempotency-Key' => (string) Str::uuid(),
    ], $headers))->postJson($uri, $payload);
}

/**
 * @return array{planId: string, versionId: string}
 */
function money_display_plan_version(string $tenantId): array
{
    $plan = money_display_post('/v1/catalog/plans', [
        'product_key' => 'ventstudio', 'plan_key' => 'pro', 'name' => 'Pro',
    ], $tenantId)->json('data.id');

    $version = money_display_post("/v1/catalog/plans/{$plan}/versions", [], $tenantId)->json('data.id');

    return ['planId' => $plan, 'versionId' => $version];
}

it('egy ár display mezőt kap, a kérés nyelvén — alapértelmezésben angolul', function () {
    $version = money_display_plan_version($this->alpha->id)['versionId'];

    $response = money_display_post("/v1/catalog/plan-versions/{$version}/prices", [
        'currency' => 'HUF',
        'interval' => 'month',
        'model' => 'flat',
        'amount_minor' => 3_218_400,
    ], $this->alpha->id);

    $response->assertCreated()
        ->assertJsonPath('data.amount.amount_minor', 3_218_400)
        ->assertJsonPath('data.amount.currency', 'HUF')
        ->assertJsonPath('data.amount.display', "HUF\u{00A0}3,218,400");
});

it('Accept-Language: hu-ra magyar tagolást és "Ft" alakot ad, a raw mezőket érintetlenül', function () {
    $version = money_display_plan_version($this->alpha->id)['versionId'];

    $response = money_display_post("/v1/catalog/plan-versions/{$version}/prices", [
        'currency' => 'HUF',
        'interval' => 'month',
        'model' => 'flat',
        'amount_minor' => 3_218_400,
    ], $this->alpha->id, ['Accept-Language' => 'hu']);

    $response->assertCreated()
        ->assertJsonPath('data.amount.amount_minor', 3_218_400)
        ->assertJsonPath('data.amount.currency', 'HUF')
        ->assertJsonPath('data.amount.display', "3\u{00A0}218\u{00A0}400\u{00A0}Ft");
});

it('a sávos ár nélküli (null) összeg display nélkül, null marad — nincs kitalált nyelv null pénzre', function () {
    $version = money_display_plan_version($this->alpha->id)['versionId'];

    $response = money_display_post("/v1/catalog/plan-versions/{$version}/prices", [
        'currency' => 'HUF',
        'interval' => 'month',
        'model' => 'tiered_graduated',
        'tiers' => [
            ['up_to' => 10, 'unit_amount_minor' => 100],
            ['up_to' => null, 'unit_amount_minor' => 80],
        ],
    ], $this->alpha->id);

    $response->assertCreated()->assertJsonPath('data.amount', null);
});

it('a vevői token-csomag lista ár-alakja is lokalizált display-t kap', function () {
    $this->context->bind($this->alpha->id, Mode::Test);
    $packages = app(TokenPackages::class);
    $package = $packages->publish($packages->create(
        'ventsign', 'signatures-100', '100 aláírás', 100, 365, 'standard',
        Money::of(50_000, new Currency('HUF', 0)),
    )->id);
    $this->context->forget();

    $response = test()->withHeaders([
        'Authorization' => 'Bearer '.money_display_token($this->alpha->id),
        'Accept-Language' => 'de',
    ])->getJson('/v1/token-packages');

    $response->assertOk()
        ->assertJsonPath('data.0.id', $package->id)
        ->assertJsonPath('data.0.price.amount_minor', 50_000)
        ->assertJsonPath('data.0.price.display', "50.000\u{00A0}HUF");
});
