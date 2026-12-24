<?php

declare(strict_types=1);

use App\Modules\Admin\Application\AdminScope;
use App\Modules\Admin\Http\Middleware\RequireAdminSession;
use App\Modules\Identity\Domain\ServiceScope;
use App\Modules\Identity\Domain\SsoIdentity;
use App\Modules\Platform\Domain\Contracts\TenantContext;
use App\Modules\Platform\Domain\Contracts\Tenants;
use App\Modules\Platform\Domain\Tenancy\Mode;
use App\Modules\Platform\Infrastructure\Eloquent\Tenant;
use App\Modules\Webhooks\Domain\Contracts\OutboundAddresses;
use App\Modules\Webhooks\Domain\EndpointSecret;
use App\Modules\Webhooks\Domain\WebhookSignature;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Tests\Concerns\RefreshesSchema;
use Tests\Doubles\AllowsAnyOutboundAddress;

uses(RefreshesSchema::class);

/**
 * The self-service integration wizard, end to end (ADR 0003 §2).
 */
beforeEach(function () {
    $this->withoutVite();

    config()->set('ventpay.family.ventsso_issuer', 'https://sso.example');
    config()->set('ventpay.live.wizard', true);
    config()->set('ventpay.webhooks.signing_secret', 'ventpay-test-platform-signing-secret-0001');
    // The full happy-path tests walk a setup through a dozen-plus requests,
    // one after another, all under the same `sso-anna` subject — well past
    // `ventpay-admin`'s default 10/minute. Generous here, since this file is
    // not what that limiter's own test covers.
    config()->set('ventpay.api.admin_rate_limit_per_minute', 100);
    app()->instance(OutboundAddresses::class, new AllowsAnyOutboundAddress);

    $this->tenant = Tenant::create(['slug' => 'iw-alpha', 'name' => 'Alpha Kft.', 'timezone' => 'Europe/Budapest']);
    app(TenantContext::class)->bind($this->tenant->id, Mode::Test);

    $this->sessionAs = function (array $roles, ?string $tenantId = null): array {
        $tenantId ??= $this->tenant->id;

        return [
            RequireAdminSession::SIGNED_IN_AT => time(), RequireAdminSession::SESSION_KEY => new SsoIdentity('sso-anna', name: 'Anna', roles: $roles),
            AdminScope::SESSION_KEY => $tenantId,
        ];
    };
    $this->session = ($this->sessionAs)(['admin']);
    $this->ownerSession = ($this->sessionAs)(['owner']);

    // `flushHeaders()` first: `withHeaders()` MERGES into the test case's
    // default headers rather than replacing them, so a stale
    // `Idempotency-Key` from an earlier call in the same test would
    // otherwise still be attached to this one.
    $this->post = function (string $path, array $data = [], ?array $session = null, ?string $key = null) {
        $this->flushHeaders();

        return $this
            ->withSession($session ?? $this->session)
            ->withHeaders($key === '' ? [] : ['Idempotency-Key' => $key ?? (string) Str::uuid()])
            ->post($path, $data);
    };

    $this->postJson = function (string $path, array $data = [], ?array $session = null, ?string $key = null) {
        $this->flushHeaders();

        return $this
            ->withSession($session ?? $this->session)
            ->withHeaders($key === '' ? [] : ['Idempotency-Key' => $key ?? (string) Str::uuid()])
            ->postJson($path, $data);
    };

    $this->get = fn (string $path, ?array $session = null) => $this
        ->withSession($session ?? $this->session)
        ->get($path);

    // Starts a setup and walks it to `scoped`, returning [$id, $version].
    $this->startAndScope = function (): array {
        $response = ($this->post)('/admin/integrations', [
            'app_name' => 'ventCookie',
            'customer_ref_prefix' => 'ventcookie',
        ]);
        $id = (string) DB::table('integration_setups')->where('customer_ref_prefix', 'ventcookie')->value('id');

        ($this->post)("/admin/integrations/{$id}/scopes", [
            'expected_version' => 1,
            'scopes' => ['subscriptions.read', 'tokens.read'],
            'plan_allow_list' => null,
        ]);

        return [$id, 2];
    };

    // Walks a fresh setup all the way to `key_revealed`, returning
    // [$id, $version, $endpointId].
    $this->setupToKeyRevealed = function (): array {
        [$id, $version] = ($this->startAndScope)();

        ($this->post)("/admin/integrations/{$id}/client", [
            'expected_version' => $version, 'client_id' => 'ventcookie',
        ]);
        $version = 3;

        ($this->post)("/admin/integrations/{$id}/endpoint", [
            'expected_version' => $version,
            'url' => 'https://consumer.test/hooks',
            'event_names' => ['subscription.changed'],
        ]);
        $version = 4;

        $endpointId = (string) DB::table('webhook_endpoints')->where('url', 'https://consumer.test/hooks')->value('id');

        ($this->postJson)("/admin/integrations/{$id}/signing-key", ['expected_version' => $version]);
        $version = 5;

        return [$id, $version, $endpointId];
    };
});

afterEach(fn () => app(TenantContext::class)->forget());

it('a kapcsoló KI: minden /admin/integrations* útvonal 404', function () {
    config()->set('ventpay.live.wizard', false);

    ($this->get)('/admin/integrations', $this->ownerSession)->assertNotFound();

    ($this->post)('/admin/integrations', [
        'app_name' => 'ventCookie', 'customer_ref_prefix' => 'ventcookie',
    ], $this->ownerSession)->assertNotFound();
});

it('owner és admin is beléphet a listára, finance/support/readonly nem', function () {
    ($this->get)('/admin/integrations', $this->session)->assertOk();
    ($this->get)('/admin/integrations', $this->ownerSession)->assertOk();

    foreach (['finance', 'support', 'readonly'] as $role) {
        ($this->get)('/admin/integrations', ($this->sessionAs)([$role]))->assertForbidden();
    }
});

it('egy ÍRÓ lépésre is finance/support/readonly 403-at kap', function () {
    [$id, $version] = ($this->startAndScope)();

    foreach (['finance', 'support', 'readonly'] as $role) {
        ($this->post)("/admin/integrations/{$id}/client", [
            'expected_version' => $version, 'client_id' => 'ventcookie',
        ], ($this->sessionAs)([$role]))->assertForbidden();
    }

    expect(DB::table('service_clients')->count())->toBe(0);
});

it('a két fenntartott scope-ot (catalog.write, reporting.read) admin nem adhatja ki, owner igen', function () {
    ($this->post)('/admin/integrations', ['app_name' => 'ventSign', 'customer_ref_prefix' => 'ventsign']);
    $id = (string) DB::table('integration_setups')->where('customer_ref_prefix', 'ventsign')->value('id');

    ($this->post)("/admin/integrations/{$id}/scopes", [
        'expected_version' => 1,
        'scopes' => ['catalog.write'],
    ])->assertForbidden();

    expect(DB::table('integration_setups')->where('id', $id)->value('state'))->toBe('named');

    ($this->post)("/admin/integrations/{$id}/scopes", [
        'expected_version' => 1,
        'scopes' => ['catalog.write'],
    ], $this->ownerSession)->assertRedirect("/admin/integrations/{$id}");

    expect(DB::table('integration_setups')->where('id', $id)->value('state'))->toBe('scoped');
});

it('a teljes állapotgép sorrendben halad, és egy kihagyott lépés elutasítva marad', function () {
    [$id, $version] = ($this->startAndScope)();

    expect(DB::table('integration_setups')->where('id', $id)->value('state'))->toBe('scoped')
        ->and((int) DB::table('integration_setups')->where('id', $id)->value('version'))->toBe(2);

    // Kihagyott lépés: endpoint regisztrálása service client előtt.
    ($this->post)("/admin/integrations/{$id}/endpoint", [
        'expected_version' => $version,
        'url' => 'https://consumer.test/hooks',
        'event_names' => ['subscription.changed'],
    ])->assertSessionHasErrors(['wizard' => 'invalid_transition'], null, 'endpoint');

    expect(DB::table('integration_setups')->where('id', $id)->value('state'))->toBe('scoped');

    // A service client regisztrálása — a helyes sorrendben.
    ($this->post)("/admin/integrations/{$id}/client", [
        'expected_version' => $version,
        'client_id' => 'ventcookie',
    ])->assertRedirect("/admin/integrations/{$id}");

    $client = DB::table('service_clients')->where('client_id', 'ventcookie')->first();
    expect($client)->not->toBeNull()
        ->and($client->credential_status)->toBe('pending_ventsso')
        ->and($client->customer_ref_prefix)->toBe('ventcookie')
        ->and(json_decode((string) $client->scopes, true))->toBe(['subscriptions.read', 'tokens.read']);

    expect(DB::table('integration_setups')->where('id', $id)->value('state'))->toBe('client_registered');
});

it('verzió-ütközés: elavult expected_version elutasítva, a valódi verzióval átmegy', function () {
    [$id, $version] = ($this->startAndScope)();

    ($this->post)("/admin/integrations/{$id}/client", [
        'expected_version' => $version - 1,
        'client_id' => 'ventcookie',
    ])->assertSessionHasErrors(['wizard' => 'version_conflict'], null, 'client');

    expect(DB::table('integration_setups')->where('id', $id)->value('state'))->toBe('scoped');

    ($this->post)("/admin/integrations/{$id}/client", [
        'expected_version' => $version,
        'client_id' => 'ventcookie',
    ])->assertRedirect("/admin/integrations/{$id}");

    expect(DB::table('integration_setups')->where('id', $id)->value('state'))->toBe('client_registered');
});

it('ugyanaz az Idempotency-Key kétszer: egy írás, a második válasz Idempotent-Replay-jel azonos', function () {
    [$id, $version] = ($this->startAndScope)();
    $key = (string) Str::uuid();

    $first = ($this->post)("/admin/integrations/{$id}/client", [
        'expected_version' => $version, 'client_id' => 'ventcookie',
    ], null, $key);
    $first->assertRedirect("/admin/integrations/{$id}");

    $second = ($this->post)("/admin/integrations/{$id}/client", [
        'expected_version' => $version, 'client_id' => 'ventcookie',
    ], null, $key);

    $second->assertRedirect("/admin/integrations/{$id}")
        ->assertHeader('Idempotent-Replay', 'true');

    expect(DB::table('service_clients')->where('client_id', 'ventcookie')->count())->toBe(1)
        ->and(DB::table('audit_logs')->where('action', 'integration_setup.client_registered')->count())->toBe(1);
});

it('ugyanaz a kulcs MÁS törzzsel: 422, és nem ír semmit', function () {
    [$id, $version] = ($this->startAndScope)();
    $key = (string) Str::uuid();

    ($this->post)("/admin/integrations/{$id}/client", [
        'expected_version' => $version, 'client_id' => 'ventcookie',
    ], null, $key)->assertRedirect("/admin/integrations/{$id}");

    ($this->post)("/admin/integrations/{$id}/client", [
        'expected_version' => $version, 'client_id' => 'masik',
    ], null, $key)->assertStatus(422);

    expect(DB::table('service_clients')->count())->toBe(1);
});

it('idempotencia-kulcs nélkül nincs írás', function () {
    [$id, $version] = ($this->startAndScope)();

    ($this->post)("/admin/integrations/{$id}/client", [
        'expected_version' => $version, 'client_id' => 'ventcookie',
    ], null, '')->assertStatus(400);

    expect(DB::table('service_clients')->count())->toBe(0);
});

it('az aláírókulcs feltárása: közvetlen JSON, no-store, soha nem auditált vagy idempotencia-tárolt, és csak egyszer', function () {
    [$id, $version] = ($this->startAndScope)();

    ($this->post)("/admin/integrations/{$id}/client", ['expected_version' => $version, 'client_id' => 'ventcookie']);
    ($this->post)("/admin/integrations/{$id}/endpoint", [
        'expected_version' => 3, 'url' => 'https://consumer.test/hooks', 'event_names' => ['subscription.changed'],
    ]);
    $endpointId = (string) DB::table('webhook_endpoints')->where('url', 'https://consumer.test/hooks')->value('id');

    $reveal = ($this->postJson)("/admin/integrations/{$id}/signing-key", ['expected_version' => 4]);
    $reveal->assertOk()->assertJsonStructure(['key', 'keyVersion', 'version']);
    // Symfony's ResponseHeaderBag appends ", private" to any Cache-Control
    // that names neither `public` nor `private` itself when a session
    // cookie is present — `no-store` is still the directive that matters.
    expect((string) $reveal->headers->get('Cache-Control'))->toContain('no-store');

    $expectedKey = app(EndpointSecret::class)->for($endpointId, 1);
    expect($reveal->json('key'))->toBe($expectedKey);

    // The key never reaches the audit trail.
    $auditRow = DB::table('audit_logs')->where('action', 'integration_setup.key_revealed')
        ->where('resource_id', $id)->first();
    expect($auditRow)->not->toBeNull()
        ->and((string) $auditRow->changes)->not->toContain($expectedKey);

    // ...nor the idempotency store: the route runs `idempotency:no-store`.
    $idempotencyRow = DB::table('idempotency_keys')
        ->where('operation', 'like', '%signing-key%')
        ->orderByDesc('created_at')->first();
    expect($idempotencyRow)->not->toBeNull()
        ->and($idempotencyRow->response_body)->toBeNull();

    expect(DB::table('integration_setups')->where('id', $id)->value('state'))->toBe('key_revealed');

    // A second call, the same (now correct) version: already_revealed, 409 —
    // never a second live key.
    ($this->postJson)("/admin/integrations/{$id}/signing-key", ['expected_version' => 5])
        ->assertStatus(409);

    // The REAL replay (SHOULD #1, second review round): a client that sent
    // the first request and never saw the answer — a dropped connection, a
    // timeout — retries with the SAME `expected_version` it always had, 4,
    // not the 5 the row moved to. That must answer `already_revealed` too,
    // not `version_conflict` — a caller told "your version is stale" would
    // reasonably resubmit with the new one and get a second live key.
    ($this->postJson)("/admin/integrations/{$id}/signing-key", ['expected_version' => 4])
        ->assertStatus(409)
        ->assertJsonPath('type', 'https://ventpay.app/problems/integration-setup-key-already-revealed');
});

it('a bérlő-zóna olvasása a reveal ELŐTT történik — egy utólagos hiba nem veszi el a kulcsot válasz nélkül', function () {
    // Security re-review, 2026-10-02: `RevealSigningKeyController` a
    // tenant-zónát (`Tenants::timezone()`) a `revealKey()` hívás UTÁN
    // olvasta — egy ott bedobott kivétel 500-at adott volna, miután a
    // domén már elvégezte az egyetlen, vissza nem fordítható műveletét.
    [$id, $version] = ($this->startAndScope)();

    ($this->post)("/admin/integrations/{$id}/client", ['expected_version' => $version, 'client_id' => 'ventcookie']);
    ($this->post)("/admin/integrations/{$id}/endpoint", [
        'expected_version' => 3, 'url' => 'https://consumer.test/hooks', 'event_names' => ['subscription.changed'],
    ]);

    app()->instance(Tenants::class, new class implements Tenants
    {
        public function timezone(): string
        {
            throw new RuntimeException('tenant lookup failed');
        }

        public function isOffboarded(): bool
        {
            return false;
        }

        public function name(): string
        {
            return 'stub';
        }
    });

    // Proves the 500 below is THIS stub's exception, and not some other
    // failure that happens to also answer 500 (a routing bug, a missing
    // binding): `withoutExceptionHandling()` lets it propagate instead of
    // being turned into a response, so the test can assert on the exact
    // exception class and message.
    $this->withoutExceptionHandling();

    expect(fn () => ($this->postJson)("/admin/integrations/{$id}/signing-key", ['expected_version' => 4]))
        ->toThrow(RuntimeException::class, 'tenant lookup failed');

    $this->withExceptionHandling();

    ($this->postJson)("/admin/integrations/{$id}/signing-key", ['expected_version' => 4])
        ->assertStatus(500);

    // A reveal NEM történt meg — a zóna-olvasás a domén egyetlen
    // visszafordíthatatlan írása ELŐTT bukott el, nem utána.
    expect(DB::table('integration_setups')->where('id', $id)->value('state'))->toBe('endpoint_registered')
        ->and(DB::table('integration_setups')->where('id', $id)->value('signing_key_revealed_at'))->toBeNull();
});

it('a próba BLOKKOL, ha a rontott lábra is 2xx jön — a setup marad key_revealed', function () {
    [$id, $version] = ($this->setupToKeyRevealed)();

    Http::fake(['https://consumer.test/*' => Http::response('', 200)]);

    ($this->post)("/admin/integrations/{$id}/probe", ['expected_version' => $version])
        ->assertRedirect("/admin/integrations/{$id}");

    expect(DB::table('integration_setups')->where('id', $id)->value('state'))->toBe('key_revealed')
        ->and(DB::table('integration_setups')->where('id', $id)->value('probe_outcome'))->toBe('signature_unverified')
        ->and(DB::table('integration_probes')->where('setup_id', $id)->count())->toBe(1);

    // No state actually moved, so no `integration_setup.tested` audit row —
    // only the `probed` one (SHOULD #3, packet 2 review round 2).
    expect(DB::table('audit_logs')->where('action', 'integration_setup.tested')->count())->toBe(0);

    // A retry is simply the same call again, from the same state.
    ($this->post)("/admin/integrations/{$id}/probe", ['expected_version' => $version + 1])
        ->assertRedirect("/admin/integrations/{$id}");

    expect(DB::table('integration_probes')->where('setup_id', $id)->count())->toBe(2);
    expect(DB::table('audit_logs')->where('action', 'integration_setup.tested')->count())->toBe(0);
});

it('egy helyesen ellenőrzött próba átenged, utána awaiting_ventsso, és a complete csak ownernek', function () {
    [$id, $version, $endpointId] = ($this->setupToKeyRevealed)();

    $secret = app(EndpointSecret::class)->for($endpointId, 1);
    Http::fake(function ($request) use ($secret) {
        $parts = explode(',', $request->header('X-VentPay-Signature')[0]);
        $timestamp = (int) substr($parts[0], 2);
        $given = substr($parts[1], 3);
        $expected = WebhookSignature::sign($timestamp, $request->body(), $secret);

        return hash_equals($expected, $given) ? Http::response('', 200) : Http::response('', 400);
    });

    ($this->post)("/admin/integrations/{$id}/probe", ['expected_version' => $version])
        ->assertRedirect("/admin/integrations/{$id}");

    expect(DB::table('integration_setups')->where('id', $id)->value('state'))->toBe('tested')
        ->and(DB::table('integration_setups')->where('id', $id)->value('probe_outcome'))->toBe('passed');

    // The state change itself gets its OWN audit row (SHOULD #3, packet 2
    // review round 2) — not only `integration_setup.probed`'s outcome.
    $testedAudit = DB::table('audit_logs')->where('action', 'integration_setup.tested')->where('resource_id', $id)->first();
    expect($testedAudit)->not->toBeNull();
    $testedChanges = json_decode((string) $testedAudit->changes, true);
    expect($testedChanges)->toEqualCanonicalizing(['from' => 'key_revealed', 'to' => 'tested']);

    $version++;

    ($this->post)("/admin/integrations/{$id}/awaiting", ['expected_version' => $version])
        ->assertRedirect("/admin/integrations/{$id}");
    $version++;

    expect(DB::table('integration_setups')->where('id', $id)->value('state'))->toBe('awaiting_ventsso');

    // `complete`: admin is NOT enough — only `owner`, through
    // `ServiceClients::attestCredential()` itself.
    ($this->post)("/admin/integrations/{$id}/complete", ['expected_version' => $version])
        ->assertForbidden();

    expect(DB::table('integration_setups')->where('id', $id)->value('state'))->toBe('awaiting_ventsso');

    ($this->post)("/admin/integrations/{$id}/complete", ['expected_version' => $version], $this->ownerSession)
        ->assertRedirect("/admin/integrations/{$id}");

    expect(DB::table('integration_setups')->where('id', $id)->value('state'))->toBe('completed')
        ->and(DB::table('service_clients')->where('client_id', 'ventcookie')->value('credential_status'))->toBe('active');
});

it('megszakítás: kötelező indoklás, és ellentételezés — a végpont deaktiválva, a kliens visszavonva', function () {
    [$id, $version] = ($this->startAndScope)();

    ($this->post)("/admin/integrations/{$id}/client", ['expected_version' => $version, 'client_id' => 'ventcookie']);
    ($this->post)("/admin/integrations/{$id}/endpoint", [
        'expected_version' => 3,
        'url' => 'https://consumer.test/hooks',
        'event_names' => ['subscription.changed'],
    ]);

    // Indoklás nélkül nem megy át.
    ($this->post)("/admin/integrations/{$id}/abandon", ['expected_version' => 4])
        ->assertSessionHasErrors('reason', null, 'abandon');

    // Túl rövid indoklás ugyanúgy elutasítva — és NEM kerül vissza a
    // munkamenetbe (NIT, packet 2 review): a szabad szöveg ügyfelet
    // nevezhet meg, és egy flashelt másolat egy helyen több, mint a sor,
    // aminek élnie-halnia kéne vele.
    ($this->post)("/admin/integrations/{$id}/abandon", ['expected_version' => 4, 'reason' => 'rövid'])
        ->assertSessionHasErrors('reason', null, 'abandon');

    expect(session('_old_input.reason') ?? null)->toBeNull();

    ($this->post)("/admin/integrations/{$id}/abandon", [
        'expected_version' => 4,
        'reason' => 'Az ügyfél meggondolta magát, nem kell az integráció.',
    ])->assertRedirect("/admin/integrations/{$id}");

    $row = DB::table('integration_setups')->where('id', $id)->first();
    expect($row->state)->toBe('abandoned')
        ->and($row->abandoned_at)->not->toBeNull()
        ->and($row->abandon_reason)->toBe('Az ügyfél meggondolta magát, nem kell az integráció.');

    expect(DB::table('webhook_endpoints')->where('url', 'https://consumer.test/hooks')->value('active'))->toBeFalsy();
    expect(DB::table('service_clients')->where('client_id', 'ventcookie')->value('revoked_at'))->not->toBeNull();

    // Az audit csak hivatkozást visz, a szöveget nem (HUMAN-QUEUE #72).
    $audit = DB::table('audit_logs')->where('action', 'integration_setup.abandoned')->first();
    expect((string) $audit->changes)->not->toContain('meggondolta')
        ->and((string) $audit->changes)->toContain($id);
});

it('idegen bérlő setupja és egy nem-uuid azonosító: 404', function () {
    [$id] = ($this->startAndScope)();

    $other = Tenant::create(['slug' => 'iw-beta', 'name' => 'Béta Kft.', 'timezone' => 'Europe/Budapest']);
    $otherSession = ($this->sessionAs)(['admin'], $other->id);

    ($this->get)("/admin/integrations/{$id}", $otherSession)->assertNotFound();
    ($this->get)('/admin/integrations/nem-uuid', $this->session)->assertNotFound();
});

it('a setup saját képernyője renderel, a props-okkal — a screens packet 3 saját útvonala', function () {
    [$id, $version, $endpointId] = ($this->setupToKeyRevealed)();

    ($this->get)("/admin/integrations/{$id}")
        ->assertOk()
        ->assertInertia(fn ($page) => $page
            ->component('IntegrationSetup')
            ->where('setup.id', $id)
            ->where('setup.state', 'key_revealed')
            ->where('setup.version', $version)
            ->where('setup.serviceClientId', 'ventcookie')
            ->where('setup.webhookEndpointId', $endpointId)
            ->where('setup.signingKeyVersion', 1)
            // A zárt scope-katalógus és az owner-only részhalmaz a
            // `ServiceScope`-ból jön, nem egy a frontendbe másolt listából
            // (PR #99 review, NIT).
            ->where('scopeCatalogue', ServiceScope::values())
            ->where('ownerOnlyScopes', ServiceScope::ownerOnly())
            // A kulcs maga sosem utazik vissza ide — csak hogy OLVASTÁK, és mikor.
            ->missing('setup.signingKey')
            ->missing('setup.key')
            ->missing('setup.devTokenSample'));
});

it('ütköző customer_ref-előtaggal induló második setup elutasítva, amíg az első folyamatban van', function () {
    ($this->startAndScope)();

    ($this->post)('/admin/integrations', [
        'app_name' => 'ventCookie Másik',
        'customer_ref_prefix' => 'ventcookie',
    ])->assertSessionHasErrors(['start' => 'prefix_taken'], null, 'start');
});

it('owner decision: megszakítás a client lépés után felszabadítja az előtagot, az újraindítás pedig befejeződik — friss client_id-vel', function () {
    // Első kísérlet: eljut a service client regisztrálásáig, aztán feladja.
    $first = ($this->post)('/admin/integrations', [
        'app_name' => 'ventCookie', 'customer_ref_prefix' => 'ventcookie',
    ]);
    $firstId = (string) DB::table('integration_setups')->where('customer_ref_prefix', 'ventcookie')->value('id');

    ($this->post)("/admin/integrations/{$firstId}/scopes", [
        'expected_version' => 1, 'scopes' => ['tokens.read'], 'plan_allow_list' => null,
    ]);
    ($this->post)("/admin/integrations/{$firstId}/client", [
        'expected_version' => 2, 'client_id' => 'ventcookie',
    ]);

    ($this->post)("/admin/integrations/{$firstId}/abandon", [
        'expected_version' => 3, 'reason' => 'Nem jutottunk tovább, újrakezdjük.',
    ])->assertRedirect("/admin/integrations/{$firstId}");

    expect(DB::table('integration_setups')->where('id', $firstId)->value('state'))->toBe('abandoned');
    expect(DB::table('service_clients')->where('client_id', 'ventcookie')->value('revoked_at'))->not->toBeNull();

    // Második kísérlet, UGYANAZZAL az előtaggal — a megszakított setup már
    // nem foglalja (owner decision, 2026-10-01).
    $second = ($this->post)('/admin/integrations', [
        'app_name' => 'ventCookie Újra', 'customer_ref_prefix' => 'ventcookie',
    ]);
    $second->assertRedirect();
    $secondId = (string) Str::after((string) $second->headers->get('Location'), '/admin/integrations/');

    expect($secondId)->not->toBe($firstId);

    ($this->post)("/admin/integrations/{$secondId}/scopes", [
        'expected_version' => 1, 'scopes' => ['tokens.read'], 'plan_allow_list' => null,
    ]);

    // Ugyanazt a client_id-t kéri, mint az első — a régi, visszavont sor
    // SAJÁT client_id-je nem szabadul fel, tehát ennek automatikusan egy
    // friss azonosítót kell kapnia.
    ($this->post)("/admin/integrations/{$secondId}/client", [
        'expected_version' => 2, 'client_id' => 'ventcookie',
    ])->assertRedirect("/admin/integrations/{$secondId}");

    $newClientId = DB::table('integration_setups')->where('id', $secondId)->value('service_client_id');
    expect($newClientId)->not->toBe('ventcookie')
        ->and($newClientId)->toStartWith('ventcookie-');

    expect(DB::table('service_clients')->where('client_id', $newClientId)->value('revoked_at'))->toBeNull();

    ($this->post)("/admin/integrations/{$secondId}/endpoint", [
        'expected_version' => 3,
        'url' => 'https://consumer.test/hooks-restart',
        'event_names' => ['subscription.changed'],
    ]);
    $endpointId = (string) DB::table('webhook_endpoints')->where('url', 'https://consumer.test/hooks-restart')->value('id');

    ($this->postJson)("/admin/integrations/{$secondId}/signing-key", ['expected_version' => 4]);

    $secret = app(EndpointSecret::class)->for($endpointId, 1);
    Http::fake(function ($request) use ($secret) {
        $parts = explode(',', $request->header('X-VentPay-Signature')[0]);
        $timestamp = (int) substr($parts[0], 2);
        $given = substr($parts[1], 3);
        $expected = WebhookSignature::sign($timestamp, $request->body(), $secret);

        return hash_equals($expected, $given) ? Http::response('', 200) : Http::response('', 400);
    });

    ($this->post)("/admin/integrations/{$secondId}/probe", ['expected_version' => 5])
        ->assertRedirect("/admin/integrations/{$secondId}");

    ($this->post)("/admin/integrations/{$secondId}/awaiting", ['expected_version' => 6])
        ->assertRedirect("/admin/integrations/{$secondId}");

    ($this->post)("/admin/integrations/{$secondId}/complete", ['expected_version' => 7], $this->ownerSession)
        ->assertRedirect("/admin/integrations/{$secondId}");

    expect(DB::table('integration_setups')->where('id', $secondId)->value('state'))->toBe('completed');
});

it('egy ÉLŐ client_id-ütközés nem kap friss azonosítót — client_already_registered marad (packet 2 review, 2. kör)', function () {
    active_service_client([
        'client_id' => 'ventcookie',
        'name' => 'Másik app',
        'scopes' => ['tokens.read'],
        'customer_ref_prefix' => 'masik-app',
    ]);

    [$id, $version] = ($this->startAndScope)();

    ($this->post)("/admin/integrations/{$id}/client", [
        'expected_version' => $version, 'client_id' => 'ventcookie',
    ])->assertSessionHasErrors(['wizard' => 'client_already_registered'], null, 'client');

    // Nem próbálkozott "ventcookie-2"-vel sem — az élő ütközés nem ok a
    // próbálkozásra.
    expect(DB::table('service_clients')->where('client_id', 'ventcookie-2')->count())->toBe(0)
        ->and(DB::table('integration_setups')->where('id', $id)->value('state'))->toBe('scoped');
});

it('a client_id maximális hossza 187 — hely marad az ütközés-utótagnak (packet 2 review, 2. kör)', function () {
    [$id, $version] = ($this->startAndScope)();

    ($this->post)("/admin/integrations/{$id}/client", [
        'expected_version' => $version, 'client_id' => str_repeat('a', 188),
    ])->assertSessionHasErrors('client_id', null, 'client');

    ($this->post)("/admin/integrations/{$id}/client", [
        'expected_version' => $version, 'client_id' => str_repeat('a', 187),
    ])->assertRedirect("/admin/integrations/{$id}");

    expect(DB::table('integration_setups')->where('id', $id)->value('service_client_id'))->toBe(str_repeat('a', 187));
});

it('owner decision: start() gyorsan elutasít, ha egy ÉLŐ service client már a kért előtagot birtokolja', function () {
    active_service_client([
        'client_id' => 'ventsign',
        'name' => 'ventSign',
        'scopes' => ['tokens.read'],
        'customer_ref_prefix' => 'ventsign',
    ]);

    ($this->post)('/admin/integrations', [
        'app_name' => 'ventSign Másik', 'customer_ref_prefix' => 'ventsign',
    ])->assertSessionHasErrors(['start' => 'prefix_taken'], null, 'start');

    expect(DB::table('integration_setups')->where('customer_ref_prefix', 'ventsign')->count())->toBe(0);
});

it('owner decision: egy VISSZAVONT service client már nem akadályozza az indítást', function () {
    $client = active_service_client([
        'client_id' => 'ventsign',
        'name' => 'ventSign',
        'scopes' => ['tokens.read'],
        'customer_ref_prefix' => 'ventsign',
    ]);
    DB::table('service_clients')->where('id', $client->id)->update(['revoked_at' => now()]);

    ($this->post)('/admin/integrations', [
        'app_name' => 'ventSign Újra', 'customer_ref_prefix' => 'ventsign',
    ])->assertRedirect();

    expect(DB::table('integration_setups')->where('customer_ref_prefix', 'ventsign')->count())->toBe(1);
});

it('idegen bérlő POST-ja a signing-key és az abandon útvonalra: 404, audit és állapotváltozás nélkül', function () {
    // `setupToKeyRevealed` már valóban feltárta a kulcsot a SAJÁT bérlő
    // munkamenetéből — az itt mért érintetlenség arról szól, hogy az idegen
    // bérlő kísérlete ezen FELÜL semmit nem változtat.
    [$id, $version, $endpointId] = ($this->setupToKeyRevealed)();

    $before = DB::table('integration_setups')->where('id', $id)->first();

    $other = Tenant::create(['slug' => 'iw-gamma', 'name' => 'Gamma Kft.', 'timezone' => 'Europe/Budapest']);
    $otherSession = ($this->sessionAs)(['admin'], $other->id);

    $auditCountBefore = DB::table('audit_logs')->count();

    ($this->postJson)("/admin/integrations/{$id}/signing-key", ['expected_version' => $version], $otherSession)
        ->assertNotFound();

    ($this->post)("/admin/integrations/{$id}/abandon", [
        'expected_version' => $version, 'reason' => 'Idegen bérlőből próbálkozunk.',
    ], $otherSession)->assertNotFound();

    $after = DB::table('integration_setups')->where('id', $id)->first();

    expect(DB::table('audit_logs')->count())->toBe($auditCountBefore)
        ->and($after->state)->toBe($before->state)
        ->and($after->version)->toBe($before->version)
        ->and($after->signing_key_revealed_at)->toBe($before->signing_key_revealed_at)
        ->and($after->abandoned_at)->toBeNull();
});
