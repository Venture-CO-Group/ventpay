<?php

declare(strict_types=1);

use App\Modules\Identity\Infrastructure\Eloquent\ServiceClient;
use App\Modules\Identity\Infrastructure\Tenancy\RequestTenantResolver;
use App\Modules\Platform\Domain\Contracts\TenantContext;
use App\Modules\Platform\Infrastructure\Eloquent\Tenant;
use Illuminate\Support\Facades\Route;
use Tests\Concerns\RefreshesSchema;

uses(RefreshesSchema::class);

beforeEach(function () {
    $this->context = app(TenantContext::class);

    $this->alpha = Tenant::create(['slug' => 'alpha', 'name' => 'Alpha Kft.', 'timezone' => 'Europe/Budapest']);
    $this->beta = Tenant::create(['slug' => 'beta', 'name' => 'Beta GmbH', 'timezone' => 'Europe/Vienna']);

    $this->context->runFor($this->alpha->id, fn () => ServiceClient::create([
        'client_id' => 'ventos',
        'name' => 'ventOS reporting',
        'scopes' => ['reporting.read'],
    ]));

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
