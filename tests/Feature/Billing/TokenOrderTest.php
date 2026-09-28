<?php

declare(strict_types=1);

use App\Modules\Billing\Application\RunBillingCycle;
use App\Modules\Catalog\Domain\Contracts\TokenPackages;
use App\Modules\Customers\Domain\Contracts\Customers;
use App\Modules\Identity\Infrastructure\Eloquent\ServiceClient;
use App\Modules\Payments\Domain\Contracts\Payments;
use App\Modules\Payments\Domain\Payment\PaymentRef;
use App\Modules\Payments\Domain\Payment\PaymentState;
use App\Modules\Platform\Domain\Contracts\TenantContext;
use App\Modules\Platform\Domain\Money\Currency;
use App\Modules\Platform\Domain\Money\Money;
use App\Modules\Platform\Infrastructure\Eloquent\Tenant;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Tests\Concerns\LoadsTaxRates;
use Tests\Concerns\RefreshesSchema;

uses(RefreshesSchema::class, LoadsTaxRates::class);

/**
 * Token-csomag rendelése a /v1-en (M6.4b PR 4).
 *
 * A rendelés maga a bizonylat: az azonosítója az idempotencia-kulcsból
 * származik, a nyitás és a véglegesítés egy folyamat, a terhelés off-session,
 * a mandátumos kártyán. Ami felülvizsgálatra parkol, azt a ciklus véglegesíti
 * — de csak a teljesítés napján belül; utána a rendelés lemondott, és a
 * vevőnek újra kell rendelnie, mert a számla teljesítési napja nem csúszhat el
 * a könyvelés pillanatától.
 */
beforeEach(function () {
    Queue::fake();
    Carbon::setTestNow(Carbon::parse('2026-10-21T08:00:00Z'));

    $this->context = app(TenantContext::class);
    $this->tenant = Tenant::create(['slug' => 'alpha', 'name' => 'Alpha Kft.', 'timezone' => 'Europe/Budapest']);
    $this->beta = Tenant::create(['slug' => 'beta', 'name' => 'Beta Kft.', 'timezone' => 'UTC']);

    foreach ([$this->beta, $this->tenant] as $tenant) {
        $this->context->bind($tenant->id);
        ServiceClient::create(['client_id' => 'ventsign', 'name' => 'ventSign', 'scopes' => ['tokens.read', 'tokens.write']]);
    }

    $this->loadTaxRate('HU', 'standard', 2_700);

    $customers = app(Customers::class);
    $this->customerId = $customers->create('Vevő Kft.', null, 'cust-1')->id;
    $address = $customers->setBillingAddress($this->customerId, 'HU', '1051', 'Budapest', 'Fő utca 1.');
    $customers->setBillingProfile($this->customerId, 'HUF', $address);

    $packages = app(TokenPackages::class);
    $this->package = $packages->publish(
        $packages->create('ventsign', 'signatures-100', '100 aláírás', 100, 365, 'standard', Money::of(50_000, new Currency('HUF', 0)))->id
    );

    $this->context->forget();
});

afterEach(function () {
    Carbon::setTestNow();
    Mockery::close();
});

function order_token(string $tenantId, string $scope = 'tokens.read tokens.write'): string
{
    return 'dev.'.base64_encode((string) json_encode([
        'aud' => 'ventpay', 'azp' => 'ventsign', 'tenant_id' => $tenantId, 'scope' => $scope,
    ]));
}

/**
 * @param  array<string, mixed>  $body
 */
function place_order(array $body, string $tenantId, ?string $key = null): TestResponse
{
    return test()->withHeaders([
        'Authorization' => 'Bearer '.order_token($tenantId),
        'Idempotency-Key' => $key ?? (string) Str::uuid(),
    ])->postJson('/v1/token-orders', $body);
}

it('a rendelés véglegesített token-bizonylat, a Tax modul adójával — és a vásárlás eseménye kimegy', function () {
    $response = place_order(['customer_ref' => 'cust-1', 'package_id' => $this->package->id], $this->tenant->id);

    $response->assertCreated()
        ->assertJsonPath('data.status', 'awaiting_payment')
        ->assertJsonPath('data.package_id', $this->package->id)
        ->assertJsonPath('data.product_key', 'ventsign')
        ->assertJsonPath('data.token_count', 100)
        ->assertJsonPath('data.total.amount_minor', 63_500)
        ->assertJsonPath('data.tax.amount_minor', 13_500)
        ->assertJsonPath('data.total.currency', 'HUF');

    $this->context->bind($this->tenant->id);
    $id = $response->json('data.id');

    expect(DB::table('billing_documents')->where('id', $id)->value('status'))->toBe('open')
        ->and(DB::table('outbox_events')->where('name', 'token_package.purchased')->count())->toBe(1);
});

it('ugyanazzal a kulccsal ugyanaz a rendelés — egy bizonylat', function () {
    $key = (string) Str::uuid();

    $first = place_order(['customer_ref' => 'cust-1', 'package_id' => $this->package->id], $this->tenant->id, $key);
    $second = place_order(['customer_ref' => 'cust-1', 'package_id' => $this->package->id], $this->tenant->id, $key);

    expect($second->json('data.id'))->toBe($first->json('data.id'));

    $this->context->bind($this->tenant->id);
    expect(DB::table('billing_documents')->where('source', 'token_package')->count())->toBe(1);
});

it('ismeretlen vevő, ismeretlen vagy idegen csomag 404; kivezetett csomag 409', function () {
    place_order(['customer_ref' => 'nobody', 'package_id' => $this->package->id], $this->tenant->id)->assertNotFound();
    place_order(['customer_ref' => 'cust-1', 'package_id' => (string) Str::uuid()], $this->tenant->id)->assertNotFound();
    // A másik bérlő a csomagot nem látja.
    place_order(['customer_ref' => 'cust-1', 'package_id' => $this->package->id], $this->beta->id)->assertNotFound();

    $this->context->bind($this->tenant->id);
    app(TokenPackages::class)->deactivate($this->package->id);
    $this->context->forget();

    place_order(['customer_ref' => 'cust-1', 'package_id' => $this->package->id], $this->tenant->id)->assertStatus(409);
});

it('a rendelés lekérdezhető; más bérlőé és a nem token-bizonylat nem', function () {
    $id = place_order(['customer_ref' => 'cust-1', 'package_id' => $this->package->id], $this->tenant->id)->json('data.id');

    $this->withHeaders(['Authorization' => 'Bearer '.order_token($this->tenant->id, 'tokens.read')])
        ->getJson("/v1/token-orders/{$id}")
        ->assertOk()
        ->assertJsonPath('data.status', 'awaiting_payment');

    $this->withHeaders(['Authorization' => 'Bearer '.order_token($this->beta->id, 'tokens.read')])
        ->getJson("/v1/token-orders/{$id}")
        ->assertNotFound();

    $this->withHeaders(['Authorization' => 'Bearer '.order_token($this->tenant->id, 'tokens.read')])
        ->getJson('/v1/token-orders/not-a-uuid')
        ->assertNotFound();
});

it('a felülvizsgálatra parkolt rendelés 202, és a ciklus a teljesítés napján belül véglegesíti', function () {
    $customers = app(Customers::class);
    $this->context->bind($this->tenant->id);
    $late = $customers->create('Cím Nélkül', null, 'cust-2')->id;
    $this->context->forget();

    $response = place_order(['customer_ref' => 'cust-2', 'package_id' => $this->package->id], $this->tenant->id);
    $response->assertStatus(202)->assertJsonPath('data.status', 'tax_review');
    $id = $response->json('data.id');

    $this->context->bind($this->tenant->id);
    $address = $customers->setBillingAddress($late, 'HU', '1051', 'Budapest', 'Fő utca 3.');
    $customers->setBillingProfile($late, 'HUF', $address);

    // Ugyanazon a budapesti napon.
    Carbon::setTestNow(Carbon::parse('2026-10-21T18:00:00Z'));
    app(RunBillingCycle::class)->handle(now());

    expect(DB::table('billing_documents')->where('id', $id)->value('status'))->toBe('open')
        ->and((int) DB::table('billing_documents')->where('id', $id)->value('tax_minor'))->toBe(13_500);
});

it('a teljesítés napján túl parkolt rendelés lemondott: void, könyvelés és számla nélkül', function () {
    $customers = app(Customers::class);
    $this->context->bind($this->tenant->id);
    $customers->create('Cím Nélkül', null, 'cust-2');
    $this->context->forget();

    $id = place_order(['customer_ref' => 'cust-2', 'package_id' => $this->package->id], $this->tenant->id)->json('data.id');

    // Budapesten már másnap.
    Carbon::setTestNow(Carbon::parse('2026-10-22T00:30:00Z'));
    $this->context->bind($this->tenant->id);
    $report = app(RunBillingCycle::class)->handle(now());

    expect($report['token_orders_abandoned'])->toBe(1)->and($report['failed'])->toBe(0);

    expect(DB::table('billing_documents')->where('id', $id)->value('status'))->toBe('void')
        ->and(DB::table('billing_documents')->where('id', $id)->value('finalized_at'))->toBeNull()
        ->and(DB::table('outbox_events')->where('name', 'like', 'token_package.%')->count())->toBe(0)
        ->and(DB::table('outbox_events')->where('name', 'like', 'billing_document.%')->count())->toBe(0)
        ->and(DB::table('audit_logs')->where('resource_id', $id)->where('action', 'billing_document.abandoned')->exists())->toBeTrue();

    $this->context->forget();
    $this->withHeaders(['Authorization' => 'Bearer '.order_token($this->tenant->id, 'tokens.read')])
        ->getJson("/v1/token-orders/{$id}")
        ->assertOk()
        ->assertJsonPath('data.status', 'abandoned');
});

it('éles fizetésnél a rendelés a mandátumos kártyát terheli off-session, egyszer', function () {
    config()->set('ventpay.live.payments', true);

    $payments = Mockery::mock(Payments::class);
    $payments->shouldReceive('usablePaymentMethodFor')->andReturn('pm-1');
    $payments->shouldReceive('mandateCountryFor')->andReturn(null);
    $payments->shouldReceive('chargeOffSession')->once()->andReturnUsing(fn (string $documentId, string $method): PaymentRef => new PaymentRef(
        id: (string) Str::uuid(), billingDocumentId: $documentId, customerId: $this->customerId,
        state: PaymentState::Processing, amount: Money::of(63_500, new Currency('HUF', 0)), paymentMethodId: $method,
    ));
    app()->instance(Payments::class, $payments);

    $key = (string) Str::uuid();
    place_order(['customer_ref' => 'cust-1', 'package_id' => $this->package->id], $this->tenant->id, $key)->assertCreated();
    // Az ismétlés nem terhel másodszor (a mock `once()`-a méri).
    place_order(['customer_ref' => 'cust-1', 'package_id' => $this->package->id], $this->tenant->id, $key)->assertCreated();
});

it('éles fizetésnél mandátumos kártya nélkül nincs rendelés', function () {
    config()->set('ventpay.live.payments', true);

    $payments = Mockery::mock(Payments::class);
    $payments->shouldReceive('usablePaymentMethodFor')->andReturn(null);
    $payments->shouldNotReceive('chargeOffSession');
    app()->instance(Payments::class, $payments);

    place_order(['customer_ref' => 'cust-1', 'package_id' => $this->package->id], $this->tenant->id)
        ->assertStatus(422)
        ->assertJsonPath('type', fn (string $type): bool => str_ends_with($type, 'no-payment-method'));

    $this->context->bind($this->tenant->id);
    expect(DB::table('billing_documents')->where('source', 'token_package')->count())->toBe(0);
});

it('a rendeléshez tokens.write, a lekérdezéshez tokens.read kell', function () {
    $this->withHeaders([
        'Authorization' => 'Bearer '.order_token($this->tenant->id, 'tokens.read'),
        'Idempotency-Key' => (string) Str::uuid(),
    ])->postJson('/v1/token-orders', ['customer_ref' => 'cust-1', 'package_id' => $this->package->id])->assertForbidden();
});
