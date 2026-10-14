<?php

declare(strict_types=1);

use App\Modules\Payments\Infrastructure\GatewayFactory;
use App\Modules\Payments\Infrastructure\Stripe\StripeGateway;
use App\Modules\Payments\Infrastructure\Stripe\StripeKeyGuard;
use App\Modules\Platform\Domain\Tenancy\Mode;
use App\Support\Drivers\LiveDriverDisabled;
use Symfony\Component\Process\Process;

/**
 * Teszt mód (deploy-test-mode, kemény szabály 1): `PAYMENTS_LIVE=false`
 * mellett a Stripe adapter futhat, de CSAK test kulccsal — ilyen kulccsal
 * valódi pénz nem mozdulhat. Élő kulccsal (`sk_live_`, `rk_live_`) az
 * alkalmazás el sem indul: a deploy preflight-ja (config:cache) bukik, és a
 * futó szín tovább szolgál.
 */
beforeEach(function () {
    config()->set('ventpay.payments.driver', 'stripe');
    config()->set('ventpay.live.payments', false);
});

it('kapcsoló nélkül, test kulccsal a Stripe adapter elkészül (teszt mód)', function (string $key) {
    config()->set('ventpay.payments.stripe.secret', $key);

    expect(app(GatewayFactory::class)->make())->toBeInstanceOf(StripeGateway::class);
})->with(['sk_test_abc', 'rk_test_abc']);

it('kapcsoló nélkül élő kulccsal a gyár sem ad adaptert', function (string $key) {
    config()->set('ventpay.payments.stripe.secret', $key);

    app(GatewayFactory::class)->make();
})->with(['sk_live_abc', 'rk_live_abc'])->throws(LiveDriverDisabled::class);

it('kapcsoló nélkül kulcs nélkül vagy ismeretlen alakú kulccsal sincs adapter', function (string $key) {
    config()->set('ventpay.payments.stripe.secret', $key);

    app(GatewayFactory::class)->make();
})->with(['', 'pk_test_abc', 'whsec_abc', 'sk_abc'])->throws(LiveDriverDisabled::class);

it('a teszt-mód kivétel CSAK a Stripe-é: a SimplePay kapcsoló nélkül tiltva marad', function () {
    config()->set('ventpay.payments.stripe.secret', 'sk_test_abc');

    app(GatewayFactory::class)->make('simplepay');
})->throws(LiveDriverDisabled::class);

it('élő kapcsolóval, az éles helyen élő kulccsal elkészül (az élesítés emberi döntése után)', function () {
    config()->set('ventpay.live.payments', true);
    config()->set('ventpay.payments.stripe.secret', 'sk_test_abc');
    config()->set('ventpay.payments.stripe.live_secret', 'sk_live_abc');

    expect(app(GatewayFactory::class)->make())->toBeInstanceOf(StripeGateway::class);
});

it('az őr: kapcsoló nélkül élő kulcs = boot-hiba, a kulcs nélkül', function () {
    try {
        StripeKeyGuard::assertBootable(live: false, testSlot: 'sk_'.'live_51SECRETVALUE');
        $this->fail('no exception');
    } catch (RuntimeException $e) {
        expect($e->getMessage())->toContain('PAYMENTS_LIVE')->not->toContain('51SECRETVALUE');
    }
});

it('az őr átenged: test kulcs, üres kulcs, élő kulcs az éles helyen élő kapcsolóval', function (bool $live, string $test, string $liveSlot) {
    StripeKeyGuard::assertBootable($live, $test, $liveSlot);

    expect(true)->toBeTrue();
})->with([
    [false, 'sk_test_abc', ''],
    [false, '', ''],
    [true, 'sk_test_abc', 'sk_live_abc'],
    [true, '', 'rk_live_abc'],
]);

it('az őr megállít: élő kulcs a teszt helyen (kapcsolótól függetlenül), éles hely kapcsoló nélkül, teszt kulcs az éles helyen', function (bool $live, string $test, string $liveSlot, string $says) {
    try {
        StripeKeyGuard::assertBootable($live, $test, $liveSlot);
        $this->fail('no exception');
    } catch (RuntimeException $e) {
        expect($e->getMessage())->toContain($says)->not->toContain('51SECRET');
    }
})->with([
    'élő kulcs a teszt helyen, élő kapcsolóval is' => [true, 'sk_'.'live_51SECRET', '', 'test slot'],
    'éles hely kapcsoló nélkül' => [false, 'sk_test_abc', 'sk_'.'live_51SECRET', 'PAYMENTS_LIVE=false'],
    'teszt kulcs az éles helyen' => [true, 'sk_test_abc', 'sk_test_51SECRET', 'does not hold a live key'],
]);

it('hívásonként a kötött világ kulcsa: a teszt világ a teszt helyet, az éles az éles helyet olvassa', function () {
    config()->set('ventpay.live.payments', true);
    config()->set('ventpay.payments.stripe.secret', 'sk_test_abc');
    config()->set('ventpay.payments.stripe.live_secret', 'sk_live_xyz');

    expect(StripeKeyGuard::secretFor(Mode::Test))->toBe('sk_test_abc')
        ->and(StripeKeyGuard::secretFor(Mode::Live))->toBe('sk_live_xyz');

    config()->set('ventpay.live.payments', false);
    expect(fn () => StripeKeyGuard::secretFor(Mode::Live))->toThrow(RuntimeException::class, 'PAYMENTS_LIVE=false');
});

it('a valódi boot bukik élő kulccsal és PAYMENTS_LIVE=false mellett', function () {
    // Külön folyamat, valódi bootstrappel: ez az, amit a deploy preflight futtat.
    $process = new Process(['php', 'artisan', 'list', '--raw'], base_path(), [
        'APP_ENV' => 'testing',
        'PAYMENTS_LIVE' => 'false',
        'STRIPE_SECRET' => 'sk_'.'live_51BOOTCHECK',
    ]);
    $process->run();

    expect($process->isSuccessful())->toBeFalse()
        ->and($process->getErrorOutput().$process->getOutput())->toContain('PAYMENTS_LIVE')
        ->and($process->getErrorOutput().$process->getOutput())->not->toContain('51BOOTCHECK');
});

it('a valódi boot rendben test kulccsal', function () {
    $process = new Process(['php', 'artisan', 'list', '--raw'], base_path(), [
        'APP_ENV' => 'testing',
        'PAYMENTS_LIVE' => 'false',
        'STRIPE_SECRET' => 'sk_test_51BOOTCHECK',
    ]);
    $process->run();

    expect($process->isSuccessful())->toBeTrue();
});
