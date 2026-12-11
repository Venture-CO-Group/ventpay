<?php

declare(strict_types=1);

use App\Modules\Platform\Domain\Contracts\TenantContext;
use App\Modules\Platform\Domain\Tenancy\Mode;
use App\Modules\Platform\Infrastructure\Eloquent\Tenant;
use Carbon\CarbonInterface;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Tests\Concerns\CreatesBillingDocuments;
use Tests\Concerns\RefreshesSchema;

uses(RefreshesSchema::class, CreatesBillingDocuments::class);

/**
 * Tulajdonosi döntés (Tamás, 2026-12-11, Connect-prompt 0.3): a `vemoa` bérlő
 * előfizetése visszaáll Stripe-ra, az Elavon adapter marad, csak nem aktív. A
 * kód él (NovoPayment), de a háttérmunka nem riaszthat egy olyan fiókra, amin
 * semmi nincs: a pull-feed csak AKTÍV fiókra, vagy olyanra fut, amelyiken még
 * van élő objektum — le nem választott kártya (megújítás megy rá), nyitott
 * kártyaoldal (a mentésről csak a feed szól), le nem zárt fizetés vagy
 * visszatérítés (bármilyen korú), vagy a horizonton belüli fizetés (késői
 * elszámolási vagy visszatérítési értesítés jöhet rá; vitát az adapter nem olvas).
 * A capture-watchdog eleve fizetésből indul: üres állapotban nem nyúl semmihez.
 */
const STANDBY_ELAVON = 'https://uat.api.converge.eu.elavonaws.com';

function standby_account(string $tenantId, string $provider, bool $active = false): string
{
    $id = (string) Str::uuid();
    DB::table('gateway_accounts')->insert([
        'id' => $id, 'tenant_id' => $tenantId, 'provider' => $provider,
        'external_account_id' => $provider.'-acct-'.substr($id, 0, 8), 'livemode' => false, 'credential_source' => 'env',
        'display_name' => ucfirst($provider), 'active' => $active, 'created_at' => now(), 'updated_at' => now(),
    ]);

    return $id;
}

/** An Elavon card on the bound tenant, optionally detached, optionally with a payment $daysAgo days old; returns the payment. */
function standby_card(bool $detached = false, ?int $paymentDaysAgo = null, string $provider = 'elavon', string $paymentState = 'succeeded'): ?string
{
    $document = test()->createBillingDocument(test()->tenant->id, 'HUF');
    $customer = (string) DB::table('billing_documents')->where('id', $document)->value('customer_id');
    $method = (string) Str::uuid();
    DB::table('payment_methods')->insert([
        'id' => $method, 'tenant_id' => test()->tenant->id, 'customer_id' => $customer, 'gateway_token' => 'card'.Str::random(12),
        'provider' => $provider, 'detached_at' => $detached ? now()->subDays(2) : null,
        'detached_reason' => $detached ? 'replaced' : null, 'created_at' => now(), 'updated_at' => now(),
    ]);

    if ($paymentDaysAgo !== null) {
        $at = now()->subDays($paymentDaysAgo);
        $payment = (string) Str::uuid();
        DB::table('payments')->insert([
            'id' => $payment, 'tenant_id' => test()->tenant->id, 'billing_document_id' => $document,
            'customer_id' => $customer, 'payment_method_id' => $method, 'state' => $paymentState, 'amount_minor' => 31_000,
            'currency' => 'HUF', 'gateway_reference' => 'sale'.Str::lower(Str::random(16)), 'settled_at' => $at,
            'created_at' => $at, 'updated_at' => $at,
        ]);

        return $payment;
    }

    return null;
}

function standby_refund(string $payment, string $state): void
{
    DB::table('refunds')->insert(['id' => (string) Str::uuid(), 'tenant_id' => test()->tenant->id, 'payment_id' => $payment,
        'amount_minor' => 31_000, 'currency' => 'HUF', 'state' => $state, 'reason_code' => 'requested_by_customer',
        'created_at' => now(), 'updated_at' => now()]);
}

function standby_checkout(string $status, ?CarbonInterface $expiresAt): void
{
    $document = test()->createBillingDocument(test()->tenant->id, 'HUF');
    DB::table('checkout_sessions')->insert([
        'id' => (string) Str::uuid(), 'tenant_id' => test()->tenant->id,
        'customer_id' => (string) DB::table('billing_documents')->where('id', $document)->value('customer_id'),
        'client_reference' => 'standby-'.Str::random(8), 'idempotency_key' => 'standby-'.Str::random(12), 'provider' => 'elavon',
        'gateway_reference' => 'pms'.Str::random(12), 'status' => $status, 'expires_at' => $expiresAt,
        'created_at' => now()->subHours(2), 'updated_at' => now(),
    ]);
}

function standby_feed_is_empty(): void
{
    Http::fake([
        STANDBY_ELAVON.'/notifications?*' => Http::response(['items' => []]),
        STANDBY_ELAVON.'/payment-method-sessions?*' => Http::response(['items' => []]),
    ]);
}

beforeEach(function () {
    Queue::fake();
    Http::preventStrayRequests();
    config()->set('ventpay.payments.driver', 'stripe');
    config()->set('ventpay.payments.stripe.secret', 'rk_'.'test_placeholder');
    config()->set('ventpay.payments.elavon.merchant_alias', 'sandboxalias');
    config()->set('ventpay.payments.elavon.secret_key', 'sk_sandbox_testing_000');
    config()->set('ventpay.payments.elavon.sandbox_base_url', STANDBY_ELAVON);

    $this->context = app(TenantContext::class);
    $this->tenant = Tenant::create(['slug' => 'standby-vemoa', 'name' => 'Vemoa', 'timezone' => 'Europe/Budapest']);
    $this->context->bind($this->tenant->id, Mode::Test);
    standby_account($this->tenant->id, 'stripe', active: true);
});

it('a nem aktív, üres Elavon-fiókra a pull-feed nem hív semmit, és sikeresen zárul', function () {
    standby_account($this->tenant->id, 'elavon');
    $this->context->forget();

    // preventStrayRequests: any call to Elavon would throw
    $this->artisan('ventpay:poll-gateway-notifications', ['provider' => 'elavon'])->assertSuccessful();

    expect(Cache::get('ventpay:gateway-poll:elavon:test'))->toBeNull();
    Http::assertNothingSent();
});

it('a nem aktív fiók, amin még van le nem választott Elavon-kártya, olvasva marad — a megújítás oda megy', function () {
    standby_account($this->tenant->id, 'elavon');
    standby_card();
    $this->context->forget();
    standby_feed_is_empty();

    $this->artisan('ventpay:poll-gateway-notifications', ['provider' => 'elavon'])->assertSuccessful();

    expect(Cache::get('ventpay:gateway-poll:elavon:test'))->toBeString();
});

it('a leválasztott kártya lezárt fizetése a horizonton belül még olvasást kér, azon túl már nem', function (int $daysAgo, bool $polled) {
    config()->set('ventpay.payments.elavon.poll_object_horizon_days', 180);
    standby_account($this->tenant->id, 'elavon');
    standby_card(detached: true, paymentDaysAgo: $daysAgo);
    $this->context->forget();
    standby_feed_is_empty();

    $this->artisan('ventpay:poll-gateway-notifications', ['provider' => 'elavon'])->assertSuccessful();

    expect(Cache::get('ventpay:gateway-poll:elavon:test') !== null)->toBe($polled);
})->with([
    'tegnapi fizetés' => [1, true],
    'a 179. napon' => [179, true],
    'a 181. napon' => [181, false],
]);

it('egy másik szolgáltató kártyája nem tartja ébren az Elavon-feedet', function () {
    standby_account($this->tenant->id, 'elavon');
    standby_card(provider: 'stripe', paymentDaysAgo: 1);
    $this->context->forget();

    $this->artisan('ventpay:poll-gateway-notifications', ['provider' => 'elavon'])->assertSuccessful();

    Http::assertNothingSent();
});

it('az aktív Elavon-fiókot objektum nélkül is olvassa', function () {
    DB::table('gateway_accounts')->where('provider', 'stripe')->update(['active' => false]);
    standby_account($this->tenant->id, 'elavon', active: true);
    $this->context->forget();
    standby_feed_is_empty();

    $this->artisan('ventpay:poll-gateway-notifications', ['provider' => 'elavon'])->assertSuccessful();

    expect(Cache::get('ventpay:gateway-poll:elavon:test'))->toBeString();
});

it('a capture-watchdog üres állapotban — nem aktív Elavon-fiók, nincs fizetés — nem hív, nem riaszt, sikeres', function () {
    standby_account($this->tenant->id, 'elavon');
    $this->context->forget();

    $this->artisan('ventpay:check-captures', ['provider' => 'elavon'])->assertSuccessful();

    Http::assertNothingSent();
    $alarms = $this->context->runFor($this->tenant->id, fn () => DB::table('outbox_events')
        ->whereIn('name', ['payment.mit_uncaptured', 'payment.mit_charge_lost'])->count(), Mode::Test);
    expect($alarms)->toBe(0);
});

it('a visszaváltás Stripe-ra Stripe-kulcs nélkül megáll — a kulcs az operátor első lépése', function () {
    config()->set('ventpay.payments.stripe.secret', null);
    DB::table('gateway_accounts')->where('provider', 'stripe')->update(['active' => false]);
    standby_account($this->tenant->id, 'elavon', active: true);
    $this->context->forget();

    $this->artisan('ventpay:activate-gateway', [
        'tenant' => 'standby-vemoa', 'provider' => 'stripe', '--mode' => 'test', '--reason' => 'Vissza Stripe-ra.',
    ])->expectsOutputToContain('cannot charge')->assertFailed();
});

it('a visszaváltás Stripe-ra: az aktív gateway a Stripe, az Elavon-fiók megmarad, nem aktív', function () {
    // today: the tenant on Elavon (one active account per world — a unique index)
    DB::table('gateway_accounts')->where('provider', 'stripe')->update(['active' => false]);
    $elavon = standby_account($this->tenant->id, 'elavon', active: true);

    $this->context->forget();

    $this->artisan('ventpay:activate-gateway', [
        'tenant' => 'standby-vemoa', 'provider' => 'stripe', '--mode' => 'test',
        '--reason' => 'A Vemoa-előfizetés vissza Stripe-ra (2026-12-11).',
    ])->expectsOutputToContain('stripe')->assertSuccessful();

    $this->context->bind($this->tenant->id, Mode::Test);
    $rows = DB::table('gateway_accounts')->orderBy('provider')->get(['id', 'provider', 'active']);
    expect($rows->pluck('active', 'provider')->map(fn ($v) => (bool) $v)->all())->toBe(['elavon' => false, 'stripe' => true])
        ->and($rows->firstWhere('provider', 'elavon')->id)->toBe($elavon);
});

it('a horizonon túli, de le nem zárt fizetés bármilyen korban ébren tartja a feedet', function (string $state, bool $polled) {
    standby_account($this->tenant->id, 'elavon');
    standby_card(detached: true, paymentDaysAgo: 400, paymentState: $state);
    $this->context->forget();
    standby_feed_is_empty();

    $this->artisan('ventpay:poll-gateway-notifications', ['provider' => 'elavon'])->assertSuccessful();

    expect(Cache::get('ventpay:gateway-poll:elavon:test') !== null)->toBe($polled);
})->with([
    'processing' => ['processing', true],
    'requires_action' => ['requires_action', true],
    'unknown' => ['unknown', true],
    'succeeded' => ['succeeded', false],
    'failed' => ['failed', false],
    'canceled' => ['canceled', false],
]);

it('egy régi fizetés függő visszatérítése ébren tartja a feedet, a lezárt nem — csak a feed zárja le', function (string $refundState, bool $polled) {
    standby_account($this->tenant->id, 'elavon');
    standby_refund(standby_card(detached: true, paymentDaysAgo: 200), $refundState);
    $this->context->forget();
    standby_feed_is_empty();

    $this->artisan('ventpay:poll-gateway-notifications', ['provider' => 'elavon'])->assertSuccessful();

    expect(Cache::get('ventpay:gateway-poll:elavon:test') !== null)->toBe($polled);
})->with([
    'processing' => ['processing', true],
    'pending' => ['pending', true],
    'succeeded' => ['succeeded', false],
    'failed' => ['failed', false],
]);

it('a nyitott Elavon-kártyaoldal ébren tartja a feedet — a mentésről csak a feed szól; a lejárt és a kész nem', function (string $status, int $expiresInHours, bool $polled) {
    standby_account($this->tenant->id, 'elavon');
    standby_checkout($status, now()->addHours($expiresInHours));
    $this->context->forget();
    standby_feed_is_empty();

    $this->artisan('ventpay:poll-gateway-notifications', ['provider' => 'elavon'])->assertSuccessful();

    expect(Cache::get('ventpay:gateway-poll:elavon:test') !== null)->toBe($polled);
})->with([
    'nyitott, él' => ['open', 20, true],
    'nyitott, de lejárt' => ['open', -1, false],
    'lejárt' => ['expired', -1, false],
]);

it('az éles világ Elavon-kártyája nem ébreszti a teszt-feedet', function () {
    standby_account($this->tenant->id, 'elavon');
    $this->context->forget();
    $this->context->bind($this->tenant->id, Mode::Live);
    standby_card();
    $this->context->forget();

    $this->artisan('ventpay:poll-gateway-notifications', ['provider' => 'elavon'])->assertSuccessful();

    Http::assertNothingSent();
});

it('egy másik bérlő Elavon-kártyája nem számít, ha annak a bérlőnek nincs Elavon-fiókja', function () {
    standby_account($this->tenant->id, 'elavon');
    $own = $this->tenant;
    $this->context->forget();
    $this->tenant = Tenant::create(['slug' => 'standby-other', 'name' => 'Other', 'timezone' => 'Europe/Budapest']);
    $this->context->bind($this->tenant->id, Mode::Test);
    standby_card();
    $this->context->forget();
    $this->tenant = $own;

    $this->artisan('ventpay:poll-gateway-notifications', ['provider' => 'elavon'])->assertSuccessful();

    Http::assertNothingSent();
});

it('a kihagyott kör látszik a kimenetben — nem riaszt, de megkülönböztethető a leállt ütemezőtől', function () {
    standby_account($this->tenant->id, 'elavon');
    $this->context->forget();

    $this->artisan('ventpay:poll-gateway-notifications', ['provider' => 'elavon'])
        ->expectsOutputToContain('skipped')->assertSuccessful();
});

it('az elgépelt vagy túl rövid horizont nem szűkül csendben vakfolttá: a padló (120 nap) érvényes, naplózva', function (mixed $configured, int $daysAgo, bool $polled) {
    config()->set('ventpay.payments.elavon.poll_object_horizon_days', $configured);
    Log::spy();
    standby_account($this->tenant->id, 'elavon');
    standby_card(detached: true, paymentDaysAgo: $daysAgo);
    $this->context->forget();
    standby_feed_is_empty();

    $this->artisan('ventpay:poll-gateway-notifications', ['provider' => 'elavon'])->assertSuccessful();

    expect(Cache::get('ventpay:gateway-poll:elavon:test') !== null)->toBe($polled);
    Log::shouldHaveReceived('warning')->atLeast()->once();
})->with([
    'nulla' => [0, 100, true],
    'negatív' => [-5, 119, true],
    'szöveg' => ['abc', 179, true],
    'túl rövid, a padlón túl' => [7, 121, false],
]);
