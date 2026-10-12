<?php

declare(strict_types=1);

use App\Modules\Platform\Domain\Contracts\TenantContext;
use App\Modules\Platform\Infrastructure\Eloquent\Tenant;
use Illuminate\Http\Client\Factory;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Tests\Concerns\RefreshesSchema;

uses(RefreshesSchema::class);

/**
 * A bérlő Stripe-fiókjának rögzítése (#109 b): a terhelés csak egy rögzített
 * fiók ellen indul (`GatewayAccounts::assertUsable`), és élesben eddig semmi
 * nem hozta létre a sort. A parancs a beállított kulcs mögötti fiókot kérdezi
 * le a Stripe-tól, a módot a kulcs mondja meg.
 */
beforeEach(function () {
    $this->tenant = Tenant::create(['slug' => 'ventmail', 'name' => 'ventMail', 'timezone' => 'Europe/Budapest']);
    config()->set('ventpay.payments.stripe.secret', 'sk_test_register');
    config()->set('ventpay.payments.driver', 'stripe');
    Http::fake(['api.stripe.com/v1/account' => Http::response([
        'id' => 'acct_1TEST', 'object' => 'account',
        'settings' => ['dashboard' => ['display_name' => 'Venture CO Scribers (test)']],
    ])]);
});

function gateway_rows(string $tenantId): array
{
    return app(TenantContext::class)->runFor($tenantId, fn () => DB::table('gateway_accounts')->get()->all());
}

it('rögzíti a kulcs mögötti Stripe-fiókot a bérlőnek, teszt módként', function () {
    $this->artisan('ventpay:register-gateway-account', ['tenant' => 'ventmail'])->assertSuccessful();

    $rows = gateway_rows($this->tenant->id);

    expect($rows)->toHaveCount(1)
        ->and($rows[0]->provider)->toBe('stripe')
        ->and($rows[0]->external_account_id)->toBe('acct_1TEST')
        ->and((bool) $rows[0]->livemode)->toBeFalse()
        ->and($rows[0]->display_name)->toBe('Venture CO Scribers (test)')
        ->and($rows[0]->verified_at)->not->toBeNull();

    Http::assertSent(fn ($request) => $request->url() === 'https://api.stripe.com/v1/account'
        && $request->hasHeader('Authorization', 'Bearer sk_test_register'));
});

it('idempotens: másodszor futtatva nem lesz második sor', function () {
    $this->artisan('ventpay:register-gateway-account', ['tenant' => 'ventmail'])->assertSuccessful();
    $this->artisan('ventpay:register-gateway-account', ['tenant' => 'ventmail'])->assertSuccessful();

    expect(gateway_rows($this->tenant->id))->toHaveCount(1);
});

it('egy MÁSIK fiókra csendben nem állítja át a rögzítettet', function () {
    $this->artisan('ventpay:register-gateway-account', ['tenant' => 'ventmail'])->assertSuccessful();
    // A fresh factory: the first fake would keep answering otherwise.
    Http::swap(new Factory);
    Http::fake(['api.stripe.com/v1/account' => Http::response(['id' => 'acct_2OTHER', 'object' => 'account'])]);

    $this->artisan('ventpay:register-gateway-account', ['tenant' => 'ventmail'])->assertFailed();

    expect(gateway_rows($this->tenant->id)[0]->external_account_id)->toBe('acct_1TEST');
});

it('kulcs nélkül nem hív semmit', function () {
    config()->set('ventpay.payments.stripe.secret', '');

    $this->artisan('ventpay:register-gateway-account', ['tenant' => 'ventmail'])->assertFailed();

    Http::assertNothingSent();
});

it('ismeretlen bérlőre hiba', function () {
    $this->artisan('ventpay:register-gateway-account', ['tenant' => 'nincs'])->assertFailed();
});

it('a rögzítés auditált', function () {
    $this->artisan('ventpay:register-gateway-account', ['tenant' => 'ventmail'])->assertSuccessful();

    $audit = app(TenantContext::class)->runFor($this->tenant->id, fn () => DB::table('audit_logs')->where('action', 'gateway_account.registered')->count());

    expect($audit)->toBe(1);
});

it('a Null driverhez nincs mit rögzíteni', function () {
    config()->set('ventpay.payments.driver', 'null');

    $this->artisan('ventpay:register-gateway-account', ['tenant' => 'ventmail'])->assertFailed();

    Http::assertNothingSent();
});

it('élő kulccsal élő fiókként rögzít', function () {
    config()->set('ventpay.payments.stripe.secret', 'sk_'.'live_register');

    $this->artisan('ventpay:register-gateway-account', ['tenant' => 'ventmail'])->assertSuccessful();

    expect((bool) gateway_rows($this->tenant->id)[0]->livemode)->toBeTrue();
});

it('élesítéskor (ugyanaz a fiók, most élő kulccsal) csak --replace-szel írja át, auditálva', function () {
    $this->artisan('ventpay:register-gateway-account', ['tenant' => 'ventmail'])->assertSuccessful();
    config()->set('ventpay.payments.stripe.secret', 'sk_'.'live_register');

    $this->artisan('ventpay:register-gateway-account', ['tenant' => 'ventmail'])->assertFailed();
    expect((bool) gateway_rows($this->tenant->id)[0]->livemode)->toBeFalse();

    $this->artisan('ventpay:register-gateway-account', ['tenant' => 'ventmail', '--replace' => true])->assertSuccessful();

    $rows = gateway_rows($this->tenant->id);
    $audit = app(TenantContext::class)->runFor($this->tenant->id, fn () => DB::table('audit_logs')->where('action', 'gateway_account.re_registered')->count());
    expect($rows)->toHaveCount(1)->and((bool) $rows[0]->livemode)->toBeTrue()->and($audit)->toBe(1);
});

it('a hibaüzenet a kulcsot nem tartalmazza', function () {
    Http::swap(new Factory);
    Http::fake(['api.stripe.com/v1/account' => Http::response(['error' => ['message' => 'Invalid API Key provided: sk_test_register']], 401)]);

    $this->artisan('ventpay:register-gateway-account', ['tenant' => 'ventmail'])
        ->doesntExpectOutputToContain('sk_test_register')
        ->assertFailed();
});
