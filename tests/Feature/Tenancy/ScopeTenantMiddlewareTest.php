<?php

declare(strict_types=1);

use App\Modules\Identity\Infrastructure\Tenancy\RequestTenantResolver;
use App\Modules\Platform\Domain\Contracts\TenantContext;
use App\Modules\Platform\Domain\Tenancy\Mode;
use App\Modules\Platform\Infrastructure\Eloquent\Tenant;
use Illuminate\Support\Facades\Route;
use Tests\Concerns\RefreshesSchema;

uses(RefreshesSchema::class);

beforeEach(function () {
    $this->context = app(TenantContext::class);

    $this->alpha = Tenant::create(['slug' => 'alpha', 'name' => 'Alpha Kft.', 'timezone' => 'Europe/Budapest']);
    $this->beta = Tenant::create(['slug' => 'beta', 'name' => 'Beta GmbH', 'timezone' => 'Europe/Vienna']);

    $this->context->runFor($this->alpha->id, fn () => active_service_client([
        'client_id' => 'ventos',
        'name' => 'ventOS reporting',
        'scopes' => ['reporting.read'],
    ]), Mode::Test);

    // Routes the middleware can be measured on; the real /v1 surface is M1.
    Route::middleware('tenant.scope')->get('/_test/tenant', fn () => [
        'tenant' => app(TenantContext::class)->id(),
    ]);

    Route::middleware('tenant.scope')->get('/_test/tenant/{tenant}', fn (string $tenant) => [
        'tenant' => $tenant,
    ]);

    // A person's request arrives through the web group, which is what starts a
    // session; a family application's arrives with a token and no session.
    Route::middleware(['web', 'tenant.scope'])->get('/_test/tenant-session', fn () => [
        'tenant' => app(TenantContext::class)->id(),
    ]);
});

function scoped_service_token(string $tenantId, string $client = 'ventos'): string
{
    return 'dev.'.base64_encode((string) json_encode([
        'aud' => 'ventpay',
        'azp' => $client,
        'tenant_id' => $tenantId,
        'scope' => 'reporting.read',
    ]));
}

it('a service token tenantját kötí be', function () {
    $this->withToken(scoped_service_token($this->alpha->id))
        ->getJson('/_test/tenant')
        ->assertOk()
        ->assertJson(['tenant' => $this->alpha->id]);
});

it('a session tenantját köti be', function () {
    $this->withSession([RequestTenantResolver::SESSION_KEY => $this->beta->id])
        ->getJson('/_test/tenant-session')
        ->assertOk()
        ->assertJson(['tenant' => $this->beta->id]);
});

it('hitelesítés nélkül 401', function () {
    $this->getJson('/_test/tenant')->assertUnauthorized();
});

it('érvénytelen service token esetén 401, nem 500', function () {
    $this->withToken('dev.'.base64_encode('{}'))
        ->getJson('/_test/tenant')
        ->assertUnauthorized();
});

it('idegen tenant az útvonalon 404, nem 403', function () {
    $this->withToken(scoped_service_token($this->alpha->id))
        ->getJson('/_test/tenant/'.$this->beta->id)
        ->assertNotFound();
});

it('a saját tenant az útvonalon rendben', function () {
    $this->withToken(scoped_service_token($this->alpha->id))
        ->getJson('/_test/tenant/'.$this->alpha->id)
        ->assertOk();
});

it('a kérés után nem marad kötött tenant', function () {
    $this->withToken(scoped_service_token($this->alpha->id))->getJson('/_test/tenant')->assertOk();

    expect(app(TenantContext::class)->has())->toBeFalse();
});

/*
 * U2b (ADR 0004 §7, §10): a /v1 hívó módja a service client hitelesítő
 * adatáé — a Stripe-kulcs mintáján —, soha nem a kérésé. Éles kliens
 * kikapcsolt PAYMENTS_LIVE mellett olvashat (üres világot), de nem írhat.
 */
function mode_route(): void
{
    Route::middleware('tenant.scope')->get('/_test/mode', fn () => ['mode' => app(TenantContext::class)->mode()->value]);
    Route::middleware('tenant.scope')->post('/_test/mode', fn () => ['mode' => app(TenantContext::class)->mode()->value]);
}

function live_client(string $tenantId): void
{
    app(TenantContext::class)->runFor($tenantId, fn () => active_service_client([
        'client_id' => 'ventos-live',
        'name' => 'ventOS reporting (live)',
        'scopes' => ['reporting.read'],
        'livemode' => true,
    ]), Mode::Test);
}

it('a teszt kliens a teszt világot köti be', function () {
    mode_route();

    $this->withToken(scoped_service_token($this->alpha->id))
        ->getJson('/_test/mode')
        ->assertOk()
        ->assertJson(['mode' => 'test']);
});

it('az éles kliens az éles világot köti be, és kikapcsolt PAYMENTS_LIVE mellett is olvashat', function () {
    config()->set('ventpay.live.payments', false);
    mode_route();
    live_client($this->alpha->id);

    $this->withToken(scoped_service_token($this->alpha->id, 'ventos-live'))
        ->getJson('/_test/mode')
        ->assertOk()
        ->assertJson(['mode' => 'live']);
});

it('az éles kliens írása kikapcsolt PAYMENTS_LIVE mellett 409 live-mode-unavailable', function () {
    config()->set('ventpay.live.payments', false);
    mode_route();
    live_client($this->alpha->id);

    $this->withToken(scoped_service_token($this->alpha->id, 'ventos-live'))
        ->postJson('/_test/mode')
        ->assertStatus(409)
        ->assertJsonPath('type', fn (string $type): bool => str_ends_with($type, 'live-mode-unavailable'));
});

it('bekapcsolt PAYMENTS_LIVE mellett az éles kliens írhat az éles világba', function () {
    config()->set('ventpay.live.payments', true);
    mode_route();
    live_client($this->alpha->id);

    $this->withToken(scoped_service_token($this->alpha->id, 'ventos-live'))
        ->postJson('/_test/mode')
        ->assertOk()
        ->assertJson(['mode' => 'live']);
});

it('a session-hívó a telepítés világát kapja', function () {
    Route::middleware(['web', 'tenant.scope'])->get('/_test/mode-session', fn () => ['mode' => app(TenantContext::class)->mode()->value]);

    config()->set('ventpay.live.payments', false);
    $this->withSession([RequestTenantResolver::SESSION_KEY => $this->beta->id])
        ->getJson('/_test/mode-session')
        ->assertOk()
        ->assertJson(['mode' => 'test']);
});
