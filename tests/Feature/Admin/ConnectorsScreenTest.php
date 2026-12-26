<?php

declare(strict_types=1);

use App\Modules\Admin\Application\AdminScope;
use App\Modules\Admin\Http\Middleware\RequireAdminSession;
use App\Modules\Identity\Domain\SsoIdentity;
use App\Modules\Platform\Domain\Contracts\TenantContext;
use App\Modules\Platform\Domain\Tenancy\Mode;
use App\Modules\Platform\Infrastructure\Eloquent\Tenant;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Tests\Concerns\RefreshesSchema;

uses(RefreshesSchema::class);

/**
 * A connector-képernyő (specifikáció 20.1, 2.4): gateway-fiókok, az invoicer,
 * az éles kapcsolók. CSAK OLVASÁS, és `owner` szerepkör — a spec szerint a
 * connectorok és az éles kapcsolók a super_admin-éi.
 *
 * TITKOT NEM MUTAT, mert nincs mit: a hitelesítők env-ből jönnek, amíg a
 * `@venture/kms` nem él (HUMAN-QUEUE #22). A képernyő ezt KIMONDJA — a
 * hitelesítő forrását mutatja, nem egy üres „titok" mezőt.
 *
 * Az éles kapcsolók CSAK KIJELZÉS: kódból billenteni tilos (kilencedik tiltás).
 * A képernyőn nincs vezérlő, és az útvonalak között sincs írás.
 */
beforeEach(function () {
    Queue::fake();
    $this->withoutVite();
    config()->set('ventpay.family.ventsso_issuer', 'https://sso.example');

    $this->tenant = Tenant::create(['slug' => 'con-alpha', 'name' => 'Alpha Kft.', 'timezone' => 'Europe/Budapest']);
    app(TenantContext::class)->bind($this->tenant->id, Mode::Test);

    $this->sessionAs = fn (string $role): array => [
        RequireAdminSession::SIGNED_IN_AT => time(), RequireAdminSession::SESSION_KEY => new SsoIdentity('sso-anna', roles: [$role]),
        AdminScope::SESSION_KEY => $this->tenant->id,
    ];
    $this->session = ($this->sessionAs)('owner');

    $this->gateway = function (string $tenantId, array $overrides = []): string {
        $id = (string) Str::uuid();
        DB::table('gateway_accounts')->insert($overrides + [
            'id' => $id,
            'tenant_id' => $tenantId,
            'provider' => 'stripe',
            'external_account_id' => 'acct_1Oq1aB2eZvKYlo2C',
            'livemode' => false,
            'credential_source' => 'env',
            'webhook_endpoint_id' => 'we_1Oq1aB2eZvKYlo2C',
            'display_name' => 'Alpha sandbox',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        return $id;
    };

    $this->invoicer = function (string $tenantId, array $overrides = []): string {
        $id = (string) Str::uuid();
        DB::table('invoicer_accounts')->insert($overrides + [
            'id' => $id, 'tenant_id' => $tenantId, 'provider' => 'szamlazzhu',
            'active' => true, 'display_name' => 'Számlázz.hu', 'created_at' => now(), 'updated_at' => now(),
        ]);

        return $id;
    };
});

it('a gateway-fiókokat mutatja, a szolgáltató azonosítói és titok nélkül', function () {
    $id = ($this->gateway)($this->tenant->id);

    $props = $this->withSession($this->session)->get('/admin/connectors')->assertOk()->viewData('page')['props'];

    expect($props['gateways'])->toBe([[
        'id' => $id,
        'provider' => 'stripe',
        // The tenant's chosen gateway for this world (2026-11-01).
        'active' => false,
        'displayName' => 'Alpha sandbox',
        'livemode' => false,
        // Where the credential comes from — the environment, until #22.
        'credentialSource' => 'env',
        'webhookConfigured' => true,
        'verifiedAt' => null,
        // UI v2 U8: the last connection test, and the stop history.
        'lastCheckedAt' => null,
        'lastCheckOutcome' => null,
        'stops' => [],
        // HUMAN-QUEUE #71 (b): the owner's switch for new charges.
        'newChargesStoppedAt' => null,
        'newChargesStoppedReason' => null,
    ]]);

    // The provider's own identifiers stay in the database: the payments
    // screen does the same with `pi_…`, and nothing here needs them.
    $body = json_encode($props, JSON_THROW_ON_ERROR);
    expect($body)->not->toContain('acct_')->not->toContain('we_1Oq');
});

it('az invoicer-fiókokat mutatja, és hogy melyik az aktív — bérlőnként legfeljebb egy', function () {
    $active = ($this->invoicer)($this->tenant->id);
    $old = ($this->invoicer)($this->tenant->id, ['active' => false, 'provider' => 'null', 'display_name' => 'Régi']);

    $invoicers = $this->withSession($this->session)->get('/admin/connectors')->viewData('page')['props']['invoicers'];

    expect(array_column($invoicers, 'active', 'id'))->toBe([$active => true, $old => false])
        ->and(array_keys($invoicers[0]))->toEqualCanonicalizing(['id', 'provider', 'displayName', 'active', 'livemode', 'verifiedAt', 'lastCheckedAt', 'lastCheckOutcome']);
});

it('az éles kapcsolókat mutatja, a környezeti változó nevével — mind a nyolcat', function () {
    config()->set('ventpay.live.payments', true);

    $switches = $this->withSession($this->session)->get('/admin/connectors')->viewData('page')['props']['switches'];

    expect(array_column($switches, 'on', 'env'))->toBe([
        'PAYMENTS_LIVE' => true,
        'INVOICING_LIVE' => false,
        'FX_LIVE' => false,
        'LEDGER_AUTHORITATIVE' => false,
        'VENTVAULT_ENABLED' => false,
        'VENTMAIL_ENABLED' => false,
        'FACILITATOR_LIVE' => false,
        'CONNECT_LIVE' => false,
        'INVOICING_MERCHANT_LIVE' => false,
        'WIZARD_ENABLED' => false,
    ]);
});

it('minden kapcsoló a SAJÁT beállítását olvassa — egyet bekapcsolva csak az az egy „be”', function (string $env, string $key) {
    foreach (['payments', 'invoicing', 'fx', 'ledger_authoritative', 'facilitator', 'connect', 'wizard'] as $live) {
        config()->set("ventpay.live.{$live}", false);
    }
    config()->set('ventpay.family.ventvault_enabled', false);
    config()->set('ventpay.family.ventmail_enabled', false);
    config()->set($key, true);

    $switches = $this->withSession($this->session)->get('/admin/connectors')->viewData('page')['props']['switches'];

    expect(array_keys(array_filter(array_column($switches, 'on', 'env'))))->toBe([$env]);
})->with([
    ['PAYMENTS_LIVE', 'ventpay.live.payments'],
    ['INVOICING_LIVE', 'ventpay.live.invoicing'],
    ['FX_LIVE', 'ventpay.live.fx'],
    ['LEDGER_AUTHORITATIVE', 'ventpay.live.ledger_authoritative'],
    ['VENTVAULT_ENABLED', 'ventpay.family.ventvault_enabled'],
    ['VENTMAIL_ENABLED', 'ventpay.family.ventmail_enabled'],
    ['FACILITATOR_LIVE', 'ventpay.live.facilitator'],
    ['CONNECT_LIVE', 'ventpay.live.connect'],
    ['WIZARD_ENABLED', 'ventpay.live.wizard'],
]);

it('a kapcsoló csak akkor „be", ha pontosan true — a nem üres sztring nem az', function () {
    config()->set('ventpay.live.fx', 'off');

    $switches = $this->withSession($this->session)->get('/admin/connectors')->viewData('page')['props']['switches'];

    expect(array_column($switches, 'on', 'env')['FX_LIVE'])->toBeFalse();
});

it('a fizetési és a számlázó drivert is mutatja — egy bekapcsolt kapcsoló null driverrel nem mozgat pénzt', function () {
    config()->set('ventpay.payments.driver', 'null');
    config()->set('ventpay.invoicing.driver', 'szamlazz');

    $drivers = $this->withSession($this->session)->get('/admin/connectors')->viewData('page')['props']['drivers'];

    expect($drivers)->toBe(['payments' => 'null', 'invoicing' => 'szamlazz']);
});

it('egy ismeretlen driver-érték nem megy ki szó szerint — lehet, hogy rossz sorba másolt kulcs', function () {
    config()->set('ventpay.payments.driver', 'pasted-into-the-wrong-line-value');
    config()->set('ventpay.invoicing.driver', 'postgres://user:pw@db/x');

    $response = $this->withSession($this->session)->get('/admin/connectors');

    expect($response->viewData('page')['props']['drivers'])->toBe(['payments' => 'unknown', 'invoicing' => 'unknown'])
        ->and($response->getContent())->not->toContain('pasted-into-the-wrong-line')->not->toContain('postgres://');
});

it('a munkamenet bérlőjét olvassa, nem a kérés környezetébe kötöttet', function () {
    $beta = Tenant::create(['slug' => 'con-gamma', 'name' => 'Gamma Kft.', 'timezone' => 'Europe/Budapest']);
    app(TenantContext::class)->bind($beta->id, Mode::Test);
    $betaGateway = ($this->gateway)($beta->id, ['display_name' => 'Gamma sandbox']);
    app(TenantContext::class)->bind($this->tenant->id, Mode::Test);
    ($this->gateway)($this->tenant->id);

    // Ambient: alpha. Session: gamma. The screen must show gamma's account.
    $props = $this->withSession([
        RequireAdminSession::SIGNED_IN_AT => time(), RequireAdminSession::SESSION_KEY => new SsoIdentity('sso-anna', roles: ['owner']),
        AdminScope::SESSION_KEY => $beta->id,
    ])->get('/admin/connectors')->viewData('page')['props'];

    expect(array_column($props['gateways'], 'id'))->toBe([$betaGateway]);
});

it('egy másik bérlő fiókjai nem látszanak', function () {
    $other = Tenant::create(['slug' => 'con-beta', 'name' => 'Béta Kft.', 'timezone' => 'Europe/Budapest']);
    app(TenantContext::class)->bind($other->id, Mode::Test);
    ($this->gateway)($other->id);
    ($this->invoicer)($other->id);

    // The ambient binding stays on the OTHER tenant: the screen must bind the
    // session's tenant itself, not inherit whatever the request carried.
    $props = $this->withSession($this->session)->get('/admin/connectors')->viewData('page')['props'];

    expect($props['gateways'])->toBe([])->and($props['invoicers'])->toBe([]);
});

it('a finance és fölötte látja; a readonly és a support nem', function () {
    foreach (['readonly', 'support'] as $role) {
        $this->withSession(($this->sessionAs)($role))->get('/admin/connectors')->assertForbidden();
    }

    foreach (['finance', 'admin', 'owner'] as $role) {
        $this->withSession(($this->sessionAs)($role))->get('/admin/connectors')->assertOk();
    }
});

it('canManage csak az ownernek igaz — a finance csak olvas és tesztel', function () {
    ($this->gateway)($this->tenant->id);

    foreach (['finance' => false, 'admin' => false, 'owner' => true] as $role => $can) {
        $props = $this->withSession(($this->sessionAs)($role))->get('/admin/connectors')->assertOk()->viewData('page')['props'];

        expect($props['canManage'])->toBe($can);
    }
});

it('a connectorok alatt PONTOSAN a tulajdonos írásai és a tesztek vannak — élő kapcsolót egyik sem billent', function () {
    // A képernyő a HUMAN-QUEUE #71 döntéséig csak olvasott. Azóta a gateway új
    // terhelései leállíthatók/visszaengedhetők, és a számlázófiók váltható
    // (tulajdonosi döntés, 2026-09-28) — más írás nincs, és élő kapcsoló
    // (`*_LIVE`) sosem billen innen.
    $writes = collect(app('router')->getRoutes()->getRoutes())
        ->filter(fn ($route) => str_starts_with($route->uri(), 'admin/connectors'))
        ->filter(fn ($route) => array_intersect(['POST', 'PUT', 'PATCH', 'DELETE'], $route->methods()) !== [])
        ->map(fn ($route): string => $route->uri())
        ->values()
        ->all();

    sort($writes);

    // UI v2 U8 added the three "connection tests" (`/test`): a harmless read
    // each, `finance` and up — they write an outcome, never a switch.
    // M7.8b (ADR 0014, owner decision 2026-12-26) added the owner's write-only
    // secret entry and removal, per account: a sealed key, never a switch.
    expect($writes)->toBe([
        'admin/connectors/fx/test',
        'admin/connectors/gateways/{account}/activate',
        'admin/connectors/gateways/{account}/resume',
        'admin/connectors/gateways/{account}/secret',
        'admin/connectors/gateways/{account}/secret/remove',
        'admin/connectors/gateways/{account}/stop',
        'admin/connectors/gateways/{account}/test',
        'admin/connectors/invoicers/{account}/activate',
        'admin/connectors/invoicers/{account}/secret',
        'admin/connectors/invoicers/{account}/secret/remove',
        'admin/connectors/invoicers/{account}/test',
    ]);
});

it('bérlő nélkül a kapcsolók látszanak, a fiókok nem', function () {
    // An account in the ambient tenant: the no-tenant path must not read it.
    ($this->gateway)($this->tenant->id);

    $props = $this->withSession([
        RequireAdminSession::SIGNED_IN_AT => time(), RequireAdminSession::SESSION_KEY => new SsoIdentity('sso-anna', roles: ['owner']),
    ])->get('/admin/connectors')->assertOk()->viewData('page')['props'];

    expect($props['tenant'])->toBeNull()
        ->and($props['gateways'])->toBe([])
        ->and($props['switches'])->toHaveCount(10);
});

it('ha a bérlőnek csak inaktív invoicere van, azt jelzi: nincs aktív', function () {
    ($this->invoicer)($this->tenant->id, ['active' => false]);

    $props = $this->withSession($this->session)->get('/admin/connectors')->viewData('page')['props'];

    expect($props['invoicers'])->toHaveCount(1)->and($props['hasActiveInvoicer'])->toBeFalse();
});
