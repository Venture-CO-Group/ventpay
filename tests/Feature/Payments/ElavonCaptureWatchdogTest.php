<?php

declare(strict_types=1);

use App\Modules\Platform\Domain\Contracts\TenantContext;
use App\Modules\Platform\Domain\Tenancy\Mode;
use App\Modules\Platform\Infrastructure\Eloquent\Tenant;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Tests\Concerns\CreatesBillingDocuments;
use Tests\Concerns\RefreshesSchema;

uses(RefreshesSchema::class, CreatesBillingDocuments::class);

/**
 * Tulajdonosi döntés (Tamás, 2026-11-05, A opció): az Elavon kereskedő által
 * kezdeményezett megújítása `authorized` + `isAuthorized` válasszal fizetett
 * marad, és egy napi watchdog visszaolvassa: ami 3 nap után sincs capture-ölve,
 * vagy voidolták / lejárt, riadó (outbox-riadó → napló, harang, üzemeltetői
 * e-mail). A HUMAN-QUEUE #142 „havi kézi ellenőrzés” helyett.
 */
const WATCH_BASE = 'https://uat.api.converge.eu.elavonaws.com';

beforeEach(function () {
    Http::preventStrayRequests();
    config()->set('ventpay.payments.elavon.merchant_alias', 'sandboxalias');
    config()->set('ventpay.payments.elavon.secret_key', 'sk_sandbox_testing_000');
    config()->set('ventpay.payments.elavon.sandbox_base_url', WATCH_BASE);

    $this->tenant = Tenant::create(['slug' => 'watch', 'name' => 'Watch Kft.', 'timezone' => 'Europe/Budapest']);
    $this->context = app(TenantContext::class);
    $this->context->bind($this->tenant->id, Mode::Test);
    DB::table('gateway_accounts')->insert([
        'id' => (string) Str::uuid(), 'tenant_id' => $this->tenant->id, 'provider' => 'elavon',
        'external_account_id' => 'merchantdemo0001', 'livemode' => false, 'credential_source' => 'env',
        'display_name' => 'Elavon sandbox', 'created_at' => now(), 'updated_at' => now(),
    ]);
    $this->sales = new ArrayObject;
    Http::fake(function (Request $request) {
        if (preg_match('#/transactions/(\w+)$#', $request->url(), $m) !== 1) {
            return Http::response(['status' => 404], 404);
        }
        $sale = $this->sales[$m[1]] ?? null;

        return match (true) {
            $sale === null => Http::response(['status' => 404], 404),
            $sale === 503 => Http::response(['status' => 503], 503),
            default => Http::response($sale),
        };
    });
});

/** A succeeded Elavon renewal recorded paid $daysAgo days ago, its sale answering $state; returns the payment's id. */
function watch_payment(string $state, int $daysAgo, string $provider = 'elavon', ?string $sale = null): string
{
    $document = test()->createBillingDocument(test()->tenant->id, 'HUF');
    $customer = (string) DB::table('billing_documents')->where('id', $document)->value('customer_id');
    $method = (string) Str::uuid();
    DB::table('payment_methods')->insert([
        'id' => $method, 'tenant_id' => test()->tenant->id, 'customer_id' => $customer, 'gateway_token' => 'card'.Str::random(12),
        'provider' => $provider, 'created_at' => now(), 'updated_at' => now(),
    ]);
    $id = (string) Str::uuid();
    $sale ??= 'sale'.Str::lower(Str::random(16));
    DB::table('payments')->insert([
        'id' => $id, 'tenant_id' => test()->tenant->id, 'billing_document_id' => $document, 'customer_id' => $customer,
        'payment_method_id' => $method, 'state' => 'succeeded', 'amount_minor' => 31_000, 'currency' => 'HUF',
        'gateway_reference' => $sale, 'settled_at' => now()->subDays($daysAgo), 'created_at' => now()->subDays($daysAgo), 'updated_at' => now()->subDays($daysAgo),
    ]);
    test()->sales[$sale] = ['href' => WATCH_BASE.'/transactions/'.$sale, 'id' => $sale, 'type' => 'sale', 'state' => $state,
        'isAuthorized' => true, 'total' => ['amount' => '31000.00', 'currencyCode' => 'HUF'], 'shopperInteraction' => 'merchantInitiated'];

    return $id;
}

/** @return list<array<string, mixed>> */
function watch_alarms(string $name): array
{
    return test()->context->runFor(test()->tenant->id, fn () => DB::table('outbox_events')->where('name', $name)->pluck('payload')
        ->map(fn ($payload) => (array) json_decode((string) $payload, true))->all(), Mode::Test);
}

it('riaszt, ha egy sikeresnek vett Elavon-megújítás 3 nap után is csak authorized — egyszer, azonosítókkal; a capture-ölt nem', function () {
    $stuck = watch_payment('authorized', 4);
    watch_payment('captured', 4);
    watch_payment('settled', 5);
    $this->context->forget();

    $this->artisan('ventpay:check-captures')->expectsOutputToContain('1 newly not captured')->assertSuccessful();
    $this->artisan('ventpay:check-captures')->assertSuccessful();

    $alarms = watch_alarms('payment.mit_uncaptured');
    expect($alarms)->toHaveCount(1)
        ->and($alarms[0])->toMatchArray(['payment_id' => $stuck, 'provider_state' => 'authorized'])
        ->and(collect(array_keys($alarms[0]))->sort()->values()->all())->toBe(['billing_document_id', 'payment_id', 'provider_state', 'settled_at']) // ids only
        ->and(watch_alarms('payment.mit_charge_lost'))->toBe([]);
    // Only read: nothing written to Elavon.
    Http::assertNotSent(fn (Request $request) => $request->method() !== 'GET');
    $this->context->bind($this->tenant->id, Mode::Test);
    expect(DB::table('payments')->where('id', $stuck)->value('state'))->toBe('succeeded');
});

it('a 3 napnál frissebbet, a 14 napnál régebbit és a nem Elavon-fizetést nem olvassa', function () {
    watch_payment('authorized', 2);
    watch_payment('authorized', 15);
    watch_payment('authorized', 5, 'stripe', 'pi0001aaaa');
    $this->context->forget();

    $this->artisan('ventpay:check-captures')->assertSuccessful();

    Http::assertNothingSent();
    expect(watch_alarms('payment.mit_uncaptured'))->toBe([]);
});

it('a voidolt vagy lejárt megújítás riadó — a fizetés sikeres marad, ember dönt', function (string $state) {
    $lost = watch_payment($state, 6);
    $this->context->forget();

    $this->artisan('ventpay:check-captures')->expectsOutputToContain('1 newly lost')->assertSuccessful();

    expect(watch_alarms('payment.mit_charge_lost'))->toHaveCount(1)
        ->and(watch_alarms('payment.mit_charge_lost')[0])->toMatchArray(['payment_id' => $lost, 'provider_state' => $state]);
})->with(['voided', 'expired', 'declined', 'rejected']);

function watch_refund(string $payment, int $minor, string $state): void
{
    DB::table('refunds')->insert(['id' => (string) Str::uuid(), 'tenant_id' => test()->tenant->id, 'payment_id' => $payment, 'amount_minor' => $minor,
        'currency' => 'HUF', 'state' => $state, 'reason_code' => 'requested_by_customer', 'created_at' => now(), 'updated_at' => now()]);
}

it('a saját teljes visszatérítésünkkel voidolt megújítás nem riaszt; a részben visszatérített elveszett és a függő visszatérítésű ragadt igen', function () {
    watch_refund(watch_payment('voided', 6), 31_000, 'succeeded');
    $partlyGivenBack = watch_payment('voided', 6);
    watch_refund($partlyGivenBack, 1_000, 'succeeded');
    $pending = watch_payment('authorized', 6);
    watch_refund($pending, 1_000, 'pending');
    $this->context->forget();

    $this->artisan('ventpay:check-captures')->assertSuccessful();

    expect(array_column(watch_alarms('payment.mit_charge_lost'), 'payment_id'))->toBe([$partlyGivenBack])
        ->and(array_column(watch_alarms('payment.mit_uncaptured'), 'payment_id'))->toBe([$pending]);
});

it('az Elavon nem ismeri, vagy más összeggel ismeri: ellentmondás, riadó', function () {
    $gone = watch_payment('captured', 6);
    unset($this->sales[(string) DB::table('payments')->where('id', $gone)->value('gateway_reference')]);
    $other = watch_payment('captured', 7);
    $this->sales[(string) DB::table('payments')->where('id', $other)->value('gateway_reference')]['total'] = ['amount' => '30000.00', 'currencyCode' => 'HUF'];
    $this->context->forget();

    $this->artisan('ventpay:check-captures')->assertSuccessful();

    $alarms = collect(watch_alarms('payment.mit_charge_lost'))->pluck('provider_state', 'payment_id')->all();
    expect($alarms)->toHaveCount(2)->and($alarms[$other])->toBe('amount_mismatch')->and($alarms[$gone])->toBe('not_found');
});

it('a settlementDelayed elszámolás alatt van: nincs riadó; a ragadt, majd lejárt megújítás a második riadót is kapja', function () {
    watch_payment('settlementDelayed', 4);
    $stuck = watch_payment('authorized', 4);
    $this->context->forget();

    $this->artisan('ventpay:check-captures')->assertSuccessful();
    $this->context->bind($this->tenant->id, Mode::Test);
    $this->sales[(string) DB::table('payments')->where('id', $stuck)->value('gateway_reference')]['state'] = 'expired';
    $this->context->forget();
    $this->artisan('ventpay:check-captures')->expectsOutputToContain('1 newly lost')->assertSuccessful();

    expect(array_column(watch_alarms('payment.mit_uncaptured'), 'payment_id'))->toBe([$stuck])
        ->and(array_column(watch_alarms('payment.mit_charge_lost'), 'payment_id'))->toBe([$stuck]);
});

it('egy olvashatatlan eladás nem állítja meg a többit, és a futás hibával zárul (az ütemező riaszt)', function () {
    $unreadable = watch_payment('authorized', 4);
    $this->sales[(string) DB::table('payments')->where('id', $unreadable)->value('gateway_reference')] = 503;
    $stuck = watch_payment('authorized', 5);
    $this->context->forget();
    Log::spy();

    $this->artisan('ventpay:check-captures')->assertFailed();

    expect(array_column(watch_alarms('payment.mit_uncaptured'), 'payment_id'))->toBe([$stuck]);
    Log::shouldHaveReceived('error')->withArgs(fn (string $message, array $context): bool => $message === 'A renewal could not be read back from the provider.'
        && $context['payment_id'] === $unreadable);
});

it('a két riadó a riasztási listán van, e-mailben is, és a watchdog naponta fut', function () {
    // Elavon's own state word rides in the payload: an operator's alarm, never a tenant's webhook (seventh prohibition).
    expect(config('ventpay.webhooks.deliverable'))->not->toContain('payment.mit_uncaptured')->not->toContain('payment.mit_charge_lost');
    expect(config('ventpay.outbox.alarms'))->toContain('payment.mit_uncaptured')->toContain('payment.mit_charge_lost')
        ->and(config('ventpay.alerts.mail_alarms'))->toContain('payment.mit_uncaptured')->toContain('payment.mit_charge_lost');
    $event = collect(app(Schedule::class)->events())->first(fn ($e) => $e->description === 'ventpay:check-captures');
    expect($event)->not->toBeNull()->and($event->expression)->toBe('45 5 * * *');
});

it('a plafon feletti ablak hibával zárja a futást — a legrégebbi akkor is riaszt', function () {
    config()->set('ventpay.payments.capture_watch_ceiling', 1);
    $oldest = watch_payment('expired', 10);
    watch_payment('authorized', 4);
    $this->context->forget();

    $this->artisan('ventpay:check-captures')->assertFailed();

    expect(array_column(watch_alarms('payment.mit_charge_lost'), 'payment_id'))->toBe([$oldest])
        ->and(watch_alarms('payment.mit_uncaptured'))->toBe([]);
});

it('élő megújítást kikapcsolt PAYMENTS_LIVE mellett nem olvas vissza, de a futás hibával zárul', function () {
    config()->set('ventpay.live.payments', false);
    $this->context->bind($this->tenant->id, Mode::Live);
    watch_payment('authorized', 5);
    $this->context->forget();
    Log::spy();

    $this->artisan('ventpay:check-captures')->assertFailed();

    Http::assertNothingSent();
    Log::shouldHaveReceived('error')->withArgs(fn (string $message, array $context): bool => $message === 'Live renewals taken as paid cannot be read back while live payments are off.'
        && $context['mode'] === 'live' && $context['payments'] === 1)->once();
});

it('ismeretlen bérlőre hibával áll meg', function () {
    $this->context->forget();

    $this->artisan('ventpay:check-captures', ['--tenant' => (string) Str::uuid()])->assertFailed();
});
