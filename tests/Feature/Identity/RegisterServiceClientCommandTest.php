<?php

declare(strict_types=1);

use App\Modules\Platform\Domain\Contracts\TenantContext;
use App\Modules\Platform\Domain\Tenancy\Mode;
use App\Modules\Platform\Infrastructure\Eloquent\Tenant;
use Illuminate\Support\Facades\DB;
use Tests\Concerns\RefreshesSchema;

uses(RefreshesSchema::class);

/**
 * Vemoa M3.4 (2026-10-23): the operator's way to record a family app's
 * ventSSO client in ventPay — its scopes, its pinned `customer_ref` prefix —
 * and to attest that the ventSSO credential exists. The integration wizard
 * is the other way, and it is off (WIZARD_ENABLED=false).
 */
beforeEach(function () {
    $this->tenant = Tenant::create(['slug' => 'vemoa', 'name' => 'Vemoa', 'timezone' => 'Europe/Budapest']);
});

function registered_client(string $tenantId): ?object
{
    return app(TenantContext::class)->runFor(
        $tenantId,
        fn () => DB::table('service_clients')->where('client_id', 'vemoa-sso-client')->first(),
        Mode::Test,
    );
}

it('felveszi a klienst a scope-jaival és a rögzített előtaggal, és attesztálja', function () {
    $this->artisan('ventpay:register-service-client', [
        'tenant' => 'vemoa',
        'client_id' => 'vemoa-sso-client',
        '--name' => 'Vemoa',
        '--prefix' => 'vemoa',
        '--scope' => ['subscriptions.read', 'subscriptions.write', 'entitlements.read', 'checkout.write', 'invoices.read'],
        '--attest' => true,
    ])->assertSuccessful();

    $row = registered_client($this->tenant->id);

    expect($row)->not->toBeNull()
        ->and($row->customer_ref_prefix)->toBe('vemoa')
        ->and(json_decode((string) $row->scopes, true))->toBe(['subscriptions.read', 'subscriptions.write', 'entitlements.read', 'checkout.write', 'invoices.read'])
        ->and($row->credential_status)->toBe('active')
        ->and((bool) $row->livemode)->toBeFalse();

    expect(app(TenantContext::class)->runFor($this->tenant->id, fn () => DB::table('audit_logs')
        ->whereIn('action', ['service_client.registered', 'service_client.credential_attested'])->count(), Mode::Test))->toBe(2);
});

it('--attest nélkül a kliens függőben marad: tokenje még nem megy át', function () {
    $this->artisan('ventpay:register-service-client', [
        'tenant' => 'vemoa', 'client_id' => 'vemoa-sso-client', '--name' => 'Vemoa',
        '--prefix' => 'vemoa', '--scope' => ['subscriptions.read'],
    ])->assertSuccessful();

    expect(registered_client($this->tenant->id)->credential_status)->toBe('pending_ventsso');
});

it('előtag nélkül nem vesz fel klienst', function () {
    $this->artisan('ventpay:register-service-client', [
        'tenant' => 'vemoa', 'client_id' => 'vemoa-sso-client', '--name' => 'Vemoa', '--scope' => ['subscriptions.read'],
    ])->assertFailed();

    expect(registered_client($this->tenant->id))->toBeNull();
});

it('ismeretlen scope-ot vagy bérlőt elutasít', function (array $args) {
    $this->artisan('ventpay:register-service-client', array_merge([
        'tenant' => 'vemoa', 'client_id' => 'vemoa-sso-client', '--name' => 'Vemoa', '--prefix' => 'vemoa',
        '--scope' => ['subscriptions.read'],
    ], $args))->assertFailed();

    expect(registered_client($this->tenant->id))->toBeNull();
})->with([
    'unknown scope' => [['--scope' => ['payments.write']]],
    'unknown tenant' => [['tenant' => 'nobody']],
]);

it('egy már felvett, függő kliens --attest-tel újrafuttatva attesztálódik', function () {
    $this->artisan('ventpay:register-service-client', [
        'tenant' => 'vemoa', 'client_id' => 'vemoa-sso-client', '--name' => 'Vemoa',
        '--prefix' => 'vemoa', '--scope' => ['subscriptions.read'],
    ])->assertSuccessful();

    $this->artisan('ventpay:register-service-client', [
        'tenant' => 'vemoa', 'client_id' => 'vemoa-sso-client', '--name' => 'Vemoa',
        '--prefix' => 'vemoa', '--scope' => ['subscriptions.read'], '--attest' => true,
    ])->assertSuccessful();

    expect(registered_client($this->tenant->id)->credential_status)->toBe('active');
});
