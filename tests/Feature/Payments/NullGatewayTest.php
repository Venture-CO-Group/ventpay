<?php

declare(strict_types=1);

use App\Modules\Payments\Domain\Contracts\PaymentGateway;
use App\Modules\Payments\Domain\Gateway\OffSessionRequest;
use App\Modules\Payments\Domain\Gateway\PaymentIntentRequest;
use App\Modules\Payments\Domain\Gateway\PaymentIntentStatus;
use App\Modules\Payments\Domain\Gateway\RefundRequest;
use App\Modules\Payments\Domain\Gateway\SetupIntentRequest;
use App\Modules\Payments\Domain\UnsupportedCapability;
use App\Modules\Platform\Domain\Contracts\TenantContext;
use App\Modules\Platform\Domain\Money\Currency;
use App\Modules\Platform\Domain\Money\Money;
use App\Modules\Platform\Domain\Tenancy\TenantContextMissing;
use App\Modules\Platform\Infrastructure\Eloquent\Tenant;
use Illuminate\Support\Str;
use Tests\Concerns\RefreshesSchema;

uses(RefreshesSchema::class);

/**
 * A tenanthoz kötés nem díszlet: az idempotencia-kulcs csak tenanton belül
 * egyedi, ezért a determinisztikus azonosítók a tenantot is beleszámítják.
 */
beforeEach(function () {
    $tenant = Tenant::create([
        'slug' => 'null-'.Str::random(6), 'name' => 'Null Kft.', 'timezone' => 'Europe/Budapest',
    ]);

    app(TenantContext::class)->bind($tenant->id);

    $this->gateway = app(PaymentGateway::class);
    $this->huf = new Currency('HUF', 0);
});

it('a Null gateway nem megy ki a hálózatra', function () {
    // Http::fake() nélkül, szándékosan: a fake elnyelné a kimenő hívást, a
    // globális preventStrayRequests viszont kivételt dob rá. A „nem dobott"
    // itt maga az állítás.
    $result = $this->gateway->createPaymentIntent(new PaymentIntentRequest(
        amount: Money::of(12_700, $this->huf),
        customerReference: 'cus_alpha',
        idempotencyKey: 'op-1',
    ));

    expect($result->reference)->not->toBeEmpty();
});

it('ugyanarra a kulcsra ugyanazt a hivatkozást adja', function () {
    // Determinisztikus, nem véletlen: egy megismételt job ugyanazt a kulcsot
    // küldi, és ugyanazt kell visszakapnia — különben a teszt zöld lenne
    // olyankor is, amikor az idempotencia nem működik.
    $first = $this->gateway->createPaymentIntent(new PaymentIntentRequest(
        amount: Money::of(12_700, $this->huf),
        customerReference: 'cus_alpha',
        idempotencyKey: 'op-1',
    ));

    $second = $this->gateway->createPaymentIntent(new PaymentIntentRequest(
        amount: Money::of(12_700, $this->huf),
        customerReference: 'cus_alpha',
        idempotencyKey: 'op-1',
    ));

    $other = $this->gateway->createPaymentIntent(new PaymentIntentRequest(
        amount: Money::of(12_700, $this->huf),
        customerReference: 'cus_alpha',
        idempotencyKey: 'op-2',
    ));

    expect($first->reference)->toBe($second->reference)
        ->and($first->reference)->not->toBe($other->reference)
        ->and($first->status)->toBe(PaymentIntentStatus::Succeeded);
});

it('a hivatkozás megmondja magáról, hogy nem valódi', function () {
    $result = $this->gateway->createSetupIntent(new SetupIntentRequest(
        customerReference: 'cus_alpha',
        idempotencyKey: 'op-setup',
    ));

    expect($result->reference)->toStartWith('null_');
});

it('az off-session terhelés is determinisztikusan sikerül', function () {
    $result = $this->gateway->confirmOffSession(new OffSessionRequest(
        amount: Money::of(5_000, $this->huf),
        customerReference: 'cus_alpha',
        paymentMethodToken: 'pm_null',
        mandateReference: 'mandate-1',
        idempotencyKey: 'op-renewal',
    ));

    expect($result->status)->toBe(PaymentIntentStatus::Succeeded)
        ->and($result->requiresActionUrl)->toBeNull();
});

it('a visszatérítés összege pontosan a kért összeg', function () {
    $refund = $this->gateway->refund(new RefundRequest(
        paymentReference: 'null_pi_abc',
        amount: Money::of(2_700, $this->huf),
        idempotencyKey: 'op-refund',
    ));

    expect($refund->amount->amountMinor)->toBe(2_700)
        ->and($refund->amount->currency->code)->toBe('HUF');
});

it('a nem támogatott képességet kimondja, nem szimulálja', function () {
    // A core soha nem feltételez képességet (spec 12.1). A Null driver
    // 3DS-t nem tud, és ezt hibaként mondja ki, nem hamis sikerként.
    $capabilities = $this->gateway->capabilities();

    expect($capabilities->supports('recurring'))->toBeTrue()
        ->and($capabilities->supports('three_ds'))->toBeFalse()
        ->and(fn () => $capabilities->require('three_ds'))->toThrow(UnsupportedCapability::class);
});

it('ismeretlen képességnevet nem hazudik igaznak', function () {
    expect(fn () => $this->gateway->capabilities()->supports('teleportation'))
        ->toThrow(InvalidArgumentException::class);
});

it('webhookot soha nem hitelesít, mert nincs mivel', function () {
    // Egy „majdnem éles" Null driver itt igazat mondana, és a rendszer
    // aláírás-ellenőrzés nélkül fogadna el payloadot.
    $verification = $this->gateway->verifyWebhook('{}', ['Signature' => 'whatever']);

    expect($verification->verified)->toBeFalse()
        ->and($verification->reason)->not->toBeEmpty();
});

it('csak a saját, jól formált eseményét olvassa fel', function () {
    $event = $this->gateway->parseEvent(json_encode([
        'id' => 'evt_null_1',
        'type' => 'payment_intent.succeeded',
        'object_reference' => 'null_pi_abc',
        'occurred_at' => '2026-09-11T10:00:00+00:00',
    ], JSON_THROW_ON_ERROR));

    expect($event->id)->toBe('evt_null_1')
        ->and($event->type)->toBe('payment_intent.succeeded')
        ->and($event->objectReference)->toBe('null_pi_abc');

    expect(fn () => $this->gateway->parseEvent('not json'))->toThrow(InvalidArgumentException::class);
});

it('két tenant ugyanazzal a kulccsal nem kap azonos hivatkozást', function () {
    // Az idempotencia-kulcs uniqueje `(tenant_id, idempotency_key, endpoint)`,
    // tehát két tenant jogszerűen küldheti ugyanazt. Azonos hivatkozásnál egy
    // hivatkozás szerinti visszakeresés — épp ezt teszi a webhook-feldolgozás
    // — átmehetne a tenanthatáron.
    $request = new PaymentIntentRequest(
        amount: Money::of(1_000, $this->huf),
        customerReference: 'cus_alpha',
        idempotencyKey: 'ugyanaz-a-kulcs',
    );

    $first = $this->gateway->createPaymentIntent($request)->reference;

    $beta = Tenant::create(['slug' => 'beta-'.Str::random(6), 'name' => 'Beta', 'timezone' => 'UTC']);
    app(TenantContext::class)->bind($beta->id);

    expect(app(PaymentGateway::class)->createPaymentIntent($request)->reference)->not->toBe($first);
});

it('tenant kötés nélkül nem ad hivatkozást', function () {
    app(TenantContext::class)->forget();

    expect(fn () => $this->gateway->createPaymentIntent(new PaymentIntentRequest(
        amount: Money::of(1_000, $this->huf),
        customerReference: 'cus_alpha',
        idempotencyKey: 'k',
    )))->toThrow(TenantContextMissing::class);
});
