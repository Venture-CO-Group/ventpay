<?php

declare(strict_types=1);

use App\Modules\Payments\Domain\Contracts\ChargingPolicy;

/**
 * Terhelhet-e a ventPay (HUMAN-QUEUE #109 b, tulajdonosi döntés 2026-10-12):
 * élő kapcsolóval igen; kapcsoló nélkül CSAK akkor, ha a konfigurált gateway
 * teszt-módra képes és a hitelesítője bizonyítja a teszt módot (Stripe test
 * kulcs). A Null driver „sikere" nem pénz, tehát vele kapcsoló nélkül soha.
 */
function charging(string $driver, bool $live, string $stripeSecret = ''): bool
{
    config()->set('ventpay.payments.driver', $driver);
    config()->set('ventpay.live.payments', $live);
    config()->set('ventpay.payments.stripe.secret', $stripeSecret);

    return app(ChargingPolicy::class)->mayCharge();
}

it('élő kapcsolóval terhel', function () {
    expect(charging('stripe', true, 'sk_'.'live_abc'))->toBeTrue();
});

it('kapcsoló nélkül, Stripe test kulccsal terhel (teszt mód)', function (string $key) {
    expect(charging('stripe', false, $key))->toBeTrue();
})->with(['sk_test_abc', 'rk_test_abc']);

it('kapcsoló nélkül a Null driverrel nem terhel — a null „siker" nem pénz', function () {
    expect(charging('null', false))->toBeFalse();
});

it('kapcsoló nélkül élő vagy ismeretlen kulccsal nem terhel', function (string $key) {
    expect(charging('stripe', false, $key))->toBeFalse();
})->with(['sk_'.'live_abc', '', 'pk_test_abc']);

it('kapcsoló nélkül teszt-módra nem képes gateway-jel nem terhel', function () {
    expect(charging('simplepay', false, 'sk_test_abc'))->toBeFalse();
});

it('ismeretlen driverrel nem terhel', function () {
    expect(charging('barion', false))->toBeFalse();
});

it('élesben a Null driverrel élő kapcsoló mellett sem terhel — a „siker" nem pénz', function () {
    app()->detectEnvironment(fn () => 'production');

    expect(charging('null', true))->toBeFalse();
});
