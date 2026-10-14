<?php

declare(strict_types=1);

use App\Modules\Payments\Domain\Contracts\Payments;
use App\Modules\Payments\Domain\Gateway\GatewayObjectKind;
use App\Modules\Payments\Domain\UnknownGatewayObject;
use App\Modules\Platform\Domain\Contracts\TenantContext;
use App\Modules\Platform\Domain\Tenancy\Mode;
use App\Modules\Platform\Infrastructure\Eloquent\Tenant;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Tests\Concerns\RefreshesSchema;

uses(RefreshesSchema::class);

/**
 * A visszakérdezés elutasításai — mindegyik azért van, mert a másik válasz
 * egy kitalált állapot lenne, és egy állapotot a rendszer a szolgáltató
 * szavaként olvas.
 */
beforeEach(function () {
    config()->set('ventpay.payments.driver', 'stripe');
    config()->set('ventpay.live.payments', true);
    config()->set('ventpay.payments.stripe.secret', 'rk_'.'test_placeholder');

    $this->context = app(TenantContext::class);
    $this->tenant = Tenant::create(['slug' => 'alpha', 'name' => 'Alpha', 'timezone' => 'Europe/Budapest']);
    $this->context->bind($this->tenant->id, Mode::Test);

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

    $this->payments = app(Payments::class);
});

it('ismeretlen fizetés-hivatkozásra nem talál ki fizetést', function () {
    Http::preventStrayRequests();

    expect(fn () => $this->payments->syncFromProvider('pi_sosem_volt', GatewayObjectKind::PaymentIntent))
        ->toThrow(UnknownGatewayObject::class);
});

it('ismeretlen visszatérítés-hivatkozásra sem', function () {
    Http::preventStrayRequests();

    expect(fn () => $this->payments->syncFromProvider('re_sosem_volt', GatewayObjectKind::Refund))
        ->toThrow(UnknownGatewayObject::class);
});
