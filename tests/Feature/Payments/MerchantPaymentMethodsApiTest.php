<?php

declare(strict_types=1);

use App\Modules\Payments\Domain\Gateway\GatewayCallFailed;
use App\Modules\Payments\Infrastructure\NullGateway;
use App\Modules\Platform\Domain\Contracts\TenantContext;
use App\Modules\Platform\Domain\Tenancy\Mode;
use App\Modules\Platform\Infrastructure\Eloquent\Tenant;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Tests\Concerns\RefreshesSchema;
use Tests\Doubles\ScriptedGateway;

require_once __DIR__.'/../../Support/merchant_money.php';

uses(RefreshesSchema::class);

/*
 * Connect V4b (ADR 0012 12.3, 14.): a guest's cards saved at a merchant.
 * A lista csak a terhelhető kártyákat mutatja, szolgáltatói azonosító
 * nélkül; a törlés ITT vonja vissza a mandátumot előbb — így semmi nem
 * terheli többé —, aztán választja le a szolgáltatónál, a kártya saját
 * kulcsával. Más app vagy bérlő merchantja, ügyfele vagy kártyája 404.
 */

beforeEach(function () {
    Http::preventStrayRequests();
    config()->set('ventpay.payments.driver', 'null');

    $this->context = app(TenantContext::class);
    $this->tenant = Tenant::create(['slug' => 'pm-alpha', 'name' => 'Alpha', 'timezone' => 'Europe/Budapest']);
    $this->beta = Tenant::create(['slug' => 'pm-beta', 'name' => 'Beta', 'timezone' => 'Europe/Budapest']);
    allow_return_origins($this->tenant->id); // V5a
    allow_return_origins($this->beta->id); // V5a

    $scopes = explode(' ', MR_SCOPES);
    $this->context->bind($this->beta->id, Mode::Test);
    active_service_client(['client_id' => 'vemoa', 'name' => 'Vemoa', 'scopes' => $scopes, 'customer_ref_prefix' => 'vemoa']);
    $this->context->bind($this->tenant->id, Mode::Test);
    active_service_client(['client_id' => 'vemoa', 'name' => 'Vemoa', 'scopes' => $scopes, 'customer_ref_prefix' => 'vemoa']);
    active_service_client(['client_id' => 'other', 'name' => 'Other', 'scopes' => $scopes, 'customer_ref_prefix' => 'other']);
    $this->context->forget();

    $this->gateway = new ScriptedGateway(app(NullGateway::class));
    app()->instance(NullGateway::class, $this->gateway);

    $this->merchant = mr_merchant('vemoa:salon_1');
    $this->card = mr_saved_card($this->merchant, 'vemoa:guest_1');
    $this->guest = mr_as_tenant(fn () => (string) DB::table('merchant_payment_methods')->where('id', $this->card)->value('customer_id'));
});

function pm_url(?string $merchant = null, ?string $customer = null, ?string $card = null): string
{
    $base = '/v1/merchants/'.($merchant ?? test()->merchant).'/customers/'.($customer ?? test()->guest).'/payment-methods';

    return $card === null ? $base : "{$base}/{$card}";
}

function pm_delete(string $url, string $client = 'vemoa', ?string $tenant = null)
{
    return test()->withHeaders(mr_headers($client, $tenant) + ['Idempotency-Key' => 'd-'.Str::random(12)])->deleteJson($url);
}

it('a lista a terhelhető kártyákat mutatja, szolgáltatói azonosító nélkül', function () {
    $response = test()->withHeaders(mr_headers())->getJson(pm_url())->assertOk()
        ->assertJsonCount(1, 'data')
        ->assertJsonPath('data.0.id', $this->card)
        ->assertJsonPath('data.0.type', 'card')
        ->assertJsonPath('data.0.brand', 'visa')
        ->assertJsonPath('data.0.last4', '4242')
        ->assertJsonPath('data.0.exp_month', 12)
        ->assertJsonPath('data.0.scope', 'merchant');

    expect(psp_leaks((string) $response->getContent()))->toBe([])
        ->and((string) $response->getContent())->not->toContain('null_pm_');
});

it('a leválasztott kártya és a visszavont mandátumú kártya nincs a listán', function () {
    $second = mr_saved_card($this->merchant, 'vemoa:guest_1');
    mr_as_tenant(fn () => DB::table('merchant_mandates')
        ->where('id', DB::table('merchant_payment_methods')->where('id', $second)->value('mandate_id'))
        ->update(['revoked_at' => now()]));

    test()->withHeaders(mr_headers())->getJson(pm_url())->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.id', $this->card);

    pm_delete(pm_url(card: $this->card))->assertNoContent();

    test()->withHeaders(mr_headers())->getJson(pm_url())->assertOk()->assertJsonCount(0, 'data');
});

it('a törlés itt vonja vissza a mandátumot, aztán a kártya saját kulcsával választja le a szolgáltatónál; auditált', function () {
    pm_delete(pm_url(card: $this->card))->assertNoContent();

    $row = mr_as_tenant(fn () => DB::table('merchant_payment_methods')->where('id', $this->card)->first());
    $mandate = mr_as_tenant(fn () => DB::table('merchant_mandates')->where('id', $row->mandate_id)->first());

    expect($row->detached_at)->not->toBeNull()
        ->and($mandate->revoked_at)->not->toBeNull()
        ->and(array_map(fn (array $call) => array_slice($call, 1), $this->gateway->detached))->toBe([[$row->provider_reference, "merchant-payment-method:{$this->card}:detach"]])
        ->and(mr_as_tenant(fn () => DB::table('audit_logs')->where('action', 'merchant_payment_method.detached')->where('resource_id', $this->card)->count()))->toBe(1);

    // The card is gone for charging too.
    test()->withHeaders(mr_headers() + ['Idempotency-Key' => 'after'])->postJson('/v1/merchant-payments', [
        'merchant' => $this->merchant, 'customer_ref' => 'vemoa:guest_1', 'purpose' => 'balance',
        'amount' => ['amount_minor' => 1000, 'currency' => 'HUF'], 'off_session' => true, 'payment_method' => $this->card,
        'success_url' => 'https://vemoa.test/ok', 'cancel_url' => 'https://vemoa.test/no',
    ])->assertStatus(422)->assertJsonPath('type', 'https://ventpay.app/problems/unknown-reference');
});

it('a szolgáltatói leválasztás hibája után is törölt marad itt — terhelni úgysem lehet —, és a hiba naplózott, nem nyelt el', function () {
    $this->gateway->onDetach = fn () => throw GatewayCallFailed::unanswered('detach a saved card');

    pm_delete(pm_url(card: $this->card))->assertNoContent();

    expect(mr_as_tenant(fn () => DB::table('merchant_payment_methods')->where('id', $this->card)->value('detached_at')))->not->toBeNull();
});

it('másodszori törlés 404 — nincs ilyen terhelhető kártya', function () {
    pm_delete(pm_url(card: $this->card))->assertNoContent();
    pm_delete(pm_url(card: $this->card))->assertNotFound();
    expect($this->gateway->detached)->toHaveCount(1);
});

it('más app merchantja, más ügyfél, más bérlő vagy nem létező: 404, és semmi nem íródik', function () {
    $others = mr_merchant('other:salon_1', 'other');
    $otherCard = mr_saved_card($others, 'other:guest_1');
    $otherGuest = mr_as_tenant(fn () => (string) DB::table('merchant_payment_methods')->where('id', $otherCard)->value('customer_id'));
    $audits = mr_as_tenant(fn () => DB::table('audit_logs')->count());

    foreach ([
        pm_url(merchant: $others),
        pm_url(customer: $otherGuest),
        pm_url(merchant: (string) Str::uuid()),
        pm_url(customer: 'not-a-uuid'),
    ] as $url) {
        test()->withHeaders(mr_headers())->getJson($url)->assertNotFound();
        pm_delete("{$url}/{$this->card}")->assertNotFound();
    }

    pm_delete(pm_url(card: $otherCard))->assertNotFound();
    pm_delete(pm_url(card: (string) Str::uuid()))->assertNotFound();
    test()->withHeaders(mr_headers(tenant: $this->beta->id))->getJson(pm_url())->assertNotFound();

    expect(mr_as_tenant(fn () => DB::table('merchant_payment_methods')->whereNotNull('detached_at')->count()))->toBe(0)
        ->and(mr_as_tenant(fn () => DB::table('audit_logs')->count()))->toBe($audits)
        ->and($this->gateway->detached)->toBe([]);
});

it('a törléshez merchant_payments.write és Idempotency-Key kell', function () {
    test()->withHeaders(mr_headers(scope: 'merchant_payments.read'))->deleteJson(pm_url(card: $this->card))->assertStatus(403);
    test()->flushHeaders()->withHeaders(mr_headers())->deleteJson(pm_url(card: $this->card))->assertStatus(400);
});
