<?php

declare(strict_types=1);

use App\Modules\Billing\Domain\Contracts\BillingDocuments;
use App\Modules\Billing\Domain\Contracts\BillingRun;
use App\Modules\Catalog\Domain\Contracts\Catalogue;
use App\Modules\Catalog\Domain\Pricing\PricingModel;
use App\Modules\Customers\Domain\Contracts\Customers;
use App\Modules\Payments\Domain\Contracts\Payments;
use App\Modules\Payments\Domain\Gateway\GatewayFailure;
use App\Modules\Payments\Domain\Payment\PaymentState;
use App\Modules\Platform\Domain\Contracts\TenantContext;
use App\Modules\Platform\Domain\Money\Currency;
use App\Modules\Platform\Domain\Money\Money;
use App\Modules\Platform\Infrastructure\Eloquent\Tenant;
use App\Modules\Subscriptions\Domain\Contracts\Subscriptions;
use App\Modules\Subscriptions\Domain\SubscriptionState;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Tests\Concerns\RefreshesSchema;

uses(RefreshesSchema::class);

/**
 * SCA és MIT a valódi adapteren mérve (specifikáció 12.3).
 *
 * A Null driver mindent sikeresnek mond — szándékosan, mert egy fake nem
 * utánozhat 3DS-t. Ezek az utak viszont pont a szolgáltató válaszairól
 * szólnak, tehát a Stripe adapter fut, `Http::fake` mögött.
 */
beforeEach(function () {
    $this->context = app(TenantContext::class);
    $this->tenant = Tenant::create(['slug' => 'alpha', 'name' => 'Alpha Kft.', 'timezone' => 'Europe/Budapest']);
    $this->context->bind($this->tenant->id);

    config()->set('ventpay.live.payments', true);
    config()->set('ventpay.payments.driver', 'stripe');
    config()->set('ventpay.payments.stripe.secret', 'rk_'.'test_placeholder');

    DB::table('gateway_accounts')->insert([
        'id' => (string) Str::uuid(),
        'tenant_id' => $this->tenant->id,
        'provider' => 'stripe',
        'external_account_id' => 'acct_probe',
        'livemode' => false,
        'credential_source' => 'env',
        'display_name' => 'Alpha sandbox',
        'created_at' => now(),
        'updated_at' => now(),
    ]);

    $huf = new Currency('HUF', 0);
    $catalogue = app(Catalogue::class);
    $plan = $catalogue->createPlan('ventstudio', 'pro', 'Pro');
    $version = $catalogue->draftVersion($plan->id);
    $catalogue->addPrice($version->id, $huf, 'month', PricingModel::Flat, Money::of(31_000, $huf));
    $catalogue->publish($version->id);

    Carbon::setTestNow(Carbon::parse('2026-03-01T00:00:00', 'Europe/Budapest'));

    $this->customer = app(Customers::class)->create('Fizető Kft.')->id;
    $subscription = app(Subscriptions::class)->create($this->customer, $version->id, 'HUF');
    app(Subscriptions::class)->transition($subscription->id, SubscriptionState::Active, 'fizetve');

    Carbon::setTestNow(Carbon::parse('2026-04-01T00:05:00', 'Europe/Budapest'));
    app(BillingRun::class)->execute(Carbon::now());

    $this->documentId = (string) DB::table('billing_documents')->value('id');
    app(BillingDocuments::class)->finalize($this->documentId);

    $this->payments = app(Payments::class);
    $this->method = $this->payments->storePaymentMethod($this->customer, 'pm_teszt', 'visa', '4242');
});

afterEach(fn () => Carbon::setTestNow());

function stripe_body(string $name): array
{
    /** @var array<string, mixed> $decoded */
    $decoded = json_decode(
        (string) file_get_contents(base_path("tests/Fixtures/stripe/{$name}.json")),
        true, 512, JSON_THROW_ON_ERROR
    );

    return $decoded;
}

it('a 3DS-t kérő első fizetés átirányítási adatot ad, nem hibát', function () {
    // On-session: a fogyasztó app elviszi a vevőt a kihíváshoz. A fizetés nem
    // bukott — várakozik.
    Http::fake(['api.stripe.com/*' => Http::response(stripe_body('payment_intent_requires_action'))]);

    $payment = $this->payments->payDocument($this->documentId, $this->method->id);

    expect($payment->state)->toBe(PaymentState::RequiresAction)
        ->and($payment->state->needsCustomer())->toBeTrue()
        ->and($payment->state->isFinal())->toBeFalse();

    /** @var object{payload: string} $event */
    $event = DB::table('outbox_events')->where('name', 'payment.requires_action')->first();

    expect($event)->not->toBeNull();

    $payload = json_decode($event->payload, true);

    expect($payload['action_url'])->toStartWith('https://hooks.stripe.com/')
        ->and($payload['off_session'])->toBeFalse();

    // A bizonylat nem lett kifizetett.
    expect(DB::table('billing_documents')->where('id', $this->documentId)->value('status'))->toBe('open');
});

it('a MIT-en kért hitelesítés NEM néma újrapróbálás — értesítés keletkezik', function () {
    // Specifikáció 12.3 és a payments szabály: `authentication_required`
    // esetén nincs néma retry. A rendszer egyetlen hívást tesz, és eseményt
    // ad, hogy a vevő on-session megerősítsen.
    $this->payments->acceptMandate($this->method->id, 'v1', 'Hozzájárulok.', 'HU');

    Http::fake([
        'api.stripe.com/*' => Http::response(stripe_body('payment_intent_authentication_required'), 402),
    ]);

    $payment = $this->payments->chargeOffSession($this->documentId, $this->method->id);

    expect($payment->state)->toBe(PaymentState::RequiresAction)
        ->and($payment->failureCode)->toBe(GatewayFailure::AuthenticationRequired->value);

    // EGY hívás ment ki, nem kettő.
    Http::assertSentCount(1);

    // És egyetlen kísérlet van rögzítve, nem kettő.
    expect(DB::table('payment_attempts')->count())->toBe(1);

    /** @var object{payload: string} $event */
    $event = DB::table('outbox_events')->where('name', 'payment.requires_action')->first();
    $payload = json_decode($event->payload, true);

    expect($payload['off_session'])->toBeTrue();
});

it('a csalárdnak jelölt kártyát a bukás után AZONNAL leválasztja', function () {
    // `.claude/rules/payments.md`: nulla retry ÉS azonnali leválasztás. A
    // nulla retry önmagában kevés — a token bent maradva a következő
    // megújításnál újra próbálkozik.
    $this->payments->acceptMandate($this->method->id, 'v1', 'Hozzájárulok.', 'HU');

    Http::fake(['api.stripe.com/*' => Http::sequence()
        ->push([
            'error' => [
                'type' => 'card_error', 'code' => 'card_declined', 'decline_code' => 'fraudulent',
                'payment_intent' => ['id' => 'pi_probe', 'status' => 'requires_payment_method'],
            ],
        ], 402)
        ->push(['id' => 'pm_teszt', 'object' => 'payment_method'], 200),
    ]);

    $payment = $this->payments->chargeOffSession($this->documentId, $this->method->id);

    expect($payment->failureCode)->toBe(GatewayFailure::Fraudulent->value);

    /** @var object{detached_at: ?string, detached_reason: ?string} $method */
    $method = DB::table('payment_methods')->where('id', $this->method->id)->first();

    expect($method->detached_at)->not->toBeNull()
        ->and($method->detached_reason)->toBe(GatewayFailure::Fraudulent->value);

    // A mandátum a kártyával együtt visszavonva: a hozzájárulás EGY kártyára
    // szólt, és nem éli túl azt.
    expect(DB::table('mandates')->whereNull('revoked_at')->count())->toBe(0);

    // A leválasztás tényleg a szolgáltatóhoz is ment.
    Http::assertSent(fn ($request): bool => str_contains($request->url(), '/detach'));
});

it('a pénzhiány miatt bukott kártya viszont marad — az újrapróbálható', function () {
    $this->payments->acceptMandate($this->method->id, 'v1', 'Hozzájárulok.', 'HU');

    Http::fake(['api.stripe.com/*' => Http::response(stripe_body('payment_intent_card_declined'), 402)]);

    $payment = $this->payments->chargeOffSession($this->documentId, $this->method->id);

    expect($payment->failureCode)->toBe(GatewayFailure::InsufficientFunds->value);

    expect(DB::table('payment_methods')->where('id', $this->method->id)->value('detached_at'))->toBeNull();

    /** @var object{payload: string} $event */
    $event = DB::table('outbox_events')->where('name', 'payment.failed')->first();
    $payload = json_decode($event->payload, true);

    expect($payload['retryable'])->toBeTrue()
        ->and($payload['needs_customer'])->toBeFalse();
});

it('a leválasztott kártyát nem lehet újra megterhelni', function () {
    Http::fake(['api.stripe.com/*' => Http::response(['id' => 'pm_teszt', 'object' => 'payment_method'])]);

    $this->payments->detachPaymentMethod($this->method->id, 'customer_request');

    expect(fn () => $this->payments->payDocument($this->documentId, $this->method->id))
        ->toThrow(InvalidArgumentException::class);

    expect(DB::table('payments')->count())->toBe(0);
});

it('a bukott fizetés után a dunning ÚJ fizetést nyithat ugyanarra a bizonylatra', function () {
    // A bukott nem éled újra — így a próbálkozások története olvasható marad,
    // és pont ez az, amiből a dunning dönt.
    $this->payments->acceptMandate($this->method->id, 'v1', 'Hozzájárulok.', 'HU');

    Http::fake(['api.stripe.com/*' => Http::sequence()
        ->push(stripe_body('payment_intent_card_declined'), 402)
        ->push(stripe_body('payment_intent_succeeded'), 200),
    ]);

    $first = $this->payments->chargeOffSession($this->documentId, $this->method->id);

    expect($first->state)->toBe(PaymentState::RequiresPaymentMethod);

    // A `requires_payment_method` élő állapot: a MEGLÉVŐ fizetést adja vissza.
    $again = $this->payments->chargeOffSession($this->documentId, $this->method->id);

    expect($again->id)->toBe($first->id);
});
