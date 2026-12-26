<?php

declare(strict_types=1);

use App\Modules\Platform\Domain\Contracts\TenantContext;
use App\Modules\Platform\Domain\Tenancy\LiveModeUnavailable;
use App\Modules\Platform\Domain\Tenancy\Mode;
use App\Modules\Platform\Infrastructure\Eloquent\Tenant;
use Illuminate\Http\Client\ConnectionException;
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
    return app(TenantContext::class)->runFor($tenantId, fn () => DB::table('gateway_accounts')->get()->all(), Mode::Test);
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

    $audit = app(TenantContext::class)->runFor($this->tenant->id, fn () => DB::table('audit_logs')->where('action', 'gateway_account.registered')->count(), Mode::Test);

    expect($audit)->toBe(1);
});

it('a Null driverhez nincs mit rögzíteni', function () {
    config()->set('ventpay.payments.driver', 'null');

    $this->artisan('ventpay:register-gateway-account', ['tenant' => 'ventmail'])->assertFailed();

    Http::assertNothingSent();
});

it('az éles világban az éles kulcshely kulcsával éles fiókként rögzít (ADR 0004 §9)', function () {
    config()->set('ventpay.live.payments', true);
    config()->set('ventpay.payments.stripe.live_secret', 'sk_'.'live_register');

    $this->artisan('ventpay:register-gateway-account', ['tenant' => 'ventmail', '--mode' => 'live'])->assertSuccessful();

    expect((bool) gateway_rows($this->tenant->id)[0]->livemode)->toBeTrue();
});

it('élesítéskor a teszt fiók marad, és mellé kerül az éles: világonként egy (ADR 0004 §11)', function () {
    $this->artisan('ventpay:register-gateway-account', ['tenant' => 'ventmail'])->assertSuccessful();

    config()->set('ventpay.live.payments', true);
    config()->set('ventpay.payments.stripe.live_secret', 'sk_'.'live_register');
    $this->artisan('ventpay:register-gateway-account', ['tenant' => 'ventmail', '--mode' => 'live'])->assertSuccessful();

    $rows = gateway_rows($this->tenant->id);
    expect($rows)->toHaveCount(2)
        ->and(array_map(fn (object $row): bool => (bool) $row->livemode, $rows))->toEqualCanonicalizing([false, true]);
});

it('kikapcsolt PAYMENTS_LIVE mellett az éles világba nem rögzít', function () {
    config()->set('ventpay.payments.stripe.live_secret', 'sk_'.'live_register');

    expect(fn () => $this->artisan('ventpay:register-gateway-account', ['tenant' => 'ventmail', '--mode' => 'live'])->run())
        ->toThrow(LiveModeUnavailable::class);
});

it('a hibaüzenet a kulcsot nem tartalmazza', function () {
    Http::swap(new Factory);
    Http::fake(['api.stripe.com/v1/account' => Http::response(['error' => ['message' => 'Invalid API Key provided: sk_test_register']], 401)]);

    $this->artisan('ventpay:register-gateway-account', ['tenant' => 'ventmail'])
        ->doesntExpectOutputToContain('sk_test_register')
        ->assertFailed();
});

it('egy világon belül másik fiókra csak --replace-szel mutat át, auditálva', function () {
    $this->artisan('ventpay:register-gateway-account', ['tenant' => 'ventmail'])->assertSuccessful();

    Http::swap(new Factory);
    Http::fake(['api.stripe.com/v1/account' => Http::response(['id' => 'acct_2OTHER', 'object' => 'account'])]);

    $this->artisan('ventpay:register-gateway-account', ['tenant' => 'ventmail'])->assertFailed();
    expect(gateway_rows($this->tenant->id)[0]->external_account_id)->toBe('acct_1TEST');

    $this->artisan('ventpay:register-gateway-account', ['tenant' => 'ventmail', '--replace' => true])->assertSuccessful();

    $rows = gateway_rows($this->tenant->id);
    $audit = app(TenantContext::class)->runFor($this->tenant->id, fn () => DB::table('audit_logs')->where('action', 'gateway_account.re_registered')->count(), Mode::Test);
    expect($rows)->toHaveCount(1)
        ->and($rows[0]->external_account_id)->toBe('acct_2OTHER')
        ->and((bool) $rows[0]->livemode)->toBeFalse()
        ->and($audit)->toBe(1);
});

it('elérhetetlen Stripe mellett semmit nem rögzít', function () {
    Http::swap(new Factory);
    Http::fake(['api.stripe.com/v1/account' => fn () => throw new ConnectionException('down')]);

    $this->artisan('ventpay:register-gateway-account', ['tenant' => 'ventmail'])
        ->expectsOutputToContain('could not be reached')
        ->assertFailed();

    expect(gateway_rows($this->tenant->id))->toBe([]);
});

it('nem támogatott szolgáltatót nem rögzít', function () {
    $this->artisan('ventpay:register-gateway-account', ['tenant' => 'ventmail', 'provider' => 'simplepay'])
        ->expectsOutputToContain('not supported')
        ->assertFailed();
});

it('a rögzített GET /v1/account válaszból (account.json) rögzíti a fiókot — a megjelenített név hiányában tartalékkal', function () {
    // A sandboxból rögzített fájl, nem kézzel írt tömb. Nincs benne
    // `settings.dashboard.display_name`, tehát a tartalék név az, amit az
    // adapter a valóságban ad.
    $account = json_decode((string) file_get_contents(base_path('tests/Fixtures/stripe/account.json')), true, 512, JSON_THROW_ON_ERROR);

    Http::swap(new Factory);
    Http::fake(['api.stripe.com/v1/account' => Http::response($account)]);

    $this->artisan('ventpay:register-gateway-account', ['tenant' => 'ventmail'])->assertSuccessful();

    $rows = gateway_rows($this->tenant->id);

    expect($rows)->toHaveCount(1)
        ->and($rows[0]->external_account_id)->toBe($account['id'])
        ->and((bool) $rows[0]->livemode)->toBeFalse()
        ->and($rows[0]->display_name)->toBe('Stripe '.$account['id']);
});

it('--replace is refused while the account holds a stored key — the key belongs to the account it was entered for', function () {
    $this->artisan('ventpay:register-gateway-account', ['tenant' => 'ventmail'])->assertSuccessful();
    app(TenantContext::class)->runFor($this->tenant->id, fn () => DB::table('gateway_accounts')->update(['credential_source' => 'kms']), Mode::Test);

    Http::swap(new Factory);
    Http::fake(['api.stripe.com/v1/account' => Http::response(['id' => 'acct_2OTHER', 'object' => 'account'])]);

    $this->artisan('ventpay:register-gateway-account', ['tenant' => 'ventmail', '--replace' => true])
        ->expectsOutputToContain('remove the stored key first')
        ->assertFailed();

    expect(gateway_rows($this->tenant->id)[0]->external_account_id)->toBe('acct_1TEST');
});
