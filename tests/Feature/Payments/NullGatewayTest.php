<?php

declare(strict_types=1);

use App\Modules\Payments\Domain\Contracts\PaymentGateway;
use App\Modules\Payments\Domain\Gateway\OffSessionRequest;
use App\Modules\Payments\Domain\Gateway\PaymentIntentRequest;
use App\Modules\Payments\Domain\Gateway\PaymentIntentStatus;
use App\Modules\Payments\Domain\Gateway\RefundRequest;
use App\Modules\Payments\Domain\Gateway\SetupIntentRequest;
use App\Modules\Payments\Domain\WebhookNotVerified;
use App\Modules\Payments\Infrastructure\NullGateway;
use App\Modules\Platform\Domain\Contracts\TenantContext;
use App\Modules\Platform\Domain\Money\Currency;
use App\Modules\Platform\Domain\Money\Money;
use App\Modules\Platform\Domain\Tenancy\Mode;
use App\Modules\Platform\Domain\Tenancy\TenantContextMissing;
use App\Modules\Platform\Infrastructure\Eloquent\Tenant;
use Tests\Concerns\RefreshesSchema;

uses(RefreshesSchema::class);

/**
 * A Null driver az, amin MA fut az egész rendszer: a `PAYMENTS_LIVE` hamis,
 * tehát minden fizetési út ezen megy keresztül. Kevésbé mérni, mint az éles
 * adaptert, pont fordítva volna helyes.
 */
beforeEach(function () {
    $this->context = app(TenantContext::class);
    $this->tenant = Tenant::create(['slug' => 'alpha', 'name' => 'Alpha Kft.', 'timezone' => 'Europe/Budapest']);
    $this->context->bind($this->tenant->id, Mode::Test);

    $this->gateway = app(NullGateway::class);
    $this->huf = new Currency('HUF', 0);
});

it('a kontraktus minden művelete válaszol', function () {
    expect($this->gateway)->toBeInstanceOf(PaymentGateway::class);

    $setup = $this->gateway->createSetupIntent(new SetupIntentRequest('cus_1', 'setup-1'));
    $intent = $this->gateway->createPaymentIntent(new PaymentIntentRequest(
        Money::of(31_000, $this->huf), 'cus_1', 'pay-1'
    ));
    $mit = $this->gateway->confirmOffSession(new OffSessionRequest(
        Money::of(31_000, $this->huf), 'cus_1', 'pm_1', 'mandate-1', 'mit-1'
    ));
    $refund = $this->gateway->refund(new RefundRequest('pi_1', Money::of(10_000, $this->huf), 'refund-1'));

    expect($setup->status)->toBe(PaymentIntentStatus::Succeeded)
        ->and($intent->status)->toBe(PaymentIntentStatus::Succeeded)
        ->and($intent->amount->amountMinor)->toBe(31_000)
        ->and($mit->status)->toBe(PaymentIntentStatus::Succeeded)
        ->and($refund->amount->amountMinor)->toBe(10_000);

    // Nincs mit leválasztani, és ez nem hiba.
    $this->gateway->detachPaymentMethod('pm_1');

    // Minden hivatkozás a null driveré, félreérthetetlenül: egy `pi_…` alakú
    // sztring innen a naplóban azt sugallná, hogy valódi fizetés történt.
    expect($setup->reference)->toStartWith('null_seti_')
        ->and($intent->reference)->toStartWith('null_pi_')
        ->and($refund->reference)->toStartWith('null_re_');
});

it('ugyanaz a művelet ugyanazt a hivatkozást kapja', function () {
    // Véletlen hivatkozással egy hibás újrapróbálási út is helyesnek látszana
    // minden tesztben.
    $request = new PaymentIntentRequest(Money::of(31_000, $this->huf), 'cus_1', 'pay-ismetelt');

    expect($this->gateway->createPaymentIntent($request)->reference)
        ->toBe($this->gateway->createPaymentIntent($request)->reference);
});

it('két bérlő ugyanarra a kulcsra KÜLÖN hivatkozást kap', function () {
    // A hivatkozás szerinti visszakeresés pont az, amit a webhook-feldolgozás
    // csinál: közös hivatkozással az átlépné a bérlőhatárt.
    $request = new PaymentIntentRequest(Money::of(31_000, $this->huf), 'cus_1', 'pay-1');
    $first = $this->gateway->createPaymentIntent($request)->reference;

    $beta = $this->context->runFor($this->tenant->id, fn () => Tenant::create([
        'slug' => 'beta', 'name' => 'Beta', 'timezone' => 'UTC',
    ]), Mode::Test);
    $this->context->bind($beta->id, Mode::Test);

    expect(app(NullGateway::class)->createPaymentIntent($request)->reference)->not->toBe($first);
});

it('bérlő kötése nélkül nem ad hivatkozást', function () {
    $this->context->forget();

    expect(fn () => $this->gateway->createPaymentIntent(
        new PaymentIntentRequest(Money::of(31_000, $this->huf), 'cus_1', 'pay-1')
    ))->toThrow(TenantContextMissing::class);
});

it('webhookot soha nem hitelesít', function () {
    // Nincs aláírási sémája. „Hitelesítve" választ adni annyi, mint megtanítani
    // a rendszert egy aláíratlan törzs elfogadására — a 4. tiltás.
    $verification = $this->gateway->verifyWebhook('{}', []);

    expect($verification->verified)->toBeFalse()
        ->and(fn () => $verification->eventIdOrFail())->toThrow(WebhookNotVerified::class);
});

it('az eseményt a saját alakjában olvassa, és a hiányost elutasítja', function () {
    $event = $this->gateway->parseEvent((string) json_encode([
        'id' => 'evt_1', 'type' => 'payment.succeeded',
        'object_reference' => 'pi_1', 'occurred_at' => '2026-09-14T00:00:00+00:00',
    ]));

    expect($event->objectReference)->toBe('pi_1');

    expect(fn () => $this->gateway->parseEvent('nem json'))->toThrow(InvalidArgumentException::class)
        ->and(fn () => $this->gateway->parseEvent('{"id":"evt_1"}'))->toThrow(InvalidArgumentException::class);
});

it('a képességei között nincs olyan, amit egy fake nem tud', function () {
    // A Null driver nem „majdnem éles": amit nem tud utánozni, azt nem is
    // hirdeti.
    $capabilities = $this->gateway->capabilities();

    expect($capabilities->supports('recurring'))->toBeTrue()
        ->and($capabilities->supports('three_ds'))->toBeFalse()
        ->and($capabilities->supports('payout_reporting'))->toBeFalse();
});

it('a null driver lemondása lemondás, és visszatérítést nem talál', function () {
    // Ez a driver fut ma minden fizetési úton, tehát a kontraktus új felei is
    // mérendők rajta.
    $cancel = $this->gateway->cancelPaymentIntent('pi_null', 'cancel:1');

    expect($cancel->status)->toBe(PaymentIntentStatus::Canceled)
        ->and($cancel->reference)->toBe('pi_null');

    // Semmit nem tárol, tehát nincs mit megtalálni — és ez a helyes válasz,
    // nem egy kitalált siker.
    expect($this->gateway->findRefund('pi_null', 'refund:1', Money::of(100, $this->huf)))->toBeNull();
});

it('a Null driver nem dönt el fizetés-kimenetet visszakérdezésre sem', function () {
    // A „sikerült" válasz itt azt jelentené, hogy egy hamis eldönti egy
    // fizetés sorsát. Nincs mit tárolnia, tehát nincs mit mondania.
    expect($this->gateway->findPaymentIntent('pi_barmi', Money::of(31_000, new Currency('HUF', 0))))
        ->toBeNull();
});
