<?php

declare(strict_types=1);

use App\Modules\Platform\Domain\Contracts\TenantContext;
use App\Modules\Platform\Domain\Tenancy\Mode;
use App\Modules\Platform\Infrastructure\Eloquent\Tenant;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Tests\Concerns\RebuildsSchemaWithoutTransaction;

/*
 * Connect V5a review (GDPR): a hosztolt onboarding `return_url`-je
 * személyes adatot hordozhat; csak addig marad, amíg a link és az oldal
 * nonce-a használhatja (30 + 60 perc), utána a megőrzési parancs üríti.
 * `RebuildsSchemaWithoutTransaction`: a parancs a tulajdonosi kapcsolaton fut.
 */
uses(RebuildsSchemaWithoutTransaction::class);

beforeEach(function () {
    Http::preventStrayRequests();
    config()->set('ventpay.payments.driver', 'null');
    $this->tenant = Tenant::create(['slug' => 'prune-ho', 'name' => 'Alpha', 'timezone' => 'Europe/Budapest']);
    app(TenantContext::class)->runFor($this->tenant->id, fn () => active_service_client([
        'client_id' => 'vemoa', 'name' => 'Vemoa', 'scopes' => ['merchants.read', 'merchants.write'], 'customer_ref_prefix' => 'vemoa',
    ]), Mode::Test);
    allow_return_origins($this->tenant->id, ['com.vemoa.business://onboarding']);
});

function prune_ho_headers(string $tenantId): array
{
    return ['Authorization' => 'Bearer dev.'.base64_encode((string) json_encode([
        'aud' => 'ventpay', 'azp' => 'vemoa', 'tenant_id' => $tenantId, 'scope' => 'merchants.read merchants.write',
    ])), 'Accept' => 'application/json', 'Idempotency-Key' => 'k-'.Str::random(12)];
}

it('a 90 percnél régebbi hosztolt session return_url-jét üríti, a frissét nem; a próbafutás semmit', function () {
    $merchant = (string) test()->withHeaders(prune_ho_headers($this->tenant->id))->postJson('/v1/merchants', [
        'external_ref' => 'vemoa:salon_1', 'legal_form' => 'company', 'legal_name' => 'Szalon Kft.',
        'display_name' => 'Anna Szalon', 'email' => 'salon@example.test', 'business_category' => 'hair_salon',
        'country' => 'HU', 'currency' => 'HUF',
    ])->assertCreated()->json('data.id');
    $open = fn () => test()->withHeaders(prune_ho_headers($this->tenant->id))->postJson("/v1/merchants/{$merchant}/onboarding-sessions", [
        'mode' => 'hosted', 'components' => ['onboarding'], 'return_url' => 'com.vemoa.business://onboarding/done?m=anna',
    ])->assertCreated();

    $open();
    $this->travel(91)->minutes();
    $open();
    $urls = fn () => app(TenantContext::class)->runFor($this->tenant->id, fn () => DB::table('merchant_onboarding_sessions')->orderBy('created_at')->pluck('return_url')->all(), Mode::Test);

    $this->artisan('ventpay:prune-onboarding-return-urls', ['--dry-run' => true])->assertSuccessful();
    expect($urls()[0])->not->toBeNull();

    $this->artisan('ventpay:prune-onboarding-return-urls')->assertSuccessful();
    expect($urls())->toBe([null, 'com.vemoa.business://onboarding/done?m=anna']);
});
