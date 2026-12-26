<?php

declare(strict_types=1);

use App\Modules\Payments\Domain\Contracts\ExpectedPayouts;
use App\Modules\Payments\Domain\Contracts\PaymentGateway;
use App\Modules\Payments\Domain\Contracts\PayoutReporting;
use App\Modules\Payments\Domain\Gateway\ExpectedPayout;
use App\Modules\Payments\Domain\Gateway\GatewayCapabilities;
use App\Modules\Payments\Domain\Payment\PaymentRef;
use App\Modules\Payments\Domain\Payment\PaymentState;
use App\Modules\Payments\Infrastructure\GatewayExpectedPayouts;
use App\Modules\Platform\Domain\Contracts\Currencies;
use App\Modules\Platform\Domain\Contracts\TenantContext;
use App\Modules\Platform\Domain\Money\Money;
use App\Modules\Platform\Domain\Tenancy\Mode;
use App\Modules\Platform\Infrastructure\Eloquent\Tenant;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Tests\Concerns\RefreshesSchema;

uses(RefreshesSchema::class);

/**
 * M7.12: az olvasó, ami a képességet KÉRDEZI — a lista itt élő kód, nem
 * dokumentáció. Amit az adapter nem deklarál, azt nem hívja; amit deklarál és
 * nem valósít meg, azt nem találja ki. A mező ilyenkor rejtett (null), nem
 * becsült.
 */
beforeEach(function () {
    $this->tenant = Tenant::create(['slug' => 'alpha', 'name' => 'Alpha Kft.', 'timezone' => 'Europe/Budapest']);
    app(TenantContext::class)->bind($this->tenant->id, Mode::Test);
    Cache::flush();

    $this->reader = app(GatewayExpectedPayouts::class);
    $this->huf = app(Currencies::class)->get('HUF');

    $this->payment = fn (?string $reference = 'pi_reader_probe', PaymentState $state = PaymentState::Succeeded): PaymentRef => new PaymentRef(
        id: (string) Str::uuid(),
        billingDocumentId: (string) Str::uuid(),
        customerId: (string) Str::uuid(),
        state: $state,
        amount: Money::of(10_000, $this->huf),
        gatewayReference: $reference,
        settledAt: Carbon::parse('2026-12-14 10:00:00', 'UTC'),
    );
});

it('a szerződés az olvasóra van kötve', function () {
    expect(app(ExpectedPayouts::class))->toBeInstanceOf(GatewayExpectedPayouts::class);
});

it('deklaráció nélküli adapternél nem hív és null', function () {
    $gateway = Mockery::mock(PaymentGateway::class, PayoutReporting::class);
    $gateway->shouldReceive('capabilities')->andReturn(new GatewayCapabilities(['recurring']));
    $gateway->shouldNotReceive('expectedPayout');

    expect($this->reader->through($gateway, 'pi_reader_probe'))->toBeNull();
});

it('hazug deklarációnál — képesség van, megvalósítás nincs — null, nem kivétel', function () {
    $gateway = Mockery::mock(PaymentGateway::class);
    $gateway->shouldReceive('capabilities')->andReturn(new GatewayCapabilities(['payout_reporting']));

    expect($this->reader->through($gateway, 'pi_reader_probe'))->toBeNull();
});

it('deklaráló és megvalósító adapternél az adapter válaszát adja', function () {
    $gateway = Mockery::mock(PaymentGateway::class, PayoutReporting::class);
    $gateway->shouldReceive('capabilities')->andReturn(new GatewayCapabilities(['payout_reporting']));
    $gateway->shouldReceive('expectedPayout')->with('pi_reader_probe')->once()
        ->andReturn(new ExpectedPayout(Carbon::parse('2026-12-23', 'UTC')));

    expect($this->reader->through($gateway, 'pi_reader_probe')?->on->toDateString())->toBe('2026-12-23');
});

it('a null driveren rejtett: nincs hívás, nincs dátum', function () {
    Http::fake();
    config()->set('ventpay.payments.driver', 'null');

    expect($this->reader->forPayment(($this->payment)()))->toBeNull();
    Http::assertNothingSent();
});

it('nem sikeres vagy hivatkozás nélküli fizetésnél null, hívás nélkül', function (?string $reference, PaymentState $state) {
    Http::fake();
    config()->set('ventpay.payments.driver', 'stripe');
    config()->set('ventpay.payments.stripe.secret', 'rk_'.'test_placeholder');

    expect($this->reader->forPayment(($this->payment)($reference, $state)))->toBeNull();
    Http::assertNothingSent();
})->with([
    'no reference' => [null, PaymentState::Succeeded],
    'failed' => ['pi_reader_probe', PaymentState::Failed],
    'processing' => ['pi_reader_probe', PaymentState::Processing],
]);

it('Stripe-on a dátumot visszakérdezi, és rövid ideig gyorsítótárból adja', function () {
    config()->set('ventpay.payments.driver', 'stripe');
    config()->set('ventpay.live.payments', false);
    config()->set('ventpay.payments.stripe.secret', 'rk_'.'test_placeholder');
    DB::table('gateway_accounts')->insert([
        'id' => (string) Str::uuid(), 'tenant_id' => $this->tenant->id, 'provider' => 'stripe',
        'external_account_id' => 'acct_probe', 'livemode' => false, 'credential_source' => 'env',
        'display_name' => 'Alpha sandbox', 'created_at' => now(), 'updated_at' => now(),
    ]);
    Http::fake([
        'api.stripe.com/v1/payment_intents/*' => Http::response([
            'id' => 'pi_reader_probe',
            'latest_charge' => ['balance_transaction' => ['available_on' => Carbon::parse('2026-12-17', 'UTC')->getTimestamp()]],
        ]),
        'api.stripe.com/v1/account' => Http::response(['settings' => ['payouts' => ['schedule' => ['interval' => 'daily']]]]),
    ]);

    $payment = ($this->payment)();

    expect($this->reader->forPayment($payment)?->on->toDateString())->toBe('2026-12-17')
        ->and($this->reader->forPayment($payment)?->on->toDateString())->toBe('2026-12-17');

    // Két kérés az első olvasásra (intent + fiók), a másodikra nulla.
    Http::assertSentCount(2);
});

it('a gyorsítótár TTL-je konfigurációból jön, nem kódból', function () {
    expect(config('ventpay.payments.expected_payout_cache_seconds'))->toBeInt()->toBeGreaterThan(0);
});
