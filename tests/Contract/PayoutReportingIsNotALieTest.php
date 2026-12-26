<?php

declare(strict_types=1);

use App\Modules\Payments\Domain\Contracts\PaymentGateway;
use App\Modules\Payments\Domain\Contracts\PayoutReporting;
use App\Modules\Payments\Infrastructure\GatewayFactory;
use App\Modules\Platform\Domain\Contracts\TenantContext;
use App\Modules\Platform\Domain\Tenancy\Mode;
use App\Modules\Platform\Infrastructure\Eloquent\Tenant;
use Tests\Concerns\RefreshesSchema;

uses(RefreshesSchema::class);

/**
 * M7.12: a `payout_reporting` képesség deklarációja és a `PayoutReporting`
 * szerződés ugyanazt állítja — mindkét irányban.
 *
 * Aki deklarálja és nem valósítja meg, annál a várható-dátum olvasó üres
 * kézzel jön vissza, és a mező csendben eltűnik; aki megvalósítja és nem
 * deklarálja, azt az olvasó soha nem kérdezi meg. Mindkettő a „hazug
 * képesség-deklaráció", amit a `GatewayCapabilitiesAreLoadBearingTest` is őriz.
 */
it('a payout_reporting deklarációja és a PayoutReporting megvalósítása együtt jár, minden adapternél', function (string $driver) {
    $gateway = payout_gateway_for($driver);

    expect($gateway->capabilities()->supports('payout_reporting'))->toBe($gateway instanceof PayoutReporting);
})->with(fn (): array => array_keys(GatewayFactory::ADAPTERS));

it('ma egyedül a Stripe deklarálja és valósítja meg', function () {
    $declaring = array_values(array_filter(
        array_keys(GatewayFactory::ADAPTERS),
        fn (string $driver): bool => payout_gateway_for($driver)->capabilities()->supports('payout_reporting'),
    ));

    expect($declaring)->toBe(['stripe']);
});

function payout_gateway_for(string $driver): PaymentGateway
{
    config()->set('ventpay.payments.driver', $driver);
    config()->set('ventpay.live.payments', $driver !== 'null');
    config()->set('ventpay.payments.stripe.secret', 'rk_'.'test_placeholder');
    config()->set('ventpay.payments.simplepay.merchant', 'TESZT');
    config()->set('ventpay.payments.simplepay.secret', 'ventpay-testing-simplepay-secret-0001');
    config()->set('ventpay.payments.elavon.merchant_alias', 'sandboxalias');
    config()->set('ventpay.payments.elavon.secret_key', 'sk_sandbox_placeholder');

    $context = app(TenantContext::class);

    if (! $context->has()) {
        $context->bind(Tenant::create(['slug' => 'alpha-'.$driver, 'name' => 'Alpha', 'timezone' => 'UTC'])->id, Mode::Test);
    }

    app()->forgetInstance(PaymentGateway::class);

    return app(PaymentGateway::class);
}
