<?php

declare(strict_types=1);

use App\Modules\Billing\Application\RunBillingCycle;
use App\Modules\Billing\Application\TokenPackageOrders;
use App\Modules\Billing\Domain\Contracts\BillingDocuments;
use App\Modules\Billing\Domain\Contracts\TokenPackageDocuments;
use App\Modules\Billing\Domain\Orders\OrderKeyReused;
use App\Modules\Catalog\Domain\Contracts\TokenPackages;
use App\Modules\Customers\Domain\Contracts\Customers;
use App\Modules\Metering\Domain\Contracts\TokenWallets;
use App\Modules\Payments\Domain\Contracts\PaymentBrowse;
use App\Modules\Payments\Domain\Contracts\Payments;
use App\Modules\Payments\Domain\Payment\PaymentRef;
use App\Modules\Payments\Domain\Payment\PaymentState;
use App\Modules\Platform\Domain\Contracts\TenantContext;
use App\Modules\Platform\Domain\Money\Currency;
use App\Modules\Platform\Domain\Money\Money;
use App\Modules\Platform\Domain\Outbox\OutboxEvent;
use App\Modules\Platform\Domain\Tenancy\Mode;
use App\Modules\Platform\Infrastructure\Eloquent\Tenant;
use Illuminate\Database\QueryException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Mockery\MockInterface;
use Tests\Concerns\CreatesBillingDocuments;
use Tests\Concerns\LoadsTaxRates;
use Tests\Concerns\RefreshesSchema;

uses(RefreshesSchema::class, LoadsTaxRates::class, CreatesBillingDocuments::class);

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
        $this->context->bind($tenant->id, Mode::Test);
        active_service_client(['customer_ref_prefix' => 'app', 'client_id' => 'ventsign', 'name' => 'ventSign', 'scopes' => ['tokens.read', 'tokens.write']]);
    }

    $this->loadTaxRate('HU', 'standard', 2_700);

    $customers = app(Customers::class);
    $this->customerId = $customers->create('Vevő Kft.', null, 'app:cust-1')->id;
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
    $response = place_order(['customer_ref' => 'app:cust-1', 'package_id' => $this->package->id], $this->tenant->id);

    $response->assertCreated()
        ->assertJsonPath('data.status', 'awaiting_payment')
        ->assertJsonPath('data.package_id', $this->package->id)
        ->assertJsonPath('data.product_key', 'ventsign')
        ->assertJsonPath('data.token_count', 100)
        ->assertJsonPath('data.total.amount_minor', 63_500)
        ->assertJsonPath('data.tax.amount_minor', 13_500)
        ->assertJsonPath('data.total.currency', 'HUF');

    $this->context->bind($this->tenant->id, Mode::Test);
    $id = $response->json('data.id');

    expect(DB::table('billing_documents')->where('id', $id)->value('status'))->toBe('open')
        ->and(DB::table('outbox_events')->where('name', 'token_package.purchased')->count())->toBe(1);
});

it('ugyanazzal a kulccsal ugyanaz a rendelés — egy bizonylat', function () {
    $key = (string) Str::uuid();

    $first = place_order(['customer_ref' => 'app:cust-1', 'package_id' => $this->package->id], $this->tenant->id, $key);
    $second = place_order(['customer_ref' => 'app:cust-1', 'package_id' => $this->package->id], $this->tenant->id, $key);

    expect($second->json('data.id'))->toBe($first->json('data.id'));

    $this->context->bind($this->tenant->id, Mode::Test);
    expect(DB::table('billing_documents')->where('source', 'token_package')->count())->toBe(1);
});

it('ismeretlen vevő, ismeretlen vagy idegen csomag 404; kivezetett csomag 409', function () {
    place_order(['customer_ref' => 'nobody', 'package_id' => $this->package->id], $this->tenant->id)->assertNotFound();
    place_order(['customer_ref' => 'app:cust-1', 'package_id' => (string) Str::uuid()], $this->tenant->id)->assertNotFound();
    // A másik bérlő a csomagot nem látja.
    place_order(['customer_ref' => 'app:cust-1', 'package_id' => $this->package->id], $this->beta->id)->assertNotFound();

    $this->context->bind($this->tenant->id, Mode::Test);
    app(TokenPackages::class)->deactivate($this->package->id);
    $this->context->forget();

    place_order(['customer_ref' => 'app:cust-1', 'package_id' => $this->package->id], $this->tenant->id)->assertStatus(409);
});

it('a rendelés lekérdezhető; más bérlőé és a nem token-bizonylat nem', function () {
    $id = place_order(['customer_ref' => 'app:cust-1', 'package_id' => $this->package->id], $this->tenant->id)->json('data.id');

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
    $this->context->bind($this->tenant->id, Mode::Test);
    $late = $customers->create('Cím Nélkül', null, 'app:cust-2')->id;
    $this->context->forget();

    $response = place_order(['customer_ref' => 'app:cust-2', 'package_id' => $this->package->id], $this->tenant->id);
    $response->assertStatus(202)->assertJsonPath('data.status', 'tax_review');
    $id = $response->json('data.id');

    $this->context->bind($this->tenant->id, Mode::Test);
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
    $this->context->bind($this->tenant->id, Mode::Test);
    $customers->create('Cím Nélkül', null, 'app:cust-2');
    $this->context->forget();

    $id = place_order(['customer_ref' => 'app:cust-2', 'package_id' => $this->package->id], $this->tenant->id)->json('data.id');

    // Budapesten már másnap.
    Carbon::setTestNow(Carbon::parse('2026-10-22T00:30:00Z'));
    $this->context->bind($this->tenant->id, Mode::Test);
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
    $payments->shouldReceive('takesNewCharges')->andReturn(true)->byDefault();
    $payments->shouldReceive('takesNewChargesOn')->andReturn(true)->byDefault();
    $payments->shouldReceive('usablePaymentMethodFor')->andReturn('pm-1');
    $payments->shouldReceive('mandateCountryFor')->andReturn(null);
    $payments->shouldReceive('paymentMethodCountryFor')->andReturn(null);
    $payments->shouldReceive('chargeOffSession')->once()->andReturnUsing(fn (string $documentId, string $method): PaymentRef => new PaymentRef(
        id: (string) Str::uuid(), billingDocumentId: $documentId, customerId: $this->customerId,
        state: PaymentState::Processing, amount: Money::of(63_500, new Currency('HUF', 0)), paymentMethodId: $method,
    ));
    app()->instance(Payments::class, $payments);

    $key = (string) Str::uuid();
    place_order(['customer_ref' => 'app:cust-1', 'package_id' => $this->package->id], $this->tenant->id, $key)->assertCreated();
    // Az ismétlés nem terhel másodszor (a mock `once()`-a méri).
    place_order(['customer_ref' => 'app:cust-1', 'package_id' => $this->package->id], $this->tenant->id, $key)->assertCreated();
});

it('éles fizetésnél mandátumos kártya nélkül nincs rendelés', function () {
    config()->set('ventpay.live.payments', true);

    $payments = Mockery::mock(Payments::class);
    $payments->shouldReceive('takesNewCharges')->andReturn(true)->byDefault();
    $payments->shouldReceive('takesNewChargesOn')->andReturn(true)->byDefault();
    $payments->shouldReceive('usablePaymentMethodFor')->andReturn(null);
    $payments->shouldNotReceive('chargeOffSession');
    app()->instance(Payments::class, $payments);

    place_order(['customer_ref' => 'app:cust-1', 'package_id' => $this->package->id], $this->tenant->id)
        ->assertStatus(422)
        ->assertJsonPath('type', fn (string $type): bool => str_ends_with($type, 'no-payment-method'));

    $this->context->bind($this->tenant->id, Mode::Test);
    expect(DB::table('billing_documents')->where('source', 'token_package')->count())->toBe(0);
});

it('a rendeléshez tokens.write, a lekérdezéshez tokens.read kell', function () {
    $this->withHeaders([
        'Authorization' => 'Bearer '.order_token($this->tenant->id, 'tokens.read'),
        'Idempotency-Key' => (string) Str::uuid(),
    ])->postJson('/v1/token-orders', ['customer_ref' => 'app:cust-1', 'package_id' => $this->package->id])->assertForbidden();
});

function live_payments_mock(?string $method, ?Closure $onCharge = null, array $payments = []): MockInterface
{
    config()->set('ventpay.live.payments', true);

    $mock = Mockery::mock(Payments::class);
    $mock->shouldReceive('takesNewCharges')->andReturn(true)->byDefault();
    $mock->shouldReceive('takesNewChargesOn')->andReturn(true)->byDefault();
    $mock->shouldReceive('usablePaymentMethodFor')->andReturn($method)->byDefault();
    $mock->shouldReceive('mandateCountryFor')->andReturn(null)->byDefault();
    $mock->shouldReceive('paymentMethodCountryFor')->andReturn(null)->byDefault();

    if ($onCharge !== null) {
        $mock->shouldReceive('chargeOffSession')->andReturnUsing($onCharge);
    } else {
        $mock->shouldNotReceive('chargeOffSession');
    }

    app()->instance(Payments::class, $mock);

    return $mock;
}

function processing_payment(string $documentId, string $customerId, string $method): PaymentRef
{
    return new PaymentRef(
        id: (string) Str::uuid(), billingDocumentId: $documentId, customerId: $customerId,
        state: PaymentState::Processing, amount: Money::of(63_500, new Currency('HUF', 0)), paymentMethodId: $method,
    );
}

it('a complete() ismétlése nem terhel, ha a bizonylat már látott fizetést', function () {
    $id = place_order(['customer_ref' => 'app:cust-1', 'package_id' => $this->package->id], $this->tenant->id)->json('data.id');

    $this->context->bind($this->tenant->id, Mode::Test);
    live_payments_mock('pm-1');

    $browse = Mockery::mock(PaymentBrowse::class);
    $browse->shouldReceive('forDocument')->andReturn([processing_payment($id, $this->customerId, 'pm-1')]);
    app()->instance(PaymentBrowse::class, $browse);

    $orders = app(TokenPackageOrders::class);

    expect($orders->complete($id))->toBe('unchanged')
        ->and($orders->complete($id))->toBe('unchanged');
});

it('a kiállított, de meg nem terhelt token-bizonylatot a ciklus számolja, és ha lesz kártya, terheli', function () {
    // Nem élő fizetéssel leadva: kiállítva, terhelés nélkül.
    $id = place_order(['customer_ref' => 'app:cust-1', 'package_id' => $this->package->id], $this->tenant->id)->json('data.id');

    $this->context->bind($this->tenant->id, Mode::Test);
    $mock = live_payments_mock(null);

    $report = app(RunBillingCycle::class)->handle(now());
    expect($report['token_orders_uncharged'])->toBe(1);

    $charged = 0;
    $mock->shouldReceive('usablePaymentMethodFor')->andReturn('pm-1');
    $mock->shouldReceive('chargeOffSession')->andReturnUsing(function (string $documentId, string $method) use (&$charged): PaymentRef {
        $charged++;

        return processing_payment($documentId, $this->customerId, $method);
    });
    app()->forgetInstance(RunBillingCycle::class);
    app()->forgetInstance(TokenPackageOrders::class);

    app(RunBillingCycle::class)->handle(now());

    expect($charged)->toBe(1)
        ->and(DB::table('billing_documents')->where('id', $id)->value('status'))->toBe('open');
});

it('a ciklus által véglegesített parkolt rendelés kiküldi a vásárlást, és éles fizetésnél terhel', function () {
    $customers = app(Customers::class);
    $this->context->bind($this->tenant->id, Mode::Test);
    $late = $customers->create('Cím Nélkül', null, 'app:cust-2')->id;
    $this->context->forget();

    $id = place_order(['customer_ref' => 'app:cust-2', 'package_id' => $this->package->id], $this->tenant->id)->json('data.id');

    $this->context->bind($this->tenant->id, Mode::Test);
    $address = $customers->setBillingAddress($late, 'HU', '1051', 'Budapest', 'Fő utca 3.');
    $customers->setBillingProfile($late, 'HUF', $address);

    $charged = 0;
    live_payments_mock('pm-1', function (string $documentId, string $method) use (&$charged, $late): PaymentRef {
        $charged++;

        return processing_payment($documentId, $late, $method);
    });

    Carbon::setTestNow(Carbon::parse('2026-10-21T18:00:00Z'));
    app(RunBillingCycle::class)->handle(now());

    expect(DB::table('outbox_events')->where('name', 'token_package.purchased')->count())->toBe(1)
        ->and($charged)->toBe(1);
});

it('éles fizetésnél a kártya nélkül maradt parkolt draft lemondott, nem kiállított', function () {
    $customers = app(Customers::class);
    $this->context->bind($this->tenant->id, Mode::Test);
    $late = $customers->create('Cím Nélkül', null, 'app:cust-2')->id;
    $this->context->forget();

    $id = place_order(['customer_ref' => 'app:cust-2', 'package_id' => $this->package->id], $this->tenant->id)->json('data.id');

    $this->context->bind($this->tenant->id, Mode::Test);
    $address = $customers->setBillingAddress($late, 'HU', '1051', 'Budapest', 'Fő utca 3.');
    $customers->setBillingProfile($late, 'HUF', $address);
    live_payments_mock(null);

    $report = app(RunBillingCycle::class)->handle(now());

    expect($report['token_orders_abandoned'])->toBe(1)
        ->and(DB::table('billing_documents')->where('id', $id)->value('status'))->toBe('void')
        ->and(DB::table('outbox_events')->where('name', 'token_package.purchased')->count())->toBe(0);
});

it('a véglegesítés zárolt soron is megtagadja a teljesítés napján túli token-draftot', function () {
    $this->context->bind($this->tenant->id, Mode::Test);
    $document = app(TokenPackageDocuments::class)->open((string) Str::uuid(), $this->customerId, $this->package->id);

    Carbon::setTestNow(Carbon::parse('2026-10-22T00:30:00Z'));

    expect(fn () => app(BillingDocuments::class)->finalize($document->id))
        ->toThrow(InvalidArgumentException::class, 'day of supply');
});

it('az abandonDraft csak token-draftot fogad, és másodszor sem hibázik', function () {
    $this->context->bind($this->tenant->id, Mode::Test);
    $documents = app(TokenPackageDocuments::class);
    $billing = app(BillingDocuments::class);

    $draft = $documents->open((string) Str::uuid(), $this->customerId, $this->package->id);
    $billing->abandonDraft($draft->id, 'teszt');
    expect($billing->abandonDraft($draft->id, 'teszt')->status->value)->toBe('void');

    $issued = $documents->open((string) Str::uuid(), $this->customerId, $this->package->id);
    $billing->finalize($issued->id);
    expect(fn () => $billing->abandonDraft($issued->id, 'teszt'))->toThrow(InvalidArgumentException::class);
});

it('a kulcs örökre köti a rendelést: más vevőre vagy csomagra 422', function () {
    $key = (string) Str::uuid();
    place_order(['customer_ref' => 'app:cust-1', 'package_id' => $this->package->id], $this->tenant->id, $key)->assertCreated();

    // Ugyanaz a kulcs más törzzsel, még a kulcs élete alatt: a middleware.
    place_order(['customer_ref' => 'app:cust-2', 'package_id' => $this->package->id], $this->tenant->id, $key)->assertStatus(422);

    // És a kulcsrekord lejárta után is — a rendelés a bizonylat, az örök. A
    // middleware rekordját megkerülve, közvetlenül: ugyanaz a kliens és kulcs
    // más vevőre a rendelés SAJÁT elutasítását kapja.
    $this->context->bind($this->tenant->id, Mode::Test);
    $other = app(Customers::class)->create('Más', null, 'app:cust-2')->id;

    expect(fn () => app(TokenPackageOrders::class)->place($other, $this->package->id, 'ventsign', $key))
        ->toThrow(OrderKeyReused::class);

    // Egy MÁSIK kliens ugyanazzal a kulccsal másik rendelés, nem ütközés.
    $mine = app(TokenPackageOrders::class)->place($other, $this->package->id, 'ventstudio', $key);
    expect($mine->sale->document->customerId)->toBe($other);
});

it('előfizetéses bizonylat azonosítójára a rendelés-lekérdezés 404', function () {
    $this->context->bind($this->tenant->id, Mode::Test);
    $subscriptionDocument = $this->createBillingDocument($this->tenant->id);
    $this->context->forget();

    $this->withHeaders(['Authorization' => 'Bearer '.order_token($this->tenant->id, 'tokens.read')])
        ->getJson("/v1/token-orders/{$subscriptionDocument}")
        ->assertNotFound();
});

it('a lekérdezéshez tokens.read kell, a tokens.write nem elég', function () {
    $id = place_order(['customer_ref' => 'app:cust-1', 'package_id' => $this->package->id], $this->tenant->id)->json('data.id');

    $this->withHeaders(['Authorization' => 'Bearer '.order_token($this->tenant->id, 'tokens.write')])
        ->getJson("/v1/token-orders/{$id}")
        ->assertForbidden();
});

it('az első terhelési ablakon kívüli, soha meg nem terhelt rendelést nem terheli meglepetésszerűen — csak számolja', function () {
    // Kikapcsolt fizetéssel leadva, kiállítva, terhelés nélkül. Hónapokkal
    // később bekapcsol a PAYMENTS_LIVE, és a vevőnek már van kártyája: a
    // ciklus NEM terheli le egy régi rendelést (ugyanaz az ablak, mint az
    // előfizetéseknél, PR #64).
    $id = place_order(['customer_ref' => 'app:cust-1', 'package_id' => $this->package->id], $this->tenant->id)->json('data.id');

    Carbon::setTestNow(now()->addDays(30));
    $this->context->bind($this->tenant->id, Mode::Test);
    live_payments_mock('pm-1');

    $report = app(RunBillingCycle::class)->handle(now());

    expect($report['outside_window'])->toBe(1)
        ->and($report['token_orders_uncharged'])->toBe(0)
        ->and(DB::table('billing_documents')->where('id', $id)->value('status'))->toBe('open');
});

it('amíg más tartja a terhelési zárat, a complete() nem terhel; a zár elengedése után igen', function () {
    $id = place_order(['customer_ref' => 'app:cust-1', 'package_id' => $this->package->id], $this->tenant->id)->json('data.id');

    $this->context->bind($this->tenant->id, Mode::Test);
    $charged = 0;
    live_payments_mock('pm-1', function (string $documentId, string $method) use (&$charged): PaymentRef {
        $charged++;

        return processing_payment($documentId, $this->customerId, $method);
    });

    $orders = app(TokenPackageOrders::class);
    $held = Cache::lock('token-order-charge:'.$id, 60);
    expect($held->get())->toBeTrue();

    expect($orders->complete($id))->toBe('unchanged')->and($charged)->toBe(0);

    $held->release();

    expect($orders->complete($id))->toBe('completed')->and($charged)->toBe(1);
    // És a sikeres ág is elengedte: egy új zár megszerezhető.
    expect(Cache::lock('token-order-charge:'.$id, 60)->get())->toBeTrue();
});

it('a kifizetett rendelés tokenjei a tárcába kerülnek, a nettó értékkel — és a fogyasztás a 2300-ról könyvel', function () {
    // Végig, a valódi eseményeken át: rendelés → fizetés → a Billing
    // listenere jóváír → fogyasztás → a ledger a kötelezettséget oldja fel.
    config()->set('ventpay.fx.provider', 'mnb');
    $id = place_order(['customer_ref' => 'app:cust-1', 'package_id' => $this->package->id], $this->tenant->id)->json('data.id');

    $this->context->bind($this->tenant->id, Mode::Test);
    app(BillingDocuments::class)->markPaid($id, 'pay-1');

    $relay = function (): void {
        foreach (DB::table('outbox_events')->whereNull('published_at')->orderBy('created_at')->get() as $row) {
            event(new OutboxEvent(
                name: (string) $row->name,
                payload: json_decode((string) $row->payload, true, flags: JSON_THROW_ON_ERROR),
                id: (string) $row->id,
                tenantId: $this->tenant->id,
            ));
            DB::table('outbox_events')->where('id', $row->id)->update(['published_at' => now()]);
        }
    };

    $relay();
    // Egy visszajátszott `paid` nem ír jóvá másodszor.
    $relay();

    $tokens = app(TokenWallets::class);
    $wallet = $tokens->walletFor($this->customerId, 'ventsign');

    expect($wallet)->not->toBeNull()
        ->and($tokens->balance($wallet->id))->toBe(100)
        ->and((int) DB::table('token_transactions')->where('billing_document_id', $id)->value('value_minor'))->toBe(50_000);

    $tokens->consume($wallet->id, 10, 'env-1');
    $relay();

    $balance = fn (string $account): int => (int) DB::table('journal_lines')->where('account_code', $account)->sum(DB::raw('credit_minor - debit_minor'));

    // 50 000 nettó kötelezettség, 10 token = 5 000 kiszabadítva bevételbe.
    expect($balance('2300'))->toBe(45_000)
        ->and($balance('4200'))->toBe(5_000)
        ->and($balance('2100'))->toBe(13_500);
});

it('ha a fizetés eseménye nem írta jóvá a tokeneket, a ciklus pótolja — egyszer', function () {
    $id = place_order(['customer_ref' => 'app:cust-1', 'package_id' => $this->package->id], $this->tenant->id)->json('data.id');

    $this->context->bind($this->tenant->id, Mode::Test);
    // Kifizetve, de az esemény nem jutott el a listenerig (dead letter).
    app(BillingDocuments::class)->markPaid($id, 'pay-1');

    $first = app(RunBillingCycle::class)->handle(now());
    $second = app(RunBillingCycle::class)->handle(now());

    $tokens = app(TokenWallets::class);

    expect($first['token_orders_credited'])->toBe(1)
        ->and($second['token_orders_credited'])->toBe(0)
        ->and($tokens->balance($tokens->walletFor($this->customerId, 'ventsign')->id))->toBe(100);
});

it('a kifizetés pillanata a bizonylaton marad, és a késői pótlás élettartama innen fut, nem a pótlástól (#88)', function () {
    Carbon::setTestNow(Carbon::parse('2026-05-01T10:00:00Z'));
    $id = place_order(['customer_ref' => 'app:cust-1', 'package_id' => $this->package->id], $this->tenant->id)->json('data.id');

    $this->context->bind($this->tenant->id, Mode::Test);
    app(BillingDocuments::class)->markPaid($id, 'pay-1');

    expect(Carbon::parse((string) DB::table('billing_documents')->where('id', $id)->value('paid_at'))->toIso8601String())
        ->toBe('2026-05-01T10:00:00+00:00');

    // Tíz nappal később pótol a ciklus: a 365 napos tétel a FIZETÉSTŐL él.
    Carbon::setTestNow(Carbon::parse('2026-05-11T10:00:00Z'));
    app(RunBillingCycle::class)->handle(now());

    $expires = DB::table('token_transactions')->where('billing_document_id', $id)->value('expires_at');
    expect(Carbon::parse((string) $expires)->toDateString())->toBe('2027-05-01');
});

it('a kifizetés pillanata utólag nem írható át — az adatbázis tartja (#88)', function () {
    $id = place_order(['customer_ref' => 'app:cust-1', 'package_id' => $this->package->id], $this->tenant->id)->json('data.id');

    $this->context->bind($this->tenant->id, Mode::Test);
    app(BillingDocuments::class)->markPaid($id, 'pay-1');

    expect(fn () => DB::table('billing_documents')->where('id', $id)->update(['paid_at' => now()->addDay()]))
        ->toThrow(QueryException::class, 'written once');
});

it('a kifizetett, a pótlási ablakon túl is jóvá nem írt rendelés riaszt — egyszer (#88)', function () {
    Carbon::setTestNow(Carbon::parse('2026-05-01T10:00:00Z'));
    $id = place_order(['customer_ref' => 'app:cust-1', 'package_id' => $this->package->id], $this->tenant->id)->json('data.id');

    $this->context->bind($this->tenant->id, Mode::Test);
    app(BillingDocuments::class)->markPaid($id, 'pay-1');

    // 40 nappal később: a 30 napos pótlási ablakon kívül.
    Carbon::setTestNow(Carbon::parse('2026-06-10T10:00:00Z'));
    $first = app(RunBillingCycle::class)->handle(now());
    app(RunBillingCycle::class)->handle(now());

    expect($first['token_orders_credited'])->toBe(0)
        ->and(DB::table('outbox_events')->where('name', 'token_order.paid_not_credited')->count())->toBe(1)
        ->and(config('ventpay.outbox.alarms'))->toContain('token_order.paid_not_credited');
});

it('leállított gateway-fióknál a rendelés NEM állít ki számlát — elutasítja, mielőtt bármi keletkezne (HUMAN-QUEUE #71 b)', function () {
    config()->set('ventpay.live.payments', true);
    $payments = Mockery::mock(Payments::class);
    $payments->shouldReceive('usablePaymentMethodFor')->andReturn('pm-1');
    // the gateway of THIS customer's card (owner decision, 2026-11-01)
    $payments->shouldReceive('takesNewChargesOn')->with('pm-1')->andReturn(false);
    app()->instance(Payments::class, $payments);

    place_order(['customer_ref' => 'app:cust-1', 'package_id' => $this->package->id], $this->tenant->id, (string) Str::uuid())
        ->assertStatus(409)
        ->assertJsonPath('type', 'https://ventpay.app/problems/gateway-takes-no-new-charges');

    expect(DB::table('billing_documents')->where('status', 'open')->count())->toBe(0)
        ->and(DB::table('billing_documents')->count())->toBe(0);
});
