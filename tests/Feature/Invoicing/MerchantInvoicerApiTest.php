<?php

declare(strict_types=1);

use App\Modules\Invoicing\Domain\Contracts\MerchantInvoicerProbe;
use App\Modules\Invoicing\Domain\Contracts\MerchantInvoicers;
use App\Modules\Invoicing\Domain\MerchantInvoicer\MerchantInvoicerSettings;
use App\Modules\Invoicing\Domain\MerchantInvoicer\MerchantVatStatus;
use App\Modules\Invoicing\Infrastructure\NullMerchantInvoicerProbe;
use App\Modules\Payments\Domain\Contracts\Merchants;
use App\Modules\Payments\Domain\Gateway\ConnectedAccountUnreachable;
use App\Modules\Payments\Infrastructure\NullGateway;
use App\Modules\Platform\Domain\ConnectionOutcome;
use App\Modules\Platform\Domain\Contracts\TenantContext;
use App\Modules\Platform\Domain\Tenancy\Mode;
use App\Modules\Platform\Infrastructure\Eloquent\Tenant;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Tests\Concerns\LoadsTaxRates;
use Tests\Concerns\RefreshesSchema;
use Tests\Doubles\ScriptedGateway;

uses(RefreshesSchema::class, LoadsTaxRates::class);

/*
 * Connect V7a (ADR 0012 8., HUMAN-QUEUE #155 (a)): a merchant saját
 * Számlázz.hu-kapcsolata. A kulcs CSAK ÍRHATÓ: a válaszban, az auditban, a
 * kérésnaplóban és az adatbázisban nyíltan sehol; a rejtjelszöveg a sorhoz kötött.
 * Kiállítás nincs (V7b) — a kapcsolat-teszt egy lekérdezés, bizonylat nélkül.
 */

const INV_KEY = 'agentkulcs-0123456789-abcdefghijklmnop-WXYZ';
const INV_KEY_2 = 'masik-agentkulcs-9876543210-zyxwvutsrqpo-QRST';

beforeEach(function () {
    Http::preventStrayRequests();
    // M7.8b (ADR 0014): a merchant's agent key is sealed by the KMS; the double stands in for the ring.
    bind_in_memory_sealer();
    config()->set('ventpay.payments.driver', 'null');
    config()->set('ventpay.invoicing.merchant.driver', 'null');
    config()->set('ventpay.invoicing.merchant.secrets_key', 'base64:'.base64_encode(random_bytes(32)));
    config()->set('ventpay.invoicing.merchant.previous_secrets_keys', '');
    config()->set('ventpay.invoicing.szamlazz.endpoint', 'https://szamlazz.example/szamla/');
    config()->set('ventpay.invoicing.szamlazz.allowed_hosts', ['szamlazz.example']);
    config()->set('ventpay.invoicing.szamlazz.not_found_codes', ['7']);

    $this->loadTaxRate('HU', 'standard', 2700);

    $this->context = app(TenantContext::class);
    $this->tenant = Tenant::create(['slug' => 'inv-alpha', 'name' => 'Alpha', 'timezone' => 'Europe/Budapest']);
    $this->beta = Tenant::create(['slug' => 'inv-beta', 'name' => 'Beta', 'timezone' => 'Europe/Budapest']);

    $scopes = ['merchants.read', 'merchants.write', 'merchants.invoicer.write'];
    $this->context->bind($this->beta->id, Mode::Test);
    active_service_client(['client_id' => 'vemoa', 'name' => 'Vemoa', 'scopes' => $scopes, 'customer_ref_prefix' => 'vemoa']);

    $this->context->bind($this->tenant->id, Mode::Test);
    active_service_client(['client_id' => 'vemoa', 'name' => 'Vemoa', 'scopes' => $scopes, 'customer_ref_prefix' => 'vemoa']);
    active_service_client(['client_id' => 'other', 'name' => 'Other', 'scopes' => $scopes, 'customer_ref_prefix' => 'other']);
    active_service_client(['client_id' => 'vemoa-live', 'name' => 'Vemoa (live)', 'scopes' => $scopes, 'customer_ref_prefix' => 'vlive', 'livemode' => true]);
    $this->context->forget();
});

function inv_headers(string $tenantId, string $client = 'vemoa', string $scope = 'merchants.read merchants.write merchants.invoicer.write', ?string $key = null): array
{
    return ['Authorization' => 'Bearer dev.'.base64_encode((string) json_encode([
        'aud' => 'ventpay', 'azp' => $client, 'tenant_id' => $tenantId, 'scope' => $scope,
    ])), 'Accept' => 'application/json', 'Idempotency-Key' => $key ?? 'inv-'.Str::random(12)];
}

function inv_merchant(string $tenantId, string $ref = 'vemoa:salon_1', string $client = 'vemoa'): string
{
    return (string) test()->withHeaders(inv_headers($tenantId, $client))->postJson('/v1/merchants', [
        'external_ref' => $ref,
        'legal_form' => 'sole_proprietor',
        'legal_name' => 'Kiss Anna e.v.',
        'display_name' => 'Anna Szalon',
        'tax_number' => '12345678-1-12',
        'email' => 'anna@example.test',
        'business_category' => 'hair_salon',
        'country' => 'HU',
        'currency' => 'HUF',
    ])->assertCreated()->json('data.id');
}

/**
 * @param  array<string, mixed>  $overrides
 * @return array<string, mixed>
 */
function inv_body(array $overrides = []): array
{
    return array_replace_recursive([
        'api_key' => INV_KEY,
        'settings' => ['language' => 'hu', 'send_email' => true, 'invoice_prefix' => 'ANNA', 'block_name' => null],
        'tax_profile' => ['vat_status' => 'subject_exempt', 'default_vat_rate_code' => null],
    ], $overrides);
}

function inv_put(string $tenantId, string $merchantId, array $body, string $client = 'vemoa', ?string $key = null)
{
    return test()->withHeaders(inv_headers($tenantId, $client, key: $key))->putJson("/v1/merchants/{$merchantId}/invoicer", $body);
}

function inv_row(string $tenantId, string $merchantId, Mode $mode = Mode::Test): ?object
{
    $context = app(TenantContext::class);
    $context->bind($tenantId, $mode);
    $row = DB::table('merchant_invoicer_accounts')->where('merchant_id', $merchantId)->first();
    $context->forget();

    return $row;
}

it('beállítja a kapcsolatot: configured, a kulcs csak utolsó négy karakterként látszik — sehol nyíltan', function () {
    $id = inv_merchant($this->tenant->id);

    $response = inv_put($this->tenant->id, $id, inv_body())->assertOk()
        ->assertJsonPath('data.status', 'configured')
        ->assertJsonPath('data.key_hint', '••••WXYZ')
        ->assertJsonPath('data.last_error_code', null)
        ->assertJsonPath('data.last_success_at', null)
        ->assertJsonPath('data.last_tested_at', null);

    expect($response->json('data.key_set_at'))->not->toBeNull()
        ->and($response->getContent())->not->toContain(INV_KEY);

    $row = inv_row($this->tenant->id, $id);
    // M7.8b (ADR 0014): the key is stored as a KMS SealedSecret, the old column stays empty.
    expect($row->key_sealed)->toStartWith('mem.')->and($row->key_ciphertext)->toBeNull()
        ->and(json_encode($row))->not->toContain(INV_KEY)
        ->and($row->provider)->toBe('szamlazz')
        ->and($row->vat_status)->toBe('subject_exempt');

    test()->withHeaders(inv_headers($this->tenant->id))->getJson("/v1/merchants/{$id}")->assertOk()
        ->assertJsonPath('data.invoicing.status', 'configured')
        ->assertJsonPath('data.invoicing.key_hint', '••••WXYZ');
    test()->withHeaders(inv_headers($this->tenant->id))->getJson('/v1/merchants')->assertOk()
        ->assertJsonPath('data.0.invoicing.status', 'configured');
});

it('az audit a tényt rögzíti, a kulcsot nem; a kérésnapló a törzset nem tárolja', function () {
    $id = inv_merchant($this->tenant->id);
    inv_put($this->tenant->id, $id, inv_body())->assertOk();
    inv_put($this->tenant->id, $id, inv_body(['api_key' => INV_KEY_2]))->assertOk();

    $this->context->bind($this->tenant->id, Mode::Test);
    $audit = DB::table('audit_logs')->where('action', 'merchant_invoicer.configured')->get();
    $logged = json_encode(DB::table('api_request_logs')->get());

    expect($audit)->toHaveCount(2)
        ->and(json_decode((string) $audit[0]->changes, true))->toMatchArray(['key_changed' => true])
        ->and(json_encode(DB::table('audit_logs')->get()))->not->toContain(INV_KEY)->not->toContain(INV_KEY_2)
        ->and($logged)->not->toContain(INV_KEY)->not->toContain(INV_KEY_2)->not->toContain('ANNA');
});

it('első beállításkor a kulcs kötelező; utána nélküle a régi marad és csak a beállítás változik', function () {
    $id = inv_merchant($this->tenant->id);
    $body = inv_body();
    unset($body['api_key']);

    inv_put($this->tenant->id, $id, $body)->assertStatus(422)
        ->assertJsonPath('type', 'https://ventpay.app/problems/api-key-required');
    expect(inv_row($this->tenant->id, $id))->toBeNull();

    $setAt = inv_put($this->tenant->id, $id, inv_body())->assertOk()->json('data.key_set_at');
    $before = inv_row($this->tenant->id, $id)->key_ciphertext;

    $this->travel(5)->minutes();
    $body['settings']['language'] = 'en';
    inv_put($this->tenant->id, $id, $body)->assertOk()
        ->assertJsonPath('data.key_set_at', $setAt)
        ->assertJsonPath('data.key_hint', '••••WXYZ');

    $row = inv_row($this->tenant->id, $id);
    expect($row->key_ciphertext)->toBe($before)
        ->and(json_decode((string) $row->settings, true)['language'])->toBe('en');
});

it('a törzs alakja ellenőrzött: kulcs, nyelv, adóprofil', function (array $overrides, string $field) {
    $id = inv_merchant($this->tenant->id);

    inv_put($this->tenant->id, $id, inv_body($overrides))->assertStatus(422)->assertJsonValidationErrors([$field]);
})->with([
    'rövid kulcs' => [['api_key' => 'rovid'], 'api_key'],
    'szóköz a kulcsban' => [['api_key' => 'van benne szokoz 0123456789'], 'api_key'],
    'ismeretlen nyelv' => [['settings' => ['language' => 'xx']], 'settings.language'],
    'ismeretlen áfastátusz' => [['tax_profile' => ['vat_status' => 'maybe']], 'tax_profile.vat_status'],
    'alanyi mentes kulcskóddal' => [['tax_profile' => ['vat_status' => 'subject_exempt', 'default_vat_rate_code' => 'standard']], 'tax_profile.default_vat_rate_code'],
    'áfakörös kulcskód nélkül' => [['tax_profile' => ['vat_status' => 'vat_registered', 'default_vat_rate_code' => null]], 'tax_profile.default_vat_rate_code'],
]);

it('v1.36.0: a finomított kedvezményes kód (reduced_18) elfogadott, ha a táblában hatályos; a nem létező kód (reduced_7) 422', function () {
    $this->loadTaxRate('HU', 'reduced', 1_800, code: 'reduced_18');
    $id = inv_merchant($this->tenant->id);

    inv_put($this->tenant->id, $id, inv_body(['tax_profile' => ['vat_status' => 'vat_registered', 'default_vat_rate_code' => 'reduced_7']]))
        ->assertStatus(422)->assertJsonPath('type', 'https://ventpay.app/problems/unknown-vat-rate-code');

    inv_put($this->tenant->id, $id, inv_body(['tax_profile' => ['vat_status' => 'vat_registered', 'default_vat_rate_code' => 'reduced_18']]))
        ->assertOk();

    expect(inv_row($this->tenant->id, $id)->default_vat_rate_code)->toBe('reduced_18');
});

it('áfakörösnél a kulcskód a merchant országában hatályos sor a ventPay adótáblájában — nem kódból', function () {
    $id = inv_merchant($this->tenant->id);

    inv_put($this->tenant->id, $id, inv_body(['tax_profile' => ['vat_status' => 'vat_registered', 'default_vat_rate_code' => 'reduced']]))
        ->assertStatus(422)->assertJsonPath('type', 'https://ventpay.app/problems/unknown-vat-rate-code');

    inv_put($this->tenant->id, $id, inv_body(['tax_profile' => ['vat_status' => 'vat_registered', 'default_vat_rate_code' => 'standard']]))
        ->assertOk();

    expect(inv_row($this->tenant->id, $id)->default_vat_rate_code)->toBe('standard');
});

it('használható kulcsgyűrű nélkül a kulcs a régi formában tárolódik (az M7.8b előtti viselkedés) — és megnyílik', function () {
    bind_in_memory_sealer(available: false);
    $id = inv_merchant($this->tenant->id);

    inv_put($this->tenant->id, $id, inv_body())->assertOk();

    $row = inv_row($this->tenant->id, $id);
    expect($row->key_ciphertext)->toStartWith('vpms1.')->and($row->key_sealed)->toBeNull();
});

it('sem kulcsgyűrű, sem régi titkosító kulcs nélkül a kulcsot nem fogadja — 409, és semmi nem íródik', function () {
    bind_in_memory_sealer(available: false);
    config()->set('ventpay.invoicing.merchant.secrets_key', '');
    $id = inv_merchant($this->tenant->id);

    inv_put($this->tenant->id, $id, inv_body())->assertStatus(409)
        ->assertJsonPath('type', 'https://ventpay.app/problems/invoicer-key-storage-unavailable');

    expect(inv_row($this->tenant->id, $id))->toBeNull();
});

it('Idempotency-Key nélkül 400; ugyanazzal a kulccsal az ismétlés ugyanazt adja', function () {
    $id = inv_merchant($this->tenant->id);
    // Empty, not absent: the test client keeps the previous request's headers.
    $headers = ['Idempotency-Key' => ''] + inv_headers($this->tenant->id);

    test()->withHeaders($headers)->putJson("/v1/merchants/{$id}/invoicer", inv_body())->assertStatus(400);

    $first = inv_put($this->tenant->id, $id, inv_body(), key: 'same-key')->assertOk()->json();
    $second = inv_put($this->tenant->id, $id, inv_body(), key: 'same-key')->assertOk()->json();

    expect($second)->toBe($first);

    $this->context->bind($this->tenant->id, Mode::Test);
    expect(DB::table('audit_logs')->where('action', 'merchant_invoicer.configured')->count())->toBe(1);
});

it('külön scope írja: a merchants.write nem elég', function () {
    $id = inv_merchant($this->tenant->id);

    test()->withHeaders(inv_headers($this->tenant->id, scope: 'merchants.read merchants.write'))
        ->putJson("/v1/merchants/{$id}/invoicer", inv_body())->assertStatus(403);
    test()->withHeaders(inv_headers($this->tenant->id, scope: 'merchants.read merchants.write'))
        ->deleteJson("/v1/merchants/{$id}/invoicer")->assertStatus(403);
    test()->withHeaders(inv_headers($this->tenant->id, scope: 'merchants.read merchants.write'))
        ->postJson("/v1/merchants/{$id}/invoicer/test")->assertStatus(403);
});

it('idegen előtagú, másik bérlőé és nem létező merchantra 404 — mindhárom végponton', function () {
    $id = inv_merchant($this->tenant->id);
    $foreign = inv_merchant($this->beta->id);

    foreach ([
        ['other', $this->tenant->id, $id],
        ['vemoa', $this->tenant->id, $foreign],
        ['vemoa', $this->tenant->id, (string) Str::uuid()],
    ] as [$client, $tenant, $merchant]) {
        inv_put($tenant, $merchant, inv_body(), $client)->assertNotFound();
        test()->withHeaders(inv_headers($tenant, $client))->deleteJson("/v1/merchants/{$merchant}/invoicer")->assertNotFound();
        test()->withHeaders(inv_headers($tenant, $client))->postJson("/v1/merchants/{$merchant}/invoicer/test")->assertNotFound();
    }

    expect(inv_row($this->beta->id, $foreign))->toBeNull();
});

it('a törlés a sort és a rejtjelszöveget is viszi, auditálva; utána not_configured', function () {
    $id = inv_merchant($this->tenant->id);
    inv_put($this->tenant->id, $id, inv_body())->assertOk();

    test()->withHeaders(inv_headers($this->tenant->id))->deleteJson("/v1/merchants/{$id}/invoicer")->assertNoContent();
    test()->withHeaders(inv_headers($this->tenant->id))->deleteJson("/v1/merchants/{$id}/invoicer")->assertNoContent();

    expect(inv_row($this->tenant->id, $id))->toBeNull();
    test()->withHeaders(inv_headers($this->tenant->id))->getJson("/v1/merchants/{$id}")
        ->assertJsonPath('data.invoicing.status', 'not_configured')
        ->assertJsonPath('data.invoicing.key_hint', null);

    $this->context->bind($this->tenant->id, Mode::Test);
    expect(DB::table('audit_logs')->where('action', 'merchant_invoicer.removed')->count())->toBe(1);
});

it('a kapcsolat-teszt a Null driverrel rendben: verified, időbélyegekkel, auditálva', function () {
    $id = inv_merchant($this->tenant->id);
    inv_put($this->tenant->id, $id, inv_body())->assertOk();

    $response = test()->withHeaders(inv_headers($this->tenant->id))->postJson("/v1/merchants/{$id}/invoicer/test")->assertOk()
        ->assertJsonPath('data.status', 'verified')
        ->assertJsonPath('data.last_error_code', null);

    expect($response->json('data.last_success_at'))->not->toBeNull()
        ->and($response->json('data.last_tested_at'))->not->toBeNull();

    $this->context->bind($this->tenant->id, Mode::Test);
    expect(DB::table('audit_logs')->where('action', 'merchant_invoicer.tested')->value('changes'))->toContain('ok');
});

it('beállítás nélkül a teszt 409 invoicer-not-configured', function () {
    $id = inv_merchant($this->tenant->id);

    test()->withHeaders(inv_headers($this->tenant->id))->postJson("/v1/merchants/{$id}/invoicer/test")->assertStatus(409)
        ->assertJsonPath('type', 'https://ventpay.app/problems/invoicer-not-configured');
});

it('a valódi adapter a merchant SAJÁT kulcsával kérdez, bizonylat nélkül; a „nincs ilyen” válasz rendben', function () {
    config()->set('ventpay.invoicing.merchant.driver', 'szamlazz');
    Http::fake(['szamlazz.example/*' => Http::response('<?xml version="1.0"?><xmlszamlavalasz><sikeres>false</sikeres><hibakod>7</hibakod></xmlszamlavalasz>')]);

    $id = inv_merchant($this->tenant->id);
    inv_put($this->tenant->id, $id, inv_body())->assertOk();

    test()->withHeaders(inv_headers($this->tenant->id))->postJson("/v1/merchants/{$id}/invoicer/test")->assertOk()
        ->assertJsonPath('data.status', 'verified');

    Http::assertSentCount(1);
    Http::assertSent(fn (Request $request): bool => str_contains($request->body(), '<szamlaagentkulcs>'.INV_KEY.'</szamlaagentkulcs>')
        && str_contains($request->body(), 'xmlszamlaxml'));
});

it('a valódi adapter elutasítása invoicer_key_invalid, a kiesése invoicer_unavailable — failing, a kulcs a hibában sincs', function () {
    config()->set('ventpay.invoicing.merchant.driver', 'szamlazz');
    Http::fake(['szamlazz.example/*' => Http::sequence()
        ->push('<?xml version="1.0"?><xmlszamlavalasz><sikeres>false</sikeres><hibakod>3</hibakod></xmlszamlavalasz>')
        ->push('', 503)]);

    $id = inv_merchant($this->tenant->id);
    inv_put($this->tenant->id, $id, inv_body())->assertOk();

    $first = test()->withHeaders(inv_headers($this->tenant->id))->postJson("/v1/merchants/{$id}/invoicer/test")->assertOk()
        ->assertJsonPath('data.status', 'failing')
        ->assertJsonPath('data.last_error_code', 'invoicer_key_invalid');
    test()->withHeaders(inv_headers($this->tenant->id))->postJson("/v1/merchants/{$id}/invoicer/test")->assertOk()
        ->assertJsonPath('data.status', 'failing')
        ->assertJsonPath('data.last_error_code', 'invoicer_unavailable');

    expect($first->getContent())->not->toContain(INV_KEY);
});

it('egy másik merchant sorába másolt rejtjelszöveg nem használható — failing, szolgáltatói hívás nélkül', function () {
    config()->set('ventpay.invoicing.merchant.driver', 'szamlazz');
    Http::fake();

    $a = inv_merchant($this->tenant->id, 'vemoa:salon_a');
    $b = inv_merchant($this->tenant->id, 'vemoa:salon_b');
    inv_put($this->tenant->id, $a, inv_body())->assertOk();
    inv_put($this->tenant->id, $b, inv_body(['api_key' => INV_KEY_2]))->assertOk();

    $this->context->bind($this->tenant->id, Mode::Test);
    $stolen = DB::table('merchant_invoicer_accounts')->where('merchant_id', $a)->first(['key_sealed', 'key_kid']);
    DB::table('merchant_invoicer_accounts')->where('merchant_id', $b)->update(['key_sealed' => $stolen->key_sealed, 'key_kid' => $stolen->key_kid]);
    $this->context->forget();

    test()->withHeaders(inv_headers($this->tenant->id))->postJson("/v1/merchants/{$b}/invoicer/test")->assertOk()
        ->assertJsonPath('data.status', 'failing')
        ->assertJsonPath('data.last_error_code', 'invoicer_not_configured');

    Http::assertNothingSent();
});

it('az élő világban INVOICING_MERCHANT_LIVE nélkül a valódi adapter nem hívható — 409, futásidőben', function () {
    config()->set('ventpay.live.payments', true);
    config()->set('ventpay.live.connect', true);
    config()->set('ventpay.live.invoicing_merchant', false);
    config()->set('ventpay.invoicing.merchant.driver', 'szamlazz');
    Http::fake();

    $id = inv_merchant($this->tenant->id, 'vlive:salon_1', 'vemoa-live');
    inv_put($this->tenant->id, $id, inv_body(), 'vemoa-live')->assertOk();

    test()->withHeaders(inv_headers($this->tenant->id, 'vemoa-live'))->postJson("/v1/merchants/{$id}/invoicer/test")
        ->assertStatus(409)->assertJsonPath('type', 'https://ventpay.app/problems/invoicing-merchant-not-live');

    Http::assertNothingSent();
    expect(inv_row($this->tenant->id, $id, Mode::Live)->status)->toBe('configured');
});

it('az élő világ sora a teszt világból nem látszik', function () {
    config()->set('ventpay.live.payments', true);
    config()->set('ventpay.live.connect', true);

    $id = inv_merchant($this->tenant->id, 'vlive:salon_1', 'vemoa-live');
    inv_put($this->tenant->id, $id, inv_body(), 'vemoa-live')->assertOk();

    $this->context->bind($this->tenant->id, Mode::Test);
    expect(DB::table('merchant_invoicer_accounts')->count())->toBe(0);
    $this->context->bind($this->tenant->id, Mode::Live);
    expect(DB::table('merchant_invoicer_accounts')->count())->toBe(1);
});

it('lezárt merchanton nem állítható be és nem tesztelhető (409), de törölhető', function () {
    $id = inv_merchant($this->tenant->id);
    inv_put($this->tenant->id, $id, inv_body())->assertOk();

    $this->context->bind($this->tenant->id, Mode::Test);
    DB::table('merchants')->where('id', $id)->update(['status' => 'disconnected']);
    $this->context->forget();

    inv_put($this->tenant->id, $id, inv_body())->assertStatus(409);
    test()->withHeaders(inv_headers($this->tenant->id))->postJson("/v1/merchants/{$id}/invoicer/test")->assertStatus(409);
    test()->withHeaders(inv_headers($this->tenant->id))->deleteJson("/v1/merchants/{$id}/invoicer")->assertNoContent();
});

it('offboarding: a merchant leválasztásakor a számlázó-kulcs ugyanabban a lépésben törlődik', function () {
    $gateway = new ScriptedGateway(app(NullGateway::class));
    app()->instance(NullGateway::class, $gateway);

    $id = inv_merchant($this->tenant->id);
    inv_put($this->tenant->id, $id, inv_body())->assertOk();

    $this->context->bind($this->tenant->id, Mode::Test);
    $link = DB::table('merchant_gateway_accounts')->where('merchant_id', $id)->first();
    $gateway->onRetrieveAccount = fn () => throw ConnectedAccountUnreachable::make();

    expect(app(Merchants::class)->syncAccount((string) $link->provider, (string) $link->account_reference, true))->toBeTrue()
        ->and(DB::table('merchants')->where('id', $id)->value('status'))->toBe('disconnected')
        ->and(DB::table('merchant_invoicer_accounts')->where('merchant_id', $id)->exists())->toBeFalse()
        ->and(DB::table('audit_logs')->where('action', 'merchant_invoicer.forgotten')->count())->toBe(1);
});

it('a mező neve api_key — a régi agent_key nem kulcs (szolgáltató-semleges /v1)', function () {
    $id = inv_merchant($this->tenant->id);
    $body = inv_body();
    unset($body['api_key']);
    $body['agent_key'] = INV_KEY;

    inv_put($this->tenant->id, $id, $body)->assertStatus(422)
        ->assertJsonPath('type', 'https://ventpay.app/problems/api-key-required');
    expect(inv_row($this->tenant->id, $id))->toBeNull();
});

it('ha a teszt közben új kulcs érkezik, a régi kulcs eredménye nem íródik rá — és nincs tested audit', function () {
    $id = inv_merchant($this->tenant->id);
    inv_put($this->tenant->id, $id, inv_body())->assertOk();

    // The probe answers for the OLD key; meanwhile a PUT sets a new one.
    app()->instance(NullMerchantInvoicerProbe::class, new class($id) implements MerchantInvoicerProbe
    {
        public function __construct(private readonly string $merchantId) {}

        public function check(string $agentKey): ConnectionOutcome
        {
            app(MerchantInvoicers::class)->configure(
                $this->merchantId,
                'HU',
                new MerchantInvoicerSettings('hu', true, null, null, MerchantVatStatus::SubjectExempt, null),
                INV_KEY_2,
            );

            return ConnectionOutcome::Ok;
        }
    });

    test()->withHeaders(inv_headers($this->tenant->id))->postJson("/v1/merchants/{$id}/invoicer/test")->assertOk()
        ->assertJsonPath('data.status', 'configured')
        ->assertJsonPath('data.key_hint', '••••QRST')
        ->assertJsonPath('data.last_tested_at', null);

    $this->context->bind($this->tenant->id, Mode::Test);
    expect(DB::table('audit_logs')->where('action', 'merchant_invoicer.tested')->count())->toBe(0);
});

it('az élő világban a Null driver nem igazol: not_checked, nem verified', function () {
    config()->set('ventpay.live.payments', true);
    config()->set('ventpay.live.connect', true);

    $id = inv_merchant($this->tenant->id, 'vlive:salon_1', 'vemoa-live');
    inv_put($this->tenant->id, $id, inv_body(), 'vemoa-live')->assertOk();

    $response = test()->withHeaders(inv_headers($this->tenant->id, 'vemoa-live'))->postJson("/v1/merchants/{$id}/invoicer/test")->assertOk()
        ->assertJsonPath('data.status', 'not_checked')
        ->assertJsonPath('data.last_error_code', null)
        ->assertJsonPath('data.last_success_at', null);

    expect($response->json('data.last_tested_at'))->not->toBeNull();

    $this->context->bind($this->tenant->id, Mode::Live);
    expect(DB::table('audit_logs')->where('action', 'merchant_invoicer.tested')->value('changes'))->toContain('not_checked');
});
