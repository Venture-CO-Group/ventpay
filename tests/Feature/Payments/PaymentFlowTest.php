<?php

declare(strict_types=1);

use App\Modules\Billing\Domain\Contracts\BillingDocuments;
use App\Modules\Billing\Domain\Contracts\BillingRun;
use App\Modules\Catalog\Domain\Contracts\Catalogue;
use App\Modules\Catalog\Domain\Pricing\PricingModel;
use App\Modules\Customers\Domain\Contracts\Customers;
use App\Modules\Payments\Domain\Contracts\Payments;
use App\Modules\Payments\Domain\Payment\NoMandate;
use App\Modules\Payments\Domain\Payment\PaymentNotSettled;
use App\Modules\Payments\Domain\Payment\PaymentState;
use App\Modules\Payments\Domain\Payment\RefundTooLarge;
use App\Modules\Platform\Domain\Contracts\TenantContext;
use App\Modules\Platform\Domain\Money\Currency;
use App\Modules\Platform\Domain\Money\Money;
use App\Modules\Platform\Infrastructure\Eloquent\Tenant;
use App\Modules\Subscriptions\Domain\Contracts\Subscriptions;
use App\Modules\Subscriptions\Domain\SubscriptionState;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Tests\Concerns\RefreshesSchema;

uses(RefreshesSchema::class);

beforeEach(function () {
    $this->context = app(TenantContext::class);
    $this->payments = app(Payments::class);

    $this->tenant = Tenant::create(['slug' => 'alpha', 'name' => 'Alpha Kft.', 'timezone' => 'Europe/Budapest']);
    $this->context->bind($this->tenant->id);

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

    // A futás vázlatot állít ki; a véglegesítés fagyasztja be az összegeket.
    // Beszedni csak kiállított bizonylatra lehet — egy még mozgó összegre
    // terhelni annyi, mint olyat kérni, amit a bizonylat sosem mondott.
    app(BillingDocuments::class)->finalize($this->documentId);

    // A Null driver: a `PAYMENTS_LIVE` hamis, tehát a rendszer MA ezen fut.
    $this->method = $this->payments->storePaymentMethod(
        $this->customer,
        gatewayToken: 'pm_teszt',
        brand: 'visa',
        lastFour: '4242',
        expiresMonth: 12,
        expiresYear: 2030,
    );
});

afterEach(fn () => Carbon::setTestNow());

it('a nyitott bizonylatból fizetési kísérlet lesz, és rendezésre kerül', function () {
    $payment = $this->payments->payDocument($this->documentId, $this->method->id);

    expect($payment->state)->toBe(PaymentState::Succeeded)
        ->and($payment->amount->amountMinor)->toBe(31_000)
        ->and($payment->settledAt)->not->toBeNull();

    // Egy kísérlet, a saját idempotencia-kulcsával.
    expect(DB::table('payment_attempts')->where('payment_id', $payment->id)->count())->toBe(1);
});

it('ugyanaz a fizetés kétszer indítva egyszer terhel', function () {
    // Specifikáció 12.4. A második hívás a MEGLÉVŐ fizetést adja vissza, nem
    // nyit másodikat — és a szolgáltató felé sem megy második hívás.
    $first = $this->payments->payDocument($this->documentId, $this->method->id);
    $second = $this->payments->payDocument($this->documentId, $this->method->id);

    expect($second->id)->toBe($first->id)
        ->and(DB::table('payments')->count())->toBe(1)
        ->and(DB::table('payment_attempts')->count())->toBe(1);
});

it('a rendezett fizetés a bizonylatot kifizetettre állítja', function () {
    $this->payments->payDocument($this->documentId, $this->method->id);

    expect(DB::table('billing_documents')->where('id', $this->documentId)->value('status'))
        ->toBe('paid');
});

it('a rendezés eseményt tesz az outboxra és auditsort hagy', function () {
    $payment = $this->payments->payDocument($this->documentId, $this->method->id);

    expect(DB::table('outbox_events')->where('name', 'payment.succeeded')->count())->toBe(1)
        ->and(DB::table('audit_logs')->where('resource_type', 'payment')
            ->where('resource_id', $payment->id)->count())->toBeGreaterThan(0);
});

it('mandátum nélkül nincs off-session terhelés', function () {
    // Specifikáció 12.3: mandátum nélkül a MIT vitatható, és a vita a
    // szolgáltatónál a mi pénzünkbe kerül. Az elutasítás minden írás előtt.
    expect(fn () => $this->payments->chargeOffSession($this->documentId, $this->method->id))
        ->toThrow(NoMandate::class);

    expect(DB::table('payments')->count())->toBe(0);
});

it('a mandátumra hivatkozva viszont megy a megújítás', function () {
    $this->payments->acceptMandate(
        $this->method->id,
        textVersion: 'v1',
        text: 'Hozzájárulok a jövőbeli terhelésekhez.',
        countryCode: 'HU',
    );

    $payment = $this->payments->chargeOffSession($this->documentId, $this->method->id);

    expect($payment->state)->toBe(PaymentState::Succeeded);

    /** @var object{off_session: bool} $attempt */
    $attempt = DB::table('payment_attempts')->where('payment_id', $payment->id)->first();

    expect($attempt->off_session)->toBeTrue();
});

it('a mandátum nyers IP-t nem tárol, csak országot', function () {
    $mandate = $this->payments->acceptMandate(
        $this->method->id,
        textVersion: 'v1',
        text: 'Hozzájárulok.',
        countryCode: 'HU',
    );

    /** @var object $row */
    $row = DB::table('mandates')->where('id', $mandate->id)->first();

    expect($row->accepted_country)->toBe('HU')
        ->and((array) $row)->not->toHaveKey('ip_address');
});

it('a visszatérítés nem haladhatja meg a fizetést', function () {
    $payment = $this->payments->payDocument($this->documentId, $this->method->id);
    $huf = new Currency('HUF', 0);

    expect(fn () => $this->payments->refund($payment->id, Money::of(31_001, $huf), 'requested_by_customer'))
        ->toThrow(RefundTooLarge::class);

    expect(DB::table('refunds')->count())->toBe(0);
});

it('a részleges visszatérítések ÖSSZEGE sem haladhatja meg a fizetést', function () {
    // Egy-egy visszatérítés külön-külön belefér, együtt nem. Ha csak
    // egyenként néznénk, három részlet kifizetné a kétszeresét.
    $payment = $this->payments->payDocument($this->documentId, $this->method->id);
    $huf = new Currency('HUF', 0);

    $this->payments->refund($payment->id, Money::of(20_000, $huf), 'requested_by_customer');

    expect(fn () => $this->payments->refund($payment->id, Money::of(20_000, $huf), 'requested_by_customer'))
        ->toThrow(RefundTooLarge::class);

    expect((int) DB::table('refunds')->sum('amount_minor'))->toBe(20_000);
});

it('a teljes visszatérítés eseményt tesz az outboxra', function () {
    $payment = $this->payments->payDocument($this->documentId, $this->method->id);
    $huf = new Currency('HUF', 0);

    $refund = $this->payments->refund($payment->id, Money::of(31_000, $huf), 'duplicate');

    expect($refund->amount->amountMinor)->toBe(31_000)
        ->and(DB::table('outbox_events')->where('name', 'payment.refunded')->count())->toBe(1);
});

it('nem rendezett fizetést nem lehet visszatéríteni', function () {
    // Nincs mit visszaadni, és a szolgáltató felé küldve a kérés hibát adna,
    // amit senki nem tudna értelmezni.
    $payment = $this->payments->payDocument($this->documentId, $this->method->id);
    DB::table('payments')->where('id', $payment->id)->update(['state' => 'processing', 'settled_at' => null]);

    expect(fn () => $this->payments->refund($payment->id, Money::of(100, new Currency('HUF', 0)), 'x'))
        ->toThrow(PaymentNotSettled::class);
});

it('a lezárt bizonylatot nem fizeti ki másodszor', function () {
    $this->payments->payDocument($this->documentId, $this->method->id);

    // A dokumentum `paid`; egy újabb fizetési kísérlet ugyanazt a rendezett
    // fizetést adja vissza, nem nyit újat.
    $again = $this->payments->payDocument($this->documentId, $this->method->id);

    expect($again->state)->toBe(PaymentState::Succeeded)
        ->and(DB::table('payments')->count())->toBe(1);
});

it('vázlat bizonylatra nem lehet beszedni', function () {
    // A vázlat összegei még mozoghatnak — az M3 adósort ír bele. Egy még mozgó
    // összegre terhelni annyi, mint olyat kérni a vevőtől, amit a bizonylat
    // sosem mondott. Az elutasítás minden írás előtt.
    Carbon::setTestNow(Carbon::parse('2026-05-01T00:05:00', 'Europe/Budapest'));
    app(BillingRun::class)->execute(Carbon::now());

    $draft = (string) DB::table('billing_documents')
        ->where('status', 'draft')->value('id');

    expect($draft)->not->toBeEmpty();

    expect(fn () => $this->payments->payDocument($draft, $this->method->id))
        ->toThrow(InvalidArgumentException::class);

    expect(DB::table('payments')->where('billing_document_id', $draft)->count())->toBe(0);
});

it('sztornózott bizonylatra sem', function () {
    Carbon::setTestNow(Carbon::parse('2026-05-01T00:05:00', 'Europe/Budapest'));
    app(BillingRun::class)->execute(Carbon::now());

    $second = (string) DB::table('billing_documents')->where('status', 'draft')->value('id');
    app(BillingDocuments::class)->finalize($second);
    app(BillingDocuments::class)->void($second, 'hibás kiállítás');

    expect(fn () => $this->payments->payDocument($second, $this->method->id))
        ->toThrow(InvalidArgumentException::class);
});
