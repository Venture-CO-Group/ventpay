<?php

declare(strict_types=1);

use App\Modules\Payments\Domain\Contracts\PayoutReporting;
use App\Modules\Payments\Infrastructure\Stripe\StripeGateway;
use App\Modules\Platform\Domain\Contracts\TenantContext;
use App\Modules\Platform\Domain\Tenancy\Mode;
use App\Modules\Platform\Infrastructure\Eloquent\Tenant;
use Illuminate\Http\Client\ConnectionException;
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
function payout_intent(?int $availableOn, string $reference = 'pi_payout_probe', string $status = 'pending'): array
{
    return [
        'id' => $reference,
        'object' => 'payment_intent',
        'latest_charge' => [
            'id' => 'ch_payout_probe',
            'balance_transaction' => $availableOn === null ? 'txn_payout_probe' : [
                'id' => 'txn_payout_probe',
                'available_on' => $availableOn,
                'status' => $status,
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
    // Pinned: the fixtures' dates are real calendar days, and the adapter
    // refuses a day that is already past.
    Carbon::setTestNow(Carbon::parse('2026-12-10 12:00:00', 'UTC'));
    $this->tenant = Tenant::create(['slug' => 'alpha', 'name' => 'Alpha Kft.', 'timezone' => 'Europe/Budapest']);
    app(TenantContext::class)->bind($this->tenant->id, Mode::Test);
    config()->set('ventpay.payments.stripe.secret', 'rk_'.'test_placeholder');

    DB::table('gateway_accounts')->insert([
        'id' => (string) Str::uuid(), 'tenant_id' => $this->tenant->id, 'provider' => 'stripe',
        'external_account_id' => 'acct_probe', 'livemode' => false, 'credential_source' => 'env',
        'display_name' => 'Alpha sandbox', 'created_at' => now(), 'updated_at' => now(),
    ]);

    $this->gateway = app(StripeGateway::class);

    // 2026-12-17 is a Thursday. One fake for the whole test, reading what the
    // helper sets: stubs registered later never win over earlier ones.
    $this->availableOn = payout_day('2026-12-17');
    $this->status = 'pending';
    $this->schedule = ['interval' => 'daily'];
    $this->intent = fn () => Http::response(payout_intent($this->availableOn, status: $this->status));
    $this->account = fn () => Http::response(payout_account($this->schedule));
    Http::fake([
        'api.stripe.com/v1/payment_intents/*' => fn () => ($this->intent)(),
        'api.stripe.com/v1/account' => fn () => ($this->account)(),
    ]);

    $this->expected = function (int $availableOn, array $schedule, string $reference = 'pi_payout_probe'): ?string {
        $this->availableOn = $availableOn;
        $this->schedule = $schedule;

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
    $this->intent = fn () => Http::response(payout_intent(null));

    expect($this->gateway->expectedPayout('pi_payout_probe'))->toBeNull();
    Http::assertSentCount(1);
});

it('hibás válasznál null, nem kivétel és nem találgatás', function (string $which) {
    $broken = fn () => Http::response(['error' => ['type' => 'api_error']], 500);

    $which === 'intent' ? $this->intent = $broken : $this->account = $broken;

    expect($this->gateway->expectedPayout('pi_payout_probe'))->toBeNull();
})->with(['intent', 'account']);

it('másik objektumról szóló válaszra null', function () {
    $this->intent = fn () => Http::response(payout_intent(payout_day('2026-12-17'), 'pi_somebody_else'));

    expect($this->gateway->expectedPayout('pi_payout_probe'))->toBeNull();
});

it('útvonalba nem illő hivatkozásnál null és nincs hívás', function () {
    expect($this->gateway->expectedPayout('../account'))->toBeNull();
    Http::assertNothingSent();
});

it('múltbeli napot nem mutat: az öreg fizetésre nincs „várható” dátum', function () {
    // A June payment opened in December must not read "expected: June 20".
    expect(($this->expected)(payout_day('2026-06-18'), ['interval' => 'weekly', 'weekly_anchor' => 'saturday']))->toBeNull()
        ->and(($this->expected)(payout_day('2026-12-01'), ['interval' => 'daily']))->toBeNull();
});

it('a mai nap és a jövő még mutatható, a számolt nap dönt, nem az available_on', function () {
    expect(($this->expected)(payout_day('2026-12-10'), ['interval' => 'daily']))->toBe('2026-12-10')
        // available_on past, but the schedule's next payout day (Fri 12-11) is ahead.
        ->and(($this->expected)(payout_day('2026-12-08'), ['interval' => 'weekly', 'weekly_anchor' => 'friday']))->toBe('2026-12-11')
        ->and(($this->expected)(payout_day('2027-03-01'), ['interval' => 'daily']))->toBe('2027-03-01');
});

it('nem pending balance transactionnél nincs dátum', function (string $status) {
    $this->status = $status;

    expect(($this->expected)(payout_day('2026-12-17'), ['interval' => 'daily']))->toBeNull();
})->with(['available', 'unknown', '']);

it('egyik új hívás sem megy Stripe-Account fejléccel', function () {
    ($this->expected)(payout_day('2026-12-17'), ['interval' => 'daily']);

    Http::assertSentCount(2);
    Http::assertNotSent(fn (Request $r): bool => $r->hasHeader('Stripe-Account'));
});

it('időtúllépésnél null, nem kivétel', function () {
    $this->intent = fn () => throw new ConnectionException('timed out');

    expect($this->gateway->expectedPayout('pi_payout_probe'))->toBeNull();
});

it('az olvasó útvonal rövid időkorlátja konfigurációból jön', function () {
    expect(config('ventpay.payments.expected_payout_timeout_seconds'))->toBe(3)
        ->and(config('ventpay.payments.expected_payout_connect_timeout_seconds'))->toBe(2);
});

it('a payoutDay invariánsai véletlen bemeneteken', function () {
    mt_srand(712);
    $weekdays = ['sunday', 'monday', 'tuesday', 'wednesday', 'thursday', 'friday', 'saturday'];
    $start = Carbon::parse('2026-12-10', 'UTC')->getTimestamp();

    for ($i = 0; $i < 400; $i++) {
        $available = Carbon::createFromTimestampUTC($start + mt_rand(0, 4 * 365) * 86_400)->startOfDay();
        $kind = mt_rand(0, 2);

        if ($kind === 0) {
            $schedule = ['interval' => 'daily'];
        } elseif ($kind === 1) {
            $anchor = $weekdays[mt_rand(0, 6)];
            $schedule = ['interval' => 'weekly', 'weekly_anchor' => $anchor];
        } else {
            $anchor = mt_rand(1, 31);
            $schedule = ['interval' => 'monthly', 'monthly_anchor' => $anchor];
        }

        $got = ($this->expected)($available->getTimestamp(), $schedule);

        expect($got)->not->toBeNull();

        $day = Carbon::parse((string) $got, 'UTC');

        expect($day->gte($available))->toBeTrue()
            ->and($day->lt($available->copy()->addDays(32)))->toBeTrue();

        if ($kind === 0) {
            expect($day->equalTo($available))->toBeTrue();
        }

        if ($kind === 1) {
            expect(strtolower($day->englishDayOfWeek))->toBe($anchor)
                ->and($day->lt($available->copy()->addDays(7)))->toBeTrue();
        }

        if ($kind === 2) {
            // The anchor day, or the month's last day when the month is shorter.
            expect($day->day)->toBe(min($anchor, $day->daysInMonth));
        }
    }
});
