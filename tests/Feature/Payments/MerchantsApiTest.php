<?php

declare(strict_types=1);

use App\Modules\Payments\Infrastructure\ClientBootstrap;
use App\Modules\Payments\Infrastructure\NullGateway;
use App\Modules\Platform\Domain\Audit\AuditActor;
use App\Modules\Platform\Domain\Contracts\AuditLog;
use App\Modules\Platform\Domain\Contracts\TenantContext;
use App\Modules\Platform\Domain\Tenancy\Mode;
use App\Modules\Platform\Infrastructure\Eloquent\Tenant;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Tests\Concerns\RefreshesSchema;
use Tests\Doubles\ScriptedGateway;

uses(RefreshesSchema::class);

/*
 * Connect V2a (ADR 0012, owner decisions 2026-12-11): `/v1/merchants`.
 *
 * A Null driverrel, nulla hitelesítővel: a merchant létrejön, a szolgáltatói
 * fiókja is, és a válaszban sehol nincs szolgáltató neve vagy azonosítója —
 * az egyetlen, ami a böngészőnek szól, az átlátszatlan `client_bootstrap`.
 */

beforeEach(function () {
    Http::preventStrayRequests();
    config()->set('ventpay.payments.driver', 'null');

    $this->context = app(TenantContext::class);
    $this->tenant = Tenant::create(['slug' => 'merchants-alpha', 'name' => 'Alpha', 'timezone' => 'Europe/Budapest']);
    $this->beta = Tenant::create(['slug' => 'merchants-beta', 'name' => 'Beta', 'timezone' => 'Europe/Budapest']);

    $this->context->bind($this->beta->id, Mode::Test);
    active_service_client(['client_id' => 'vemoa', 'name' => 'Vemoa', 'scopes' => ['merchants.read', 'merchants.write'], 'customer_ref_prefix' => 'vemoa']);

    $this->context->bind($this->tenant->id, Mode::Test);
    active_service_client(['client_id' => 'vemoa', 'name' => 'Vemoa', 'scopes' => ['merchants.read', 'merchants.write'], 'customer_ref_prefix' => 'vemoa']);
    active_service_client(['client_id' => 'other', 'name' => 'Other', 'scopes' => ['merchants.read', 'merchants.write'], 'customer_ref_prefix' => 'other']);
    active_service_client(['client_id' => 'noprefix', 'name' => 'No prefix', 'scopes' => ['merchants.read', 'merchants.write']]);
    active_service_client(['client_id' => 'reader', 'name' => 'Reader', 'scopes' => ['merchants.read'], 'customer_ref_prefix' => 'reader']);

    // One client per prefix per tenant, and a client is in one world: the
    // live client has its own prefix.
    active_service_client(['client_id' => 'vemoa-live', 'name' => 'Vemoa (live)', 'scopes' => ['merchants.read', 'merchants.write'], 'customer_ref_prefix' => 'vlive', 'livemode' => true]);

    $this->context->forget();
});

function merchant_token(string $tenantId, string $client, string $scope = 'merchants.read merchants.write'): array
{
    return ['Authorization' => 'Bearer dev.'.base64_encode((string) json_encode([
        'aud' => 'ventpay', 'azp' => $client, 'tenant_id' => $tenantId, 'scope' => $scope,
    ])), 'Accept' => 'application/json'];
}

/**
 * @param  array<string, mixed>  $overrides
 * @return array<string, mixed>
 */
function merchant_body(array $overrides = []): array
{
    return $overrides + [
        'external_ref' => 'vemoa:salon_1',
        'legal_form' => 'sole_proprietor',
        'legal_name' => 'Kiss Anna e.v.',
        'display_name' => 'Anna Szalon',
        'tax_number' => '12345678-1-12',
        'email' => 'anna@example.test',
        'phone' => '+36301234567',
        'business_category' => 'hair_salon',
        'country' => 'HU',
        'currency' => 'HUF',
    ];
}

function merchant_post(string $tenantId, array $body, string $client = 'vemoa', ?string $key = null)
{
    return test()->withHeaders(merchant_token($tenantId, $client) + ['Idempotency-Key' => $key ?? 'idem-'.Str::random(12)])
        ->postJson('/v1/merchants', $body);
}

function merchant_create(string $tenantId, array $overrides = [], string $client = 'vemoa'): string
{
    return (string) merchant_post($tenantId, merchant_body($overrides), $client)->assertCreated()->json('data.id');
}

it('létrehozza a merchantot és a szolgáltatói fiókját — not_started, a teendőkkel, szolgáltató nélkül a válaszban', function () {
    $response = merchant_post($this->tenant->id, merchant_body())->assertCreated()
        ->assertJsonPath('data.external_ref', 'vemoa:salon_1')
        ->assertJsonPath('data.display_name', 'Anna Szalon')
        ->assertJsonPath('data.status', 'not_started')
        ->assertJsonPath('data.charges_enabled', false)
        ->assertJsonPath('data.payouts_enabled', false)
        ->assertJsonPath('data.requirements.currently_due', ['business_details', 'representative_identity', 'bank_account', 'terms_acceptance'])
        ->assertJsonPath('data.requirements.disabled_reason', null)
        ->assertJsonPath('data.country', 'HU')
        ->assertJsonPath('data.currency', 'HUF');

    expect(psp_leaks((string) $response->getContent()))->toBe([])
        ->and($response->json('data'))->not->toHaveKeys(['provider', 'account_reference', 'legal_name', 'tax_number', 'email', 'phone']);

    $id = $response->json('data.id');
    $this->context->bind($this->tenant->id, Mode::Test);
    $account = DB::table('merchant_gateway_accounts')->where('merchant_id', $id)->first();
    expect($account->provider)->toBe('null')
        ->and($account->account_reference)->toStartWith('null_acct_');
});

it('a KYC-előtöltést továbbadja, de nem tárolja — a merchant sorában nincs név, adószám, e-mail, telefon', function () {
    $id = merchant_create($this->tenant->id);

    $this->context->bind($this->tenant->id, Mode::Test);
    $row = (array) DB::table('merchants')->where('id', $id)->first();
    $stored = json_encode($row);

    expect($stored)->not->toContain('Kiss Anna')->not->toContain('12345678-1-12')
        ->not->toContain('anna@example.test')->not->toContain('+36301234567');
});

it('az audit a hivatkozást és a kategóriát rögzíti, személyes adatot nem', function () {
    $id = merchant_create($this->tenant->id);

    $this->context->bind($this->tenant->id, Mode::Test);
    $audit = DB::table('audit_logs')->where('resource_id', $id)->where('action', 'merchant.created')->first();

    expect($audit)->not->toBeNull()
        ->and((string) $audit->changes)->toContain('vemoa:salon_1')->toContain('hair_salon')
        ->not->toContain('Kiss Anna')->not->toContain('anna@example.test');
});

it('Idempotency-Key nélkül 400; ugyanazzal a kulccsal az ismétlés ugyanazt a merchantot adja', function () {
    test()->withHeaders(merchant_token($this->tenant->id, 'vemoa'))->postJson('/v1/merchants', merchant_body())->assertStatus(400);

    $first = merchant_post($this->tenant->id, merchant_body(), key: 'same-key-0001')->assertCreated();
    $second = merchant_post($this->tenant->id, merchant_body(), key: 'same-key-0001')->assertCreated()->assertHeader('Idempotent-Replay', 'true');

    expect($second->json('data.id'))->toBe($first->json('data.id'));
});

it('ugyanarra a hivatkozásra új kulccsal 409, és a szolgáltatónál sem nyílik második fiók', function () {
    merchant_create($this->tenant->id);

    merchant_post($this->tenant->id, merchant_body())->assertStatus(409)
        ->assertJsonPath('type', 'https://ventpay.app/problems/merchant-already-exists');

    $this->context->bind($this->tenant->id, Mode::Test);
    expect(DB::table('merchant_gateway_accounts')->count())->toBe(1);
});

it('idegen előtag alá nem hozhat létre merchantot, előtag nélküli kliens semmilyen alá', function () {
    merchant_post($this->tenant->id, merchant_body(['external_ref' => 'other:salon_1']))->assertStatus(422)
        ->assertJsonPath('type', 'https://ventpay.app/problems/external-ref-prefix-mismatch');
    merchant_post($this->tenant->id, merchant_body(), 'noprefix')->assertStatus(422);
});

it('a hivatkozás alakja ellenőrzött — e-mail vagy szabad szöveg nem lehet', function (string $ref) {
    merchant_post($this->tenant->id, merchant_body(['external_ref' => $ref]))->assertStatus(422);
})->with(['anna@example.test', 'vemoa:Anna Szalon', 'salon_1']);

it('a nem támogatott ország és pénznem 422 — a sandbox megerősítéséig csak HU/HUF', function () {
    merchant_post($this->tenant->id, merchant_body(['country' => 'AT']))->assertStatus(422)
        ->assertJsonPath('type', 'https://ventpay.app/problems/unsupported-country');
    merchant_post($this->tenant->id, merchant_body(['currency' => 'EUR']))->assertStatus(422)
        ->assertJsonPath('type', 'https://ventpay.app/problems/unsupported-currency');
});

it('magyar címnél a rossz alakú adószám 422 invalid-tax-number; az ismeretlen kategória 422 unknown-business-category', function () {
    merchant_post($this->tenant->id, merchant_body(['tax_number' => '1234']))->assertStatus(422)
        ->assertJsonPath('type', 'https://ventpay.app/problems/invalid-tax-number');
    merchant_post($this->tenant->id, merchant_body(['business_category' => 'casino']))->assertStatus(422)
        ->assertJsonPath('type', 'https://ventpay.app/problems/unknown-business-category');
});

it('a display_name kötelező — a jogi név (egyéni vállalkozónál a személy neve) nem kerül a helyére', function () {
    $body = merchant_body();
    unset($body['display_name']);

    merchant_post($this->tenant->id, $body)->assertStatus(422);
});

it('a kérésnaplóba a KYC-előtöltés és a client_bootstrap nem kerül (ADR 0012 14. (g))', function () {
    $id = merchant_post($this->tenant->id, merchant_body([
        'registered_address' => ['line1' => 'Fő utca 1.', 'city' => 'Budapest', 'postal_code' => '1011', 'country' => 'HU'],
        'representative' => ['first_name' => 'Anna', 'last_name' => 'Kissné', 'email' => 'anna.kp@example.test', 'phone' => '+36309999999'],
    ]))->assertCreated()->json('data.id');
    test()->withHeaders(merchant_token($this->tenant->id, 'vemoa') + ['Idempotency-Key' => 'log-patch-1'])
        ->patchJson("/v1/merchants/{$id}", ['phone' => '+36308888888'])->assertOk();
    $blob = test()->withHeaders(merchant_token($this->tenant->id, 'vemoa') + ['Idempotency-Key' => 'log-session-1'])
        ->postJson("/v1/merchants/{$id}/onboarding-sessions", ['mode' => 'embedded', 'components' => ['onboarding']])
        ->assertCreated()->json('data.client_bootstrap');

    $this->context->bind($this->tenant->id, Mode::Test);
    $logged = json_encode(DB::table('api_request_logs')->get());

    expect(DB::table('api_request_logs')->count())->toBeGreaterThanOrEqual(3)
        ->and($logged)->not->toContain('Kiss Anna')->not->toContain('12345678-1-12')->not->toContain('36301234567')
        ->not->toContain('Kissn')->not->toContain('36309999999')->not->toContain('36308888888')
        ->not->toContain('Fő utca')->not->toContain('F\u0151 utca')->not->toContain($blob);
});

it('a merchant olvasása: a sajátot adja, az idegen előtagút, a másik bérlőét és a nem létezőt ugyanúgy 404-gyel', function () {
    $own = merchant_create($this->tenant->id);
    $foreign = merchant_create($this->tenant->id, ['external_ref' => 'other:salon_1'], 'other');
    $betas = merchant_create($this->beta->id);

    test()->withHeaders(merchant_token($this->tenant->id, 'vemoa'))->getJson("/v1/merchants/{$own}")->assertOk()->assertJsonPath('data.id', $own);

    foreach ([$foreign, $betas, (string) Str::uuid(), 'not-a-uuid'] as $id) {
        test()->withHeaders(merchant_token($this->tenant->id, 'vemoa'))->getJson("/v1/merchants/{$id}")
            ->assertNotFound()->assertJsonPath('type', 'https://ventpay.app/problems/merchant-not-found');
    }
});

it('a lista csak a hívó előtagjának merchantjait adja, cursorral lapoz, és a rossz cursor 422', function () {
    $a = merchant_create($this->tenant->id, ['external_ref' => 'vemoa:a']);
    $b = merchant_create($this->tenant->id, ['external_ref' => 'vemoa:b']);
    $c = merchant_create($this->tenant->id, ['external_ref' => 'vemoa:c']);
    merchant_create($this->tenant->id, ['external_ref' => 'other:x'], 'other');

    $first = test()->withHeaders(merchant_token($this->tenant->id, 'vemoa'))->getJson('/v1/merchants?limit=2')->assertOk()
        ->assertJsonPath('meta.limit', 2);
    $second = test()->withHeaders(merchant_token($this->tenant->id, 'vemoa'))->getJson('/v1/merchants?limit=2&cursor='.$first->json('meta.next_cursor'))->assertOk()
        ->assertJsonPath('meta.next_cursor', null);

    expect(array_merge(array_column($first->json('data'), 'id'), array_column($second->json('data'), 'id')))->toEqualCanonicalizing([$a, $b, $c])->toHaveCount(3);

    test()->withHeaders(merchant_token($this->tenant->id, 'vemoa'))->getJson('/v1/merchants?external_ref=vemoa:b')->assertOk()
        ->assertJsonCount(1, 'data')->assertJsonPath('data.0.id', $b);
    test()->withHeaders(merchant_token($this->tenant->id, 'vemoa'))->getJson('/v1/merchants?external_ref=other:x')->assertOk()
        ->assertJsonCount(0, 'data');
    test()->withHeaders(merchant_token($this->tenant->id, 'noprefix'))->getJson('/v1/merchants')->assertOk()
        ->assertJsonCount(0, 'data');
    test()->withHeaders(merchant_token($this->tenant->id, 'vemoa'))->getJson('/v1/merchants?cursor=bm90LWEtY3Vyc29y')->assertStatus(422);
});

it('olvasási scope-pal nem írhat', function () {
    test()->withHeaders(merchant_token($this->tenant->id, 'reader', 'merchants.read') + ['Idempotency-Key' => 'k-reader-01'])
        ->postJson('/v1/merchants', merchant_body())->assertForbidden();
});

it('a kapcsolattartási adat frissíthető; üres vagy csak jogi adatot hozó kérés 422; idegen merchant 404', function () {
    $id = merchant_create($this->tenant->id);
    $foreign = merchant_create($this->tenant->id, ['external_ref' => 'other:salon_1'], 'other');
    $headers = merchant_token($this->tenant->id, 'vemoa');

    test()->withHeaders($headers + ['Idempotency-Key' => 'patch-0001'])->patchJson("/v1/merchants/{$id}", ['display_name' => 'Anna Hajstúdió', 'email' => 'uj@example.test'])
        ->assertOk()->assertJsonPath('data.display_name', 'Anna Hajstúdió');
    test()->withHeaders($headers + ['Idempotency-Key' => 'patch-0002'])->patchJson("/v1/merchants/{$id}", [])->assertStatus(422);
    test()->withHeaders($headers + ['Idempotency-Key' => 'patch-0004'])->patchJson("/v1/merchants/{$id}", ['legal_name' => 'Más Név Kft.', 'tax_number' => '87654321-2-41'])->assertStatus(422);
    test()->withHeaders($headers + ['Idempotency-Key' => 'patch-0003'])->patchJson("/v1/merchants/{$foreign}", ['display_name' => 'X'])->assertNotFound();

    $this->context->bind($this->tenant->id, Mode::Test);
    $audit = DB::table('audit_logs')->where('resource_id', $id)->where('action', 'merchant.contact_changed')->value('changes');
    expect((string) $audit)->toContain('display_name')->toContain('email')->not->toContain('uj@example.test');
});

it('az onboarding-session egyetlen átlátszatlan client_bootstrapot ad — PSP-név, client_secret, publikus kulcs mező nélkül', function () {
    $id = merchant_create($this->tenant->id);

    $response = test()->withHeaders(merchant_token($this->tenant->id, 'vemoa') + ['Idempotency-Key' => 'session-0001'])
        ->postJson("/v1/merchants/{$id}/onboarding-sessions", ['mode' => 'embedded', 'components' => ['onboarding', 'notifications']])
        ->assertCreated()
        ->assertJsonPath('data.mode', 'embedded')
        ->assertJsonPath('data.components', ['onboarding', 'notifications']);

    // V5a added `hosted_url` (null for the embedded mode) — additive.
    expect(array_keys($response->json('data')))->toBe(['mode', 'components', 'client_bootstrap', 'hosted_url', 'expires_at'])
        ->and($response->json('data.hosted_url'))->toBeNull()
        ->and(psp_leaks((string) $response->getContent()))->toBe([]);

    $blob = ClientBootstrap::decode($response->json('data.client_bootstrap'));
    expect($blob['v'])->toBe(1)->and($blob['c'])->toBe('null')->and($blob['s'])->toStartWith('null_session_');

    // Never stored: not in the idempotency store, not in the audit.
    $this->context->bind($this->tenant->id, Mode::Test);
    expect(json_encode(DB::table('idempotency_keys')->get()))->not->toContain($blob['s'])
        ->and(json_encode(DB::table('audit_logs')->get()))->not->toContain($blob['s']);
});

it('ugyanazzal a kulccsal az ismétlés ugyanazt a sessiont adja client_bootstrap NÉLKÜL; új kulccsal új sessiont; idegen merchantra 404', function () {
    $id = merchant_create($this->tenant->id);
    $foreign = merchant_create($this->tenant->id, ['external_ref' => 'other:salon_1'], 'other');
    $open = fn (string $key, string $merchant) => test()->withHeaders(merchant_token($this->tenant->id, 'vemoa') + ['Idempotency-Key' => $key])
        ->postJson("/v1/merchants/{$merchant}/onboarding-sessions", ['mode' => 'embedded', 'components' => ['onboarding']]);

    $first = $open('session-a', $id)->assertCreated();
    $again = $open('session-a', $id)->assertCreated()
        ->assertJsonPath('data.client_bootstrap', null)
        ->assertJsonPath('data.expires_at', $first->json('data.expires_at'))
        ->assertJsonPath('data.components', ['onboarding']);
    $b = $open('session-b', $id)->assertCreated();

    expect($b->json('data.client_bootstrap'))->not->toBeNull()
        ->and(ClientBootstrap::decode($b->json('data.client_bootstrap'))['s'])
        ->not->toBe(ClientBootstrap::decode($first->json('data.client_bootstrap'))['s']);

    $this->context->bind($this->tenant->id, Mode::Test);
    expect(DB::table('merchant_onboarding_sessions')->where('merchant_id', $id)->count())->toBe(2)
        ->and(DB::table('audit_logs')->where('resource_id', $id)->where('action', 'merchant.onboarding_session_issued')->count())->toBe(2)
        ->and(json_encode(DB::table('merchant_onboarding_sessions')->get()))->not->toContain('session-a');
    $this->context->forget();

    $open('session-c', $foreign)->assertNotFound();

    // The same key with other components: the middleware stores nothing here,
    // so the operation itself refuses it.
    test()->withHeaders(merchant_token($this->tenant->id, 'vemoa') + ['Idempotency-Key' => 'session-a'])
        ->postJson("/v1/merchants/{$id}/onboarding-sessions", ['mode' => 'embedded', 'components' => ['management']])
        ->assertStatus(422)->assertJsonPath('type', 'https://ventpay.app/problems/idempotency-key-reused');
});

it('a merchant válaszában a platformdíj 0 (a #153 döntéséig) és a számlázó még nincs beállítva', function () {
    merchant_post($this->tenant->id, merchant_body())->assertCreated()
        ->assertJsonPath('data.platform_fee.percent_bps', 0)
        ->assertJsonPath('data.platform_fee.fixed.amount_minor', 0)
        ->assertJsonPath('data.platform_fee.fixed.currency', 'HUF')
        ->assertJsonPath('data.invoicing.status', 'not_configured');
});

it('a hosztolt mód return_url nélkül és az ismeretlen komponens nem kérhető (a hosztolt út: HostedOnboardingTest)', function () {
    $id = merchant_create($this->tenant->id);
    $headers = merchant_token($this->tenant->id, 'vemoa');

    test()->withHeaders($headers + ['Idempotency-Key' => 's-h-1'])->postJson("/v1/merchants/{$id}/onboarding-sessions", ['mode' => 'hosted', 'components' => ['onboarding']])->assertStatus(422);
    test()->withHeaders($headers + ['Idempotency-Key' => 's-h-2'])->postJson("/v1/merchants/{$id}/onboarding-sessions", ['mode' => 'embedded', 'components' => ['payouts']])->assertStatus(422);
});

it('lezárt (leválasztott) merchantra nem nyílik session és nem írható — 409', function () {
    $id = merchant_create($this->tenant->id);
    $this->context->bind($this->tenant->id, Mode::Test);
    DB::table('merchants')->where('id', $id)->update(['status' => 'disconnected']);
    $this->context->forget();

    test()->withHeaders(merchant_token($this->tenant->id, 'vemoa') + ['Idempotency-Key' => 'closed-1'])
        ->postJson("/v1/merchants/{$id}/onboarding-sessions", ['mode' => 'embedded', 'components' => ['onboarding']])
        ->assertStatus(409)->assertJsonPath('type', 'https://ventpay.app/problems/merchant-disconnected');
    test()->withHeaders(merchant_token($this->tenant->id, 'vemoa') + ['Idempotency-Key' => 'closed-2'])
        ->patchJson("/v1/merchants/{$id}", ['display_name' => 'X'])
        ->assertStatus(409);
});

it('az éles világban CONNECT_LIVE nélkül futásidőben 409 connect-not-live — nem boot-hiba, és semmi nem íródik', function () {
    config()->set('ventpay.live.payments', true);
    config()->set('ventpay.live.connect', false);

    merchant_post($this->tenant->id, merchant_body(['external_ref' => 'vlive:salon_1']), 'vemoa-live')->assertStatus(409)
        ->assertJsonPath('type', 'https://ventpay.app/problems/connect-not-live');

    $this->context->bind($this->tenant->id, Mode::Live);
    expect(DB::table('merchants')->count())->toBe(0);
});

it('az éles világban CONNECT_LIVE-val létrejön — és a teszt világból nem látszik', function () {
    config()->set('ventpay.live.payments', true);
    config()->set('ventpay.live.connect', true);

    $live = merchant_create($this->tenant->id, ['external_ref' => 'vlive:salon_1'], 'vemoa-live');

    test()->withHeaders(merchant_token($this->tenant->id, 'vemoa-live'))->getJson("/v1/merchants/{$live}")->assertOk();

    $this->context->bind($this->tenant->id, Mode::Test);
    expect(DB::table('merchants')->count())->toBe(0)
        ->and(DB::table('merchant_gateway_accounts')->count())->toBe(0);
    $this->context->bind($this->tenant->id, Mode::Live);
    expect(DB::table('merchants')->where('id', $live)->value('livemode'))->toBeTrue();
});

it('a szolgáltatói kulcs a hívó kulcsából képződik: A→B→A három különböző frissítés a szolgáltatónál', function () {
    $gateway = new ScriptedGateway(app(NullGateway::class));
    app()->instance(NullGateway::class, $gateway);

    $id = merchant_create($this->tenant->id);
    $gateway->connectKeys = [];

    foreach (['a@example.test', 'b@example.test', 'a@example.test'] as $i => $email) {
        test()->withHeaders(merchant_token($this->tenant->id, 'vemoa') + ['Idempotency-Key' => "aba-{$i}-key"])
            ->patchJson("/v1/merchants/{$id}", ['email' => $email])->assertOk();
    }

    expect($gateway->connectKeys)->toHaveCount(3)
        ->and(array_unique($gateway->connectKeys))->toHaveCount(3);
});

it('ha a szolgáltatói fiók után a sor írása bukik, az új kulcsú újrapróbálás UGYANAZT a fiókot kapja, és egy sor lesz', function () {
    $gateway = new ScriptedGateway(app(NullGateway::class));
    app()->instance(NullGateway::class, $gateway);

    $real = app(AuditLog::class);
    $failing = new class($real) implements AuditLog
    {
        public bool $fail = true;

        public function __construct(private readonly AuditLog $inner) {}

        public function record(string $action, string $resourceType, ?string $resourceId, AuditActor $actor, ?array $changes = null): void
        {
            if ($this->fail && $action === 'merchant.created') {
                $this->fail = false;

                throw new RuntimeException('audit store down');
            }

            $this->inner->record($action, $resourceType, $resourceId, $actor, $changes);
        }

        public function recordChange(string $action, string $resourceType, ?string $resourceId, AuditActor $actor, array $before, array $after): void
        {
            $this->inner->recordChange($action, $resourceType, $resourceId, $actor, $before, $after);
        }
    };
    app()->instance(AuditLog::class, $failing);

    merchant_post($this->tenant->id, merchant_body(), key: 'retry-first')->assertStatus(500);

    $this->context->bind($this->tenant->id, Mode::Test);
    expect(DB::table('merchants')->count())->toBe(0);
    $this->context->forget();

    merchant_post($this->tenant->id, merchant_body(), key: 'retry-second')->assertCreated();

    $this->context->bind($this->tenant->id, Mode::Test);
    expect($gateway->connectKeys)->toHaveCount(2)
        ->and($gateway->connectKeys[0])->toBe($gateway->connectKeys[1])
        ->and(DB::table('merchant_gateway_accounts')->count())->toBe(1);
});

it('élesben létrehozott merchanton a kapcsoló kikapcsolása után a frissítés és a session is 409 connect-not-live; az olvasás megy', function () {
    config()->set('ventpay.live.payments', true);
    config()->set('ventpay.live.connect', true);
    $id = merchant_create($this->tenant->id, ['external_ref' => 'vlive:salon_9'], 'vemoa-live');

    config()->set('ventpay.live.connect', false);
    $headers = merchant_token($this->tenant->id, 'vemoa-live');

    test()->withHeaders($headers)->getJson("/v1/merchants/{$id}")->assertOk();
    test()->withHeaders($headers + ['Idempotency-Key' => 'off-patch-1'])->patchJson("/v1/merchants/{$id}", ['display_name' => 'X'])
        ->assertStatus(409)->assertJsonPath('type', 'https://ventpay.app/problems/connect-not-live');
    test()->withHeaders($headers + ['Idempotency-Key' => 'off-session-1'])
        ->postJson("/v1/merchants/{$id}/onboarding-sessions", ['mode' => 'embedded', 'components' => ['onboarding']])
        ->assertStatus(409)->assertJsonPath('type', 'https://ventpay.app/problems/connect-not-live');
});

it('egy MÁSIK kliens ugyanazzal a kulccsal és törzzsel nem kapja vissza az első választ — valódi /v1, valódi tokenek (HUMAN-QUEUE #157)', function () {
    $key = 'idem-'.Str::random(12);

    merchant_post($this->tenant->id, merchant_body(), 'vemoa', $key)->assertCreated();
    merchant_post($this->tenant->id, merchant_body(), 'vemoa', $key)->assertCreated()->assertHeader('Idempotent-Replay', 'true');

    // Ugyanaz a bérlő, másik előtagú kliens: a javítás előtt itt a vemoa
    // merchantja jött volna vissza, az előtag-ellenőrzés előtt.
    $other = merchant_post($this->tenant->id, merchant_body(), 'other', $key)
        ->assertStatus(422)
        ->assertJsonPath('type', 'https://ventpay.app/problems/idempotency-key-reused');

    $this->context->bind($this->tenant->id, Mode::Test);

    expect($other->getContent())->not->toContain('salon_1')
        ->and(DB::table('merchants')->count())->toBe(1);
});
