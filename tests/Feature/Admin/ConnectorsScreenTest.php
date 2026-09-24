<?php

declare(strict_types=1);

use App\Modules\Admin\Application\AdminScope;
use App\Modules\Admin\Http\Middleware\RequireAdminSession;
use App\Modules\Identity\Domain\SsoIdentity;
use App\Modules\Platform\Domain\Contracts\TenantContext;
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
    app(TenantContext::class)->bind($this->tenant->id);

    $this->sessionAs = fn (string $role): array => [
        RequireAdminSession::SESSION_KEY => new SsoIdentity('sso-anna', roles: [$role]),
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
        'displayName' => 'Alpha sandbox',
        'livemode' => false,
        // Where the credential comes from — the environment, until #22.
        'credentialSource' => 'env',
        'webhookConfigured' => true,
        'verifiedAt' => null,
    ]]);

    // The provider's own identifiers stay in the database: the payments
    // screen does the same with `pi_…`, and nothing here needs them.
    $body = json_encode($props, JSON_THROW_ON_ERROR);
    expect($body)->not->toContain('acct_')->not->toContain('we_1Oq');
});

it('az invoicer-fiókokat mutatja, és hogy melyik az aktív — bérlőnként pontosan egy', function () {
    $active = ($this->invoicer)($this->tenant->id);
    $old = ($this->invoicer)($this->tenant->id, ['active' => false, 'provider' => 'null', 'display_name' => 'Régi']);

    $invoicers = $this->withSession($this->session)->get('/admin/connectors')->viewData('page')['props']['invoicers'];

    expect(array_column($invoicers, 'active', 'id'))->toBe([$active => true, $old => false])
        ->and(array_keys($invoicers[0]))->toEqualCanonicalizing(['id', 'provider', 'displayName', 'active']);
});

it('az éles kapcsolókat mutatja, a környezeti változó nevével — mind a hetet', function () {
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
    ]);
});

it('a kapcsoló csak akkor „be", ha pontosan true — a nem üres sztring nem az', function () {
    config()->set('ventpay.live.fx', 'off');

    $switches = $this->withSession($this->session)->get('/admin/connectors')->viewData('page')['props']['switches'];

    expect(array_column($switches, 'on', 'env')['FX_LIVE'])->toBeFalse();
});

it('a fizetési és a számlázó drivert is mutatja — egy bekapcsolt kapcsoló null driverrel nem mozgat pénzt', function () {
    config()->set('ventpay.payments.driver', 'null');
    config()->set('ventpay.invoicing.driver', 'szamlazzhu');

    $drivers = $this->withSession($this->session)->get('/admin/connectors')->viewData('page')['props']['drivers'];

    expect($drivers)->toBe(['payments' => 'null', 'invoicing' => 'szamlazzhu']);
});

it('egy másik bérlő fiókjai nem látszanak', function () {
    $other = Tenant::create(['slug' => 'con-beta', 'name' => 'Béta Kft.', 'timezone' => 'Europe/Budapest']);
    app(TenantContext::class)->bind($other->id);
    ($this->gateway)($other->id);
    ($this->invoicer)($other->id);
    app(TenantContext::class)->bind($this->tenant->id);

    $props = $this->withSession($this->session)->get('/admin/connectors')->viewData('page')['props'];

    expect($props['gateways'])->toBe([])->and($props['invoicers'])->toBe([]);
});

it('csak az owner látja', function () {
    foreach (['readonly', 'support', 'finance', 'admin'] as $role) {
        $this->withSession(($this->sessionAs)($role))->get('/admin/connectors')->assertForbidden();
    }

    $this->withSession($this->session)->get('/admin/connectors')->assertOk();
});

it('a connectorok alatt nincs író útvonal', function () {
    $writes = collect(app('router')->getRoutes()->getRoutes())
        ->filter(fn ($route) => str_starts_with($route->uri(), 'admin/connectors'))
        ->filter(fn ($route) => array_intersect(['POST', 'PUT', 'PATCH', 'DELETE'], $route->methods()) !== [])
        ->all();

    expect($writes)->toBe([]);
});

it('bérlő nélkül a kapcsolók látszanak, a fiókok nem', function () {
    $props = $this->withSession([
        RequireAdminSession::SESSION_KEY => new SsoIdentity('sso-anna', roles: ['owner']),
    ])->get('/admin/connectors')->assertOk()->viewData('page')['props'];

    expect($props['tenant'])->toBeNull()
        ->and($props['gateways'])->toBe([])
        ->and($props['switches'])->toHaveCount(7);
});
