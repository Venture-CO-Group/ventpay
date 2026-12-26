<?php

declare(strict_types=1);

use App\Modules\Payments\Infrastructure\GatewayAccounts;
use App\Modules\Payments\Infrastructure\GatewayFactory;
use App\Modules\Payments\Infrastructure\Stripe\StripeClient;
use App\Modules\Platform\Domain\Contracts\TenantContext;
use App\Modules\Platform\Domain\Secrets\CredentialUnavailable;
use App\Modules\Platform\Domain\Secrets\Secret;
use App\Modules\Platform\Domain\Secrets\SecretBinding;
use App\Modules\Platform\Domain\Tenancy\Mode;
use App\Modules\Platform\Infrastructure\Eloquent\Tenant;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Tests\Concerns\RefreshesSchema;

uses(RefreshesSchema::class);

/*
 * M7.8b, P4 (ADR 0014 6., 7.): which Stripe key a call goes out with.
 *
 * A stored (sealed) key wins; the environment key is the fallback for an
 * account that never stored one; a stored key that will not open stops the
 * call — it never falls back, because the environment key may belong to
 * another account. The key's world is checked on every call, on the stored
 * value too.
 */
beforeEach(function () {
    Http::preventStrayRequests();
    config()->set('ventpay.payments.driver', 'stripe');
    config()->set('ventpay.payments.stripe.secret', 'rk_'.'test_from_env');
    config()->set('ventpay.live.payments', false);
    $this->sealer = bind_in_memory_sealer();

    $this->tenant = Tenant::create(['slug' => 'cred-res', 'name' => 'Alpha Kft.', 'timezone' => 'Europe/Budapest']);
    app(TenantContext::class)->bind($this->tenant->id, Mode::Test);

    $this->account = function (bool $live = false, ?string $tenantId = null, string $source = 'env'): string {
        $id = (string) Str::uuid();
        DB::table('gateway_accounts')->insert([
            'id' => $id, 'tenant_id' => $tenantId ?? $this->tenant->id, 'provider' => 'stripe', 'external_account_id' => 'acct_probe'.Str::random(6),
            'livemode' => $live, 'credential_source' => $source, 'display_name' => 'Alpha', 'active' => ! $live,
            'created_at' => now(), 'updated_at' => now(),
        ]);

        return $id;
    };

    // A stored key, sealed under the binding the production code uses.
    $this->store = function (string $accountId, string $key, bool $live = false, ?string $tenantId = null): string {
        $sealed = $this->sealer->seal(
            new Secret($key),
            new SecretBinding($tenantId ?? $this->tenant->id, Mode::fromLivemode($live), SecretBinding::GATEWAY, $accountId, 'api_key'),
        );
        DB::table('gateway_account_secrets')->insert([
            'id' => (string) Str::uuid(), 'tenant_id' => $tenantId ?? $this->tenant->id, 'livemode' => $live, 'account_id' => $accountId,
            'slot' => 'api_key', 'sealed' => $sealed, 'kid' => $this->sealer->keyIdOf($sealed), 'key_mode' => $live ? 'live' : 'test',
            'set_by_sub' => 'sso-anna', 'set_at' => now(), 'created_at' => now(), 'updated_at' => now(),
        ]);
        DB::table('gateway_accounts')->where('id', $accountId)->update(['credential_source' => 'kms']);

        return $sealed;
    };

    $this->bearer = null;
    Http::fake(function (Request $request) {
        $this->bearer = $request->header('Authorization')[0] ?? null;

        return Http::response(['id' => 'acct_x', 'object' => 'account']);
    });
});

it('(P4) goes out with the environment key when the account never stored one', function () {
    ($this->account)();

    app(StripeClient::class)->get('account', []);

    expect($this->bearer)->toBe('Bearer rk_'.'test_from_env');
});

it('(P4) the stored key wins over the environment key', function () {
    ($this->store)(($this->account)(), 'rk_'.'test_stored');

    app(StripeClient::class)->get('account', []);

    expect($this->bearer)->toBe('Bearer rk_'.'test_stored');
});

it('(P4) a stored key that will not open stops the call: no request, no fallback to the environment key', function () {
    $sealed = ($this->store)(($this->account)(), 'rk_'.'test_stored');
    $this->sealer->forget($sealed);

    expect(fn () => app(StripeClient::class)->get('account', []))->toThrow(CredentialUnavailable::class);
    Http::assertNothingSent();
});

it('(P4) an account whose stored key was removed has no key at all — the environment key is not its own', function () {
    ($this->account)(source: 'kms');

    expect(fn () => app(StripeClient::class)->get('account', []))->toThrow(CredentialUnavailable::class);
    Http::assertNothingSent();
});

it('(P4) the world check runs on the stored key too: a live key in the test world is refused before any request', function () {
    ($this->store)(($this->account)(), 'sk_'.'live_misfiled');

    expect(fn () => app(StripeClient::class)->get('account', []))->toThrow(RuntimeException::class, 'not a test key');
    Http::assertNothingSent();
});

it('(P4) a live world key is not used while PAYMENTS_LIVE is off', function () {
    app(TenantContext::class)->bind($this->tenant->id, Mode::Live);
    ($this->store)(($this->account)(live: true), 'sk_'.'live_probe', live: true);

    expect(fn () => app(StripeClient::class)->get('account', []))->toThrow(RuntimeException::class, 'PAYMENTS_LIVE');
    Http::assertNothingSent();
});

it('(P4) the other world\'s stored key is never read', function () {
    $live = ($this->account)(live: true);
    ($this->store)($live, 'sk_'.'live_probe', live: true);
    ($this->account)();

    app(StripeClient::class)->get('account', []);

    expect($this->bearer)->toBe('Bearer rk_'.'test_from_env');
});

it('(P4) another tenant\'s stored key is never read', function () {
    $other = Tenant::create(['slug' => 'cred-other', 'name' => 'Beta Kft.', 'timezone' => 'Europe/Budapest']);
    app(TenantContext::class)->bind($other->id, Mode::Test);
    ($this->store)(($this->account)(tenantId: $other->id), 'rk_'.'test_beta', tenantId: $other->id);

    app(TenantContext::class)->bind($this->tenant->id, Mode::Test);
    ($this->account)();
    app(StripeClient::class)->get('account', []);

    expect($this->bearer)->toBe('Bearer rk_'.'test_from_env');
});

it('(P4) a stored key alone is enough for the test world: no environment key, the live switch off', function () {
    config()->set('ventpay.payments.stripe.secret', '');
    ($this->store)(($this->account)(), 'rk_'.'test_stored');

    app(GatewayFactory::class)->make('stripe');
    app(StripeClient::class)->get('account', []);

    expect($this->bearer)->toBe('Bearer rk_'.'test_stored');
});

it('the account gate is untouched: an account must be on record and agree with the key\'s world', function () {
    expect(fn () => app(GatewayAccounts::class)->assertUsable('stripe', false))->toThrow(RuntimeException::class, 'no stripe account');
});

it('(P4) a sealed value copied from another tenant\'s account into this account\'s row does not open', function () {
    $other = Tenant::create(['slug' => 'cred-swap', 'name' => 'Beta Kft.', 'timezone' => 'Europe/Budapest']);
    app(TenantContext::class)->bind($other->id, Mode::Test);
    $foreign = ($this->store)(($this->account)(tenantId: $other->id), 'rk_'.'test_beta', tenantId: $other->id);

    app(TenantContext::class)->bind($this->tenant->id, Mode::Test);
    $mine = ($this->account)();
    ($this->store)($mine, 'rk_'.'test_mine');
    DB::table('gateway_account_secrets')->where('account_id', $mine)->update(['sealed' => $foreign]);

    expect(fn () => app(StripeClient::class)->get('account', []))->toThrow(CredentialUnavailable::class);
    Http::assertNothingSent();
});

it('(P4) a sealed value copied from the other world\'s row of the same account does not open either', function () {
    $live = ($this->account)(live: true);
    $liveSealed = ($this->store)($live, 'sk_'.'live_probe', live: true);
    $mine = ($this->account)();
    ($this->store)($mine, 'rk_'.'test_mine');
    DB::table('gateway_account_secrets')->where('account_id', $mine)->update(['sealed' => $liveSealed]);

    expect(fn () => app(StripeClient::class)->get('account', []))->toThrow(CredentialUnavailable::class);
    Http::assertNothingSent();
});
