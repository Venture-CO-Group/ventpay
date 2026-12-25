<?php

declare(strict_types=1);

use App\Modules\Catalog\Domain\Contracts\Catalogue;
use App\Modules\Catalog\Domain\Pricing\PricingModel;
use App\Modules\Catalog\Domain\TaxBehavior;
use App\Modules\Customers\Domain\Contracts\Customers;
use App\Modules\Platform\Domain\Contracts\TenantContext;
use App\Modules\Platform\Domain\Money\Currency;
use App\Modules\Platform\Domain\Money\Money;
use App\Modules\Platform\Domain\Tenancy\Mode;
use App\Modules\Platform\Infrastructure\Eloquent\Tenant;
use App\Modules\Subscriptions\Domain\Contracts\Subscriptions;
use App\Modules\Subscriptions\Domain\SubscriptionState;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;
use Tests\Concerns\LoadsTaxRates;
use Tests\Concerns\RefreshesSchema;

uses(RefreshesSchema::class, LoadsTaxRates::class);

/**
 * M7.4 review (contract guard): `period_net` on /v1 is the TAX-FREE net — an existing
 * field keeps its meaning. With gross (inclusive) lines the tax is extracted from them by
 * the same single-rounding calculator the document uses; the lines' `amount` stays the
 * price as listed (gross for an inclusive line).
 */
beforeEach(function () {
    $this->context = app(TenantContext::class);
    $this->tenant = Tenant::create(['slug' => 'alpha', 'name' => 'Alpha Kft.', 'timezone' => 'Europe/Budapest']);
    $this->context->bind($this->tenant->id, Mode::Test);
    active_service_client([
        'customer_ref_prefix' => 'ventstudio', 'client_id' => 'admin', 'name' => 'Admin console',
        'scopes' => ['subscriptions.read', 'subscriptions.write', 'catalog.read'],
    ]);
    $this->loadTaxRate('HU', 'standard', 2700);

    $this->catalogue = app(Catalogue::class);
    $this->subscriptions = app(Subscriptions::class);
    $this->huf = new Currency('HUF', 0);
    $this->plan = $this->catalogue->createPlan('ventstudio', 'pro', 'Pro')->id;

    Carbon::setTestNow(Carbon::parse('2026-03-01T00:00:00', 'Europe/Budapest'));
});

afterEach(fn () => Carbon::setTestNow());

function pn_version(object $test, int $amount, TaxBehavior $behavior): string
{
    $version = $test->catalogue->draftVersion($test->plan);
    $test->catalogue->addPrice($version->id, $test->huf, 'month', PricingModel::Flat, Money::of($amount, $test->huf), taxBehavior: $behavior);
    $test->catalogue->publish($version->id);

    return $version->id;
}

function pn_subscription(object $test, string $version, bool $withAddress = true): string
{
    $customers = app(Customers::class);
    $customer = $customers->create('Kovács Bt.', null, 'ventstudio:'.Str::random(6))->id;

    if ($withAddress) {
        $address = $customers->setBillingAddress($customer, 'HU', '1051', 'Budapest', 'Fő utca 1.');
        $customers->setBillingProfile($customer, 'HUF', $address, null);
    }

    $subscription = $test->subscriptions->create($customer, $version, 'HUF');
    $test->subscriptions->transition($subscription->id, SubscriptionState::Active, 'fizetve');

    return $subscription->id;
}

function pn_preview(object $test, string $subscription, string $target): array
{
    Carbon::setTestNow(Carbon::parse('2026-03-16T00:00:00', 'Europe/Budapest'));
    $token = 'dev.'.base64_encode((string) json_encode([
        'aud' => 'ventpay', 'azp' => 'admin', 'tenant_id' => $test->tenant->id,
        'scope' => 'subscriptions.read subscriptions.write catalog.read',
    ]));

    return test()->withHeaders(['Authorization' => 'Bearer '.$token, 'Idempotency-Key' => (string) Str::uuid()])
        ->postJson("/v1/subscriptions/{$subscription}/preview", ['plan_version_id' => $target])
        ->assertOk()->json('data');
}

it('csak nettó sorokon a period_net bitre a régi: a sorok összege', function () {
    $v1 = pn_version($this, 31_000, TaxBehavior::Exclusive);
    $v2 = pn_version($this, 62_000, TaxBehavior::Exclusive);

    $data = pn_preview($this, pn_subscription($this, $v1), $v2);

    // credit -16 000, charge +32 000 (16 of 31 days).
    expect($data['period_net']['amount_minor'])->toBe(16_000)
        ->and($data['period_net_determined'])->toBeTrue();
});

it('vegyes előnézeten a period_net a bizonylat nettója: a bruttó sor adója kivonva', function () {
    $v1 = pn_version($this, 31_000, TaxBehavior::Exclusive);
    $v2 = pn_version($this, 62_000, TaxBehavior::Inclusive);

    $data = pn_preview($this, pn_subscription($this, $v1), $v2);

    // N = -16 000 (net credit), G = 32 000 (gross charge): T_g = 32 000 × 27 / 127 = 6 803.15 -> 6 803.
    $tax = intdiv(2 * 32_000 * 2_700 + 12_700, 2 * 12_700);

    expect($tax)->toBe(6_803)
        ->and($data['period_net']['amount_minor'])->toBe(-16_000 + 32_000 - $tax)
        ->and($data['lines'][1]['amount']['amount_minor'])->toBe(32_000)
        ->and($data['lines'][1]['tax_behavior'])->toBe('inclusive');
});

it('ellentétes előjelű bruttó soroknál is egy kerekítés: a period_net a bruttó összeg nettója', function () {
    $v1 = pn_version($this, 62_000, TaxBehavior::Inclusive);
    $v2 = pn_version($this, 31_000, TaxBehavior::Inclusive);

    $data = pn_preview($this, pn_subscription($this, $v1), $v2);

    // G = -32 000 + 16 000 = -16 000; T_g = -(16 000 × 27 / 127 = 3 401.57 -> 3 402).
    expect($data['period_net']['amount_minor'])->toBe(-16_000 + 3_402);
});

it('ha az adó nem dönthető el (nincs cím), a period_net a kiírt összeg és a period_net_determined hamis', function () {
    $v1 = pn_version($this, 31_000, TaxBehavior::Inclusive);
    $v2 = pn_version($this, 62_000, TaxBehavior::Inclusive);

    $data = pn_preview($this, pn_subscription($this, $v1, withAddress: false), $v2);

    expect($data['period_net_determined'])->toBeFalse()
        ->and($data['period_net']['amount_minor'])->toBe(16_000);
});
