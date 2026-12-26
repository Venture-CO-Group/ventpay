<?php

declare(strict_types=1);

use App\Modules\Payments\Domain\Contracts\PayoutReporting;
use App\Modules\Payments\Infrastructure\Stripe\StripeGateway;
use App\Modules\Platform\Domain\Contracts\TenantContext;
use App\Modules\Platform\Domain\Tenancy\Mode;
use App\Modules\Platform\Infrastructure\Eloquent\Tenant;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Tests\Concerns\RefreshesSchema;

uses(RefreshesSchema::class);

/**
 * M7.12: a várható payout-dátum a Stripe-tól jön — a tranzakció
 * `balance_transaction.available_on` mezőjéből és a fiók saját kifizetési
 * ütemezéséből (`settings.payouts.schedule`) —, VISSZAKÉRDEZVE. A ventPay-ben
 * nincs késleltetés-szám, és a webhook payload sosem forrás (4. tiltás).
 *
 * Fixtúra-azonosítók szándékosan üresek: nem valódi objektumok.
 */
function payout_intent(?int $availableOn, string $reference = 'pi_payout_probe'): array
{
    return [
        'id' => $reference,
        'object' => 'payment_intent',
        'latest_charge' => [
            'id' => 'ch_payout_probe',
            'balance_transaction' => $availableOn === null ? 'txn_payout_probe' : [
                'id' => 'txn_payout_probe',
                'available_on' => $availableOn,
                'status' => 'pending',
            ],
        ],
    ];
}

function payout_account(array $schedule): array
{
    return ['id' => 'acct_payout_probe', 'object' => 'account', 'settings' => ['payouts' => ['schedule' => $schedule]]];
}

function payout_day(string $date): int
{
    return Carbon::parse($date, 'UTC')->startOfDay()->getTimestamp();
}

beforeEach(function () {
    $this->tenant = Tenant::create(['slug' => 'alpha', 'name' => 'Alpha Kft.', 'timezone' => 'Europe/Budapest']);
    app(TenantContext::class)->bind($this->tenant->id, Mode::Test);
    config()->set('ventpay.payments.stripe.secret', 'rk_'.'test_placeholder');

    DB::table('gateway_accounts')->insert([
        'id' => (string) Str::uuid(), 'tenant_id' => $this->tenant->id, 'provider' => 'stripe',
        'external_account_id' => 'acct_probe', 'livemode' => false, 'credential_source' => 'env',
        'display_name' => 'Alpha sandbox', 'created_at' => now(), 'updated_at' => now(),
    ]);

    $this->gateway = app(StripeGateway::class);

    // 2026-12-17 is a Thursday.
    $this->expected = function (int $availableOn, array $schedule, string $reference = 'pi_payout_probe'): ?string {
        Http::fake([
            'api.stripe.com/v1/payment_intents/*' => Http::response(payout_intent($availableOn)),
            'api.stripe.com/v1/account' => Http::response(payout_account($schedule)),
        ]);

        return $this->gateway->expectedPayout($reference)?->on->toDateString();
    };
});

it('a Stripe adapter megvalósítja a képességet, amit deklarál', function () {
    expect($this->gateway)->toBeInstanceOf(PayoutReporting::class)
        ->and($this->gateway->capabilities()->supports('payout_reporting'))->toBeTrue();
});

it('napi ütemezésnél a várható dátum az available_on napja', function () {
    expect(($this->expected)(payout_day('2026-12-17'), ['interval' => 'daily']))->toBe('2026-12-17');
});

it('heti ütemezésnél a következő horgony-nap, ha az available_on napja pont az, akkor az', function () {
    $weekly = ['interval' => 'weekly', 'weekly_anchor' => 'wednesday'];

    expect(($this->expected)(payout_day('2026-12-17'), $weekly))->toBe('2026-12-23')
        ->and(($this->expected)(payout_day('2026-12-16'), $weekly))->toBe('2026-12-16');
});

it('havi ütemezésnél a horgony-nap, rövidebb hónapban a hónap utolsó napja', function () {
    expect(($this->expected)(payout_day('2026-12-17'), ['interval' => 'monthly', 'monthly_anchor' => 15]))->toBe('2027-01-15')
        ->and(($this->expected)(payout_day('2026-12-15'), ['interval' => 'monthly', 'monthly_anchor' => 15]))->toBe('2026-12-15')
        ->and(($this->expected)(payout_day('2027-02-10'), ['interval' => 'monthly', 'monthly_anchor' => 31]))->toBe('2027-02-28');
});

it('ugyanaz az available_on más ütemezésre más dátumot ad: nincs beégetett késleltetés', function () {
    $dates = [
        ($this->expected)(payout_day('2026-12-17'), ['interval' => 'daily']),
        ($this->expected)(payout_day('2026-12-17'), ['interval' => 'weekly', 'weekly_anchor' => 'friday']),
        ($this->expected)(payout_day('2026-12-17'), ['interval' => 'monthly', 'monthly_anchor' => 1]),
    ];

    expect($dates)->toBe(['2026-12-17', '2026-12-18', '2027-01-01']);
});

it('kézi kifizetésnél nincs várható dátum, nem becsül', function () {
    expect(($this->expected)(payout_day('2026-12-17'), ['interval' => 'manual']))->toBeNull();
});

it('ismeretlen vagy hiányos ütemezésnél null', function (array $schedule) {
    expect(($this->expected)(payout_day('2026-12-17'), $schedule))->toBeNull();
})->with([
    'unknown interval' => [['interval' => 'hourly']],
    'weekly without anchor' => [['interval' => 'weekly']],
    'weekly with a bad anchor' => [['interval' => 'weekly', 'weekly_anchor' => 'someday']],
    'monthly without anchor' => [['interval' => 'monthly']],
    'monthly with anchor 0' => [['interval' => 'monthly', 'monthly_anchor' => 0]],
    'monthly with anchor 32' => [['interval' => 'monthly', 'monthly_anchor' => 32]],
    'empty' => [[]],
]);

it('visszakérdez: a kibontott balance transactiont és a fiókot olvassa, nem webhookot', function () {
    ($this->expected)(payout_day('2026-12-17'), ['interval' => 'daily']);

    Http::assertSent(fn (Request $r): bool => $r->method() === 'GET'
        && str_contains($r->url(), '/v1/payment_intents/pi_payout_probe')
        && str_contains(urldecode($r->url()), 'latest_charge.balance_transaction'));
    Http::assertSent(fn (Request $r): bool => $r->method() === 'GET' && str_ends_with($r->url(), '/v1/account'));
    Http::assertSentCount(2);
});

it('nem kibontott vagy hiányzó balance transactionnél null, és a fiókot sem kérdezi', function () {
    Http::fake([
        'api.stripe.com/v1/payment_intents/*' => Http::response(payout_intent(null)),
        'api.stripe.com/v1/account' => Http::response(payout_account(['interval' => 'daily'])),
    ]);

    expect($this->gateway->expectedPayout('pi_payout_probe'))->toBeNull();
    Http::assertSentCount(1);
});

it('hibás válasznál null, nem kivétel és nem találgatás', function (string $which) {
    Http::fake([
        'api.stripe.com/v1/payment_intents/*' => $which === 'intent'
            ? Http::response(['error' => ['type' => 'api_error']], 500)
            : Http::response(payout_intent(payout_day('2026-12-17'))),
        'api.stripe.com/v1/account' => $which === 'account'
            ? Http::response(['error' => ['type' => 'api_error']], 500)
            : Http::response(payout_account(['interval' => 'daily'])),
    ]);

    expect($this->gateway->expectedPayout('pi_payout_probe'))->toBeNull();
})->with(['intent', 'account']);

it('másik objektumról szóló válaszra null', function () {
    Http::fake([
        'api.stripe.com/v1/payment_intents/*' => Http::response(payout_intent(payout_day('2026-12-17'), 'pi_somebody_else')),
        'api.stripe.com/v1/account' => Http::response(payout_account(['interval' => 'daily'])),
    ]);

    expect($this->gateway->expectedPayout('pi_payout_probe'))->toBeNull();
});

it('útvonalba nem illő hivatkozásnál null és nincs hívás', function () {
    Http::fake();

    expect($this->gateway->expectedPayout('../account'))->toBeNull();
    Http::assertNothingSent();
});
