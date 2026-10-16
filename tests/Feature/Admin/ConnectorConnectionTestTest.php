<?php

declare(strict_types=1);

use App\Modules\Admin\Application\AdminScope;
use App\Modules\Admin\Http\Middleware\RequireAdminSession;
use App\Modules\Identity\Domain\SsoIdentity;
use App\Modules\Platform\Domain\Contracts\TenantContext;
use App\Modules\Platform\Domain\Tenancy\Mode;
use App\Modules\Platform\Infrastructure\Eloquent\Tenant;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Tests\Concerns\RefreshesSchema;

uses(RefreshesSchema::class);

/**
 * U8: a connector's "connection test" — a harmless authenticated read, its
 * outcome recorded with a timestamp, audited, rate-limited, `finance` and up,
 * with an Idempotency-Key. Never a credential in the payload, the audit or a
 * log. Nothing here leaves the building: Http is faked and strays prevented.
 */
const SECRET = 'rk_test_connection_test_do_not_leak';

beforeEach(function () {
    Queue::fake();
    Http::preventStrayRequests();
    $this->withoutVite();
    config()->set('ventpay.family.ventsso_issuer', 'https://sso.example');
    config()->set('ventpay.payments.driver', 'stripe');
    config()->set('ventpay.payments.stripe.secret', SECRET);
    config()->set('ventpay.invoicing.driver', 'null');

    $this->tenant = Tenant::create(['slug' => 'con-test', 'name' => 'Alpha Kft.', 'timezone' => 'Europe/Budapest']);
    app(TenantContext::class)->bind($this->tenant->id, Mode::Test);

    $this->gatewayId = (string) Str::uuid();
    DB::table('gateway_accounts')->insert([
        'id' => $this->gatewayId, 'tenant_id' => $this->tenant->id, 'provider' => 'stripe',
        'external_account_id' => 'acct_1Oq1aB2eZvKYlo2C', 'livemode' => false, 'credential_source' => 'env',
        'webhook_endpoint_id' => 'we_1Oq1aB2eZvKYlo2C', 'display_name' => 'Alpha sandbox',
        'created_at' => now(), 'updated_at' => now(),
    ]);

    $this->invoicerId = (string) Str::uuid();
    DB::table('invoicer_accounts')->insert([
        'id' => $this->invoicerId, 'tenant_id' => $this->tenant->id, 'provider' => 'null',
        'active' => true, 'display_name' => 'Null számlázó', 'created_at' => now(), 'updated_at' => now(),
    ]);

    $this->sessionAs = fn (string $role): array => [
        RequireAdminSession::SIGNED_IN_AT => time(), RequireAdminSession::SESSION_KEY => new SsoIdentity('sso-anna', roles: [$role]),
        AdminScope::SESSION_KEY => $this->tenant->id,
    ];

    $this->test = fn (string $path, string $role = 'owner', ?string $key = null) => $this
        ->withSession(($this->sessionAs)($role))
        ->withHeader('Idempotency-Key', $key ?? (string) Str::uuid())
        ->post($path);

    $this->gatewayRow = fn () => DB::table('gateway_accounts')->where('id', $this->gatewayId)->first();
});

it('sikeres gateway-teszt: rögzíti az eredményt és a verified_at-et, auditálja', function () {
    Http::fake(['api.stripe.com/v1/account' => Http::response(['id' => 'acct_1Oq1aB2eZvKYlo2C', 'object' => 'account'])]);

    ($this->test)("/admin/connectors/gateways/{$this->gatewayId}/test")->assertRedirect('/admin/connectors');

    $row = ($this->gatewayRow)();
    expect($row->last_check_outcome)->toBe('ok')
        ->and($row->verified_at)->not->toBeNull()
        ->and($row->last_checked_at)->not->toBeNull();

    $audit = DB::table('audit_logs')->where('action', 'gateway_account.connection_tested')->first();
    expect($audit)->not->toBeNull()
        ->and(json_decode((string) $audit->changes, true))->toEqual(['provider' => 'stripe', 'outcome' => 'ok']);

    // GET, authenticated, and nothing created.
    Http::assertSent(fn (Request $r): bool => $r->method() === 'GET' && $r->url() === 'https://api.stripe.com/v1/account');
});

it('hitelesítési hiba: auth_failed, a korábbi verified_at megmarad', function () {
    $earlier = now()->subDay()->startOfSecond();
    DB::table('gateway_accounts')->where('id', $this->gatewayId)->update(['verified_at' => $earlier]);
    Http::fake(['api.stripe.com/v1/account' => Http::response(['error' => ['type' => 'authentication_error', 'message' => 'Invalid API Key provided: '.SECRET]], 401)]);

    ($this->test)("/admin/connectors/gateways/{$this->gatewayId}/test")->assertRedirect('/admin/connectors');

    $row = ($this->gatewayRow)();
    expect($row->last_check_outcome)->toBe('auth_failed')
        ->and($row->last_checked_at)->not->toBeNull()
        ->and(Carbon::parse((string) $row->verified_at)->equalTo($earlier))->toBeTrue();
});

it('a szolgáltató nem elérhető: unavailable (5xx, HTML, időtúllépés)', function (callable $fake) {
    Http::fake(['api.stripe.com/v1/account' => $fake]);

    ($this->test)("/admin/connectors/gateways/{$this->gatewayId}/test")->assertRedirect('/admin/connectors');

    expect(($this->gatewayRow)()->last_check_outcome)->toBe('unavailable')
        ->and(($this->gatewayRow)()->verified_at)->toBeNull();
})->with([
    'json 500' => [fn () => Http::response(['error' => ['type' => 'api_error']], 500)],
    'html 502' => [fn () => Http::response('<html>Bad gateway</html>', 502)],
    'timeout' => [fn () => fn () => throw new ConnectionException('timed out')],
]);

it('nincs fiók a világban: a másik világ fiókját nem érinti, nincs hívás', function () {
    $live = (string) Str::uuid();
    DB::table('gateway_accounts')->insert([
        'id' => $live, 'tenant_id' => $this->tenant->id, 'provider' => 'stripe',
        'external_account_id' => 'acct_live', 'livemode' => true, 'credential_source' => 'env',
        'display_name' => 'Alpha live', 'created_at' => now(), 'updated_at' => now(),
    ]);

    ($this->test)("/admin/connectors/gateways/{$live}/test")->assertRedirect('/admin/connectors');

    expect(DB::table('gateway_accounts')->where('id', $live)->value('last_check_outcome'))->toBeNull();
    Http::assertNothingSent();
});

it('az invoicer-teszt: ártalmatlan lekérdezés, rögzítve és auditálva', function () {
    ($this->test)("/admin/connectors/invoicers/{$this->invoicerId}/test")->assertRedirect('/admin/connectors');

    $row = DB::table('invoicer_accounts')->where('id', $this->invoicerId)->first();
    expect($row->last_check_outcome)->toBe('ok')
        ->and($row->verified_at)->not->toBeNull()
        ->and(DB::table('audit_logs')->where('action', 'invoicer_account.connection_tested')->count())->toBe(1);
});

it('az FX-teszt a legfrissebb árfolyam korát olvassa — friss ok, régi stale, nincs forrás not_configured', function () {
    config()->set('ventpay.fx.provider', 'mnb');
    config()->set('ventpay.fx.max_stale_days', 3);

    ($this->test)('/admin/connectors/fx/test')->assertRedirect('/admin/connectors');
    expect(DB::table('audit_logs')->where('action', 'fx_source.connection_tested')->count())->toBe(1);
    $audit = json_decode((string) DB::table('audit_logs')->where('action', 'fx_source.connection_tested')->value('changes'), true);
    expect($audit['outcome'])->toBe('stale');

    DB::table('fx_rates')->insert([
        'id' => (string) Str::uuid(), 'currency' => 'EUR', 'unit' => 1, 'rate' => '395.12', 'quote_date' => now()->subDay()->toDateString(),
        'source' => 'mnb', 'fetched_at' => now(), 'created_at' => now(), 'updated_at' => now(),
    ]);
    $page = $this->withSession(($this->sessionAs)('owner'))->get('/admin/connectors')->viewData('page')['props']['fx'];
    expect($page['outcome'])->toBe('ok')->and($page['ageDays'])->toBe(1);

    config()->set('ventpay.fx.provider', 'null');
    $page = $this->withSession(($this->sessionAs)('owner'))->get('/admin/connectors')->viewData('page')['props']['fx'];
    expect($page['outcome'])->toBe('not_configured');
});

it('jogosultság: finance és owner futtathat, support, readonly és bejelentkezetlen nem', function () {
    Http::fake(['api.stripe.com/v1/account' => Http::response(['id' => 'acct_x'])]);
    $path = "/admin/connectors/gateways/{$this->gatewayId}/test";

    ($this->test)($path, 'readonly')->assertForbidden();
    ($this->test)($path, 'support')->assertForbidden();
    expect(($this->gatewayRow)()->last_checked_at)->toBeNull();

    ($this->test)($path, 'finance')->assertRedirect('/admin/connectors');
    ($this->test)($path, 'owner')->assertRedirect('/admin/connectors');

    $this->flushSession();
    $this->withHeader('Idempotency-Key', (string) Str::uuid())->post($path)->assertStatus(401);
});

it('Idempotency-Key nélkül nincs teszt', function () {
    Http::fake();

    $this->withSession(($this->sessionAs)('owner'))->post("/admin/connectors/gateways/{$this->gatewayId}/test")->assertStatus(400);

    Http::assertNothingSent();
});

it('ugyanaz az Idempotency-Key nem hív újra a szolgáltatóhoz', function () {
    Http::fake(['api.stripe.com/v1/account' => Http::response(['id' => 'acct_x'])]);
    $key = (string) Str::uuid();

    ($this->test)("/admin/connectors/gateways/{$this->gatewayId}/test", 'owner', $key)->assertRedirect();
    ($this->test)("/admin/connectors/gateways/{$this->gatewayId}/test", 'owner', $key)->assertRedirect();

    Http::assertSentCount(1);
});

it('sebességkorlát: a limit felett 429, és nincs további hívás', function () {
    config()->set('ventpay.api.admin_connection_test_rate_limit_per_minute', 2);
    Http::fake(['api.stripe.com/v1/account' => Http::response(['id' => 'acct_x'])]);
    $path = "/admin/connectors/gateways/{$this->gatewayId}/test";

    ($this->test)($path)->assertRedirect();
    ($this->test)($path)->assertRedirect();
    ($this->test)($path)->assertStatus(429);

    Http::assertSentCount(2);
});

it('titok sehol: sem a lap propjaiban, sem az auditban, sem az átirányításban', function () {
    Http::fake(['api.stripe.com/v1/account' => Http::response(['error' => ['type' => 'authentication_error', 'message' => 'Invalid API Key provided: '.SECRET]], 401)]);

    $response = ($this->test)("/admin/connectors/gateways/{$this->gatewayId}/test");

    $page = $this->withSession(($this->sessionAs)('owner') + ['connectorTested' => ['kind' => 'gateway', 'id' => $this->gatewayId, 'outcome' => 'auth_failed']])
        ->get('/admin/connectors')->assertOk()->viewData('page');

    $everything = json_encode($page, JSON_THROW_ON_ERROR)
        .json_encode(DB::table('audit_logs')->get()->all(), JSON_THROW_ON_ERROR)
        .$response->headers->get('Location');

    expect($everything)->not->toContain(SECRET)->not->toContain('rk_test')->not->toContain('acct_1Oq1')->not->toContain('we_1Oq');
    expect($page['props']['tested'])->toBe(['kind' => 'gateway', 'id' => $this->gatewayId, 'outcome' => 'auth_failed']);
});

it('a stop-történet fiókonként, párosítva szerepel a panelen', function () {
    DB::table('gateway_account_stops')->insert([
        ['id' => (string) Str::uuid(), 'tenant_id' => $this->tenant->id, 'gateway_account_id' => $this->gatewayId, 'event' => 'stopped', 'occurred_at' => '2026-10-01 10:00:00', 'created_at' => now(), 'updated_at' => now()],
        ['id' => (string) Str::uuid(), 'tenant_id' => $this->tenant->id, 'gateway_account_id' => $this->gatewayId, 'event' => 'resumed', 'occurred_at' => '2026-10-03 10:00:00', 'created_at' => now(), 'updated_at' => now()],
        ['id' => (string) Str::uuid(), 'tenant_id' => $this->tenant->id, 'gateway_account_id' => $this->gatewayId, 'event' => 'stopped', 'occurred_at' => '2026-10-10 10:00:00', 'created_at' => now(), 'updated_at' => now()],
    ]);

    $props = $this->withSession(($this->sessionAs)('owner'))->get('/admin/connectors')->viewData('page')['props'];

    expect($props['gateways'][0]['stops'])->toBe([
        ['stoppedAt' => '2026-10-01', 'resumedAt' => '2026-10-03'],
        ['stoppedAt' => '2026-10-10', 'resumedAt' => null],
    ])->and($props['world'])->toBe('test')->and($props['family'])->toBe(['ventmail' => false, 'ventvault' => false]);
});
