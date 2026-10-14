<?php

declare(strict_types=1);

use App\Modules\Billing\Domain\Contracts\BillingDocuments;
use App\Modules\Billing\Domain\Contracts\BillingRun;
use App\Modules\Catalog\Domain\Contracts\Catalogue;
use App\Modules\Catalog\Domain\Pricing\PricingModel;
use App\Modules\Customers\Application\ForgetCustomer;
use App\Modules\Customers\Domain\Contracts\Customers;
use App\Modules\Customers\Domain\CustomerNotForgettable;
use App\Modules\Invoicing\Domain\Contracts\FiscalIssuance;
use App\Modules\Invoicing\Domain\Contracts\Invoicer;
use App\Modules\Invoicing\Domain\Invoicing\FiscalDocumentKind;
use App\Modules\Invoicing\Domain\Invoicing\FiscalDocumentResult;
use App\Modules\Invoicing\Domain\Invoicing\PdfResult;
use App\Modules\Payments\Domain\Contracts\Payments;
use App\Modules\Platform\Domain\Contracts\TenantContext;
use App\Modules\Platform\Domain\Money\Currency;
use App\Modules\Platform\Domain\Money\Money;
use App\Modules\Platform\Domain\Tenancy\Mode;
use App\Modules\Platform\Infrastructure\Eloquent\Tenant;
use App\Modules\Subscriptions\Domain\Contracts\Subscriptions;
use App\Modules\Subscriptions\Domain\SubscriptionState;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Concerns\LoadsTaxRates;
use Tests\Concerns\RefreshesSchema;
use Tests\Doubles\ScriptedInvoicer;

uses(RefreshesSchema::class, LoadsTaxRates::class);

/**
 * M6.6 — a törlési út (HUMAN-QUEUE #10, #15, #53). A modell: a személyt
 * anonimizáljuk, a bizonylat és a fiskális dokumentum érintetlen marad.
 */
beforeEach(function () {
    $this->context = app(TenantContext::class);
    $this->customers = app(Customers::class);
    $this->subscriptions = app(Subscriptions::class);
    $this->payments = app(Payments::class);

    $this->tenant = Tenant::create(['slug' => 'alpha', 'name' => 'Alpha Kft.', 'timezone' => 'Europe/Budapest']);
    $this->context->bind($this->tenant->id, Mode::Test);

    $huf = new Currency('HUF', 0);
    $catalogue = app(Catalogue::class);
    $plan = $catalogue->createPlan('ventstudio', 'pro', 'Pro');
    $version = $catalogue->draftVersion($plan->id);
    $catalogue->addPrice($version->id, $huf, 'month', PricingModel::Flat, Money::of(31_000, $huf));
    $catalogue->publish($version->id);
    $this->version = $version->id;

    $this->loadTaxRate('HU', 'standard', 2700);
    Carbon::setTestNow(Carbon::parse('2026-03-01T00:00:00', 'Europe/Budapest'));

    // Egy ügyfél, aki előfizetett, fizetett, és lemondta.
    $this->customer = $this->customers->create('Kovács Anna', 'anna@example.test', 'app:user-42')->id;
    $address = $this->customers->setBillingAddress($this->customer, 'HU', '1011', 'Budapest', 'Fő utca 1.');
    $identity = $this->customers->setTaxIdentity($this->customer, 'eu_vat', 'HU12345678', 'HU');
    $this->customers->setBillingProfile($this->customer, 'HUF', $address, $identity, 'szamla@example.test');

    $method = $this->payments->storePaymentMethod($this->customer, 'pm_anna', 'visa', '4242');
    $this->payments->acceptMandate($method->id, 'v1', 'Hozzájárulok.', 'HU');
    $this->method = $method->id;

    $this->subscription = $this->subscriptions->create($this->customer, $this->version, 'HUF')->id;
    $this->subscriptions->transition($this->subscription, SubscriptionState::Active, 'fizetve');

    Carbon::setTestNow(Carbon::parse('2026-04-01T00:05:00', 'Europe/Budapest'));
    app(BillingRun::class)->execute(Carbon::now());
    $this->document = (string) DB::table('billing_documents')->where('customer_id', $this->customer)->value('id');
    app(BillingDocuments::class)->finalize($this->document);
    app(BillingDocuments::class)->markPaid($this->document, 'kézi');
});

afterEach(fn () => Carbon::setTestNow());

function cancel_forgettable(): void
{
    test()->subscriptions->transition(test()->subscription, SubscriptionState::Canceled, 'lemondta');
}

it('elfelejti a személyt, a bizonylat érintetlen marad', function () {
    cancel_forgettable();
    $before = (array) DB::table('billing_documents')->where('id', $this->document)->first();

    app(ForgetCustomer::class)->handle($this->customer);

    $customer = DB::table('customers')->where('id', $this->customer)->first();

    expect($customer->name)->toBe('[forgotten]')
        ->and($customer->email)->toBeNull()
        ->and($customer->external_ref)->toBeNull()
        ->and($customer->forgotten_at)->not->toBeNull()
        ->and(DB::table('addresses')->where('customer_id', $this->customer)->count())->toBe(0)
        ->and(DB::table('tax_identities')->where('customer_id', $this->customer)->count())->toBe(0)
        ->and(DB::table('customer_billing_profiles')->where('customer_id', $this->customer)->value('invoice_email'))->toBeNull()
        ->and((array) DB::table('billing_documents')->where('id', $this->document)->first())->toBe($before);
});

it('a kártyát leválasztja, és a márkát, az utolsó négy számjegyet törli', function () {
    cancel_forgettable();

    app(ForgetCustomer::class)->handle($this->customer);

    $method = DB::table('payment_methods')->where('id', $this->method)->first();

    expect($method->detached_at)->not->toBeNull()
        ->and($method->brand)->toBeNull()
        ->and($method->last_four)->toBeNull();
});

it('az elfelejtés auditba kerül, személyes adat nélkül', function () {
    cancel_forgettable();

    app(ForgetCustomer::class)->handle($this->customer);

    $audit = DB::table('audit_logs')->where('action', 'customer.forgotten')->where('resource_id', $this->customer)->get();

    expect($audit)->toHaveCount(1)
        ->and((string) $audit[0]->changes)->not->toContain('Kovács')
        ->and((string) $audit[0]->changes)->not->toContain('example.test')
        ->and((string) $audit[0]->changes)->not->toContain('HU12345678');
});

it('élő előfizetéssel nem felejthető el — előbb le kell zárni', function () {
    expect(fn () => app(ForgetCustomer::class)->handle($this->customer))
        ->toThrow(CustomerNotForgettable::class, 'subscription');

    expect(DB::table('customers')->where('id', $this->customer)->value('name'))->toBe('Kovács Anna');
});

it('nyitott bizonylattal nem felejthető el', function () {
    // Friss ügyfél egy véglegesített, ki nem fizetett bizonylattal.
    $other = $this->customers->create('Nagy Béla')->id;
    $this->customers->setBillingProfile($other, 'HUF', $this->customers->setBillingAddress($other, 'HU', '1011', 'Budapest', 'Fő utca 2.'));
    Carbon::setTestNow(Carbon::parse('2026-04-01T00:00:00', 'Europe/Budapest')->subMonth());
    $subscription = $this->subscriptions->create($other, $this->version, 'HUF')->id;
    $this->subscriptions->transition($subscription, SubscriptionState::Active, 'fizetve');
    Carbon::setTestNow(Carbon::parse('2026-04-01T01:05:00', 'Europe/Budapest'));
    app(BillingRun::class)->execute(Carbon::now());
    app(BillingDocuments::class)->finalize((string) DB::table('billing_documents')->where('customer_id', $other)->value('id'));
    $this->subscriptions->transition($subscription, SubscriptionState::Canceled, 'lemondta');

    expect(fn () => app(ForgetCustomer::class)->handle($other))
        ->toThrow(CustomerNotForgettable::class, 'unsettled');
});

it('kétszer futtatva ugyanott áll meg, hiba nélkül', function () {
    cancel_forgettable();

    app(ForgetCustomer::class)->handle($this->customer);
    app(ForgetCustomer::class)->handle($this->customer);

    expect(DB::table('audit_logs')->where('action', 'customer.forgotten')->count())->toBe(1);
});

it('elfelejtett ügyfélre nem írható új személyes adat', function () {
    cancel_forgettable();
    app(ForgetCustomer::class)->handle($this->customer);

    expect(fn () => $this->customers->setBillingAddress($this->customer, 'HU', '1011', 'Budapest', 'Új utca 1.'))
        ->toThrow(InvalidArgumentException::class, 'forgotten');
});

it('elfelejtett ügyfélre adóazonosító és profil sem írható', function () {
    cancel_forgettable();
    app(ForgetCustomer::class)->handle($this->customer);

    expect(fn () => $this->customers->setTaxIdentity($this->customer, 'eu_vat', 'HU87654321', 'HU'))
        ->toThrow(InvalidArgumentException::class, 'forgotten');
    expect(fn () => $this->customers->setBillingProfile($this->customer, 'HUF', null, null, 'uj@example.test'))
        ->toThrow(InvalidArgumentException::class, 'forgotten');
});

it('elfelejtett ügyfélre előfizetés és kártya sem hozható létre', function () {
    cancel_forgettable();
    app(ForgetCustomer::class)->handle($this->customer);

    expect(fn () => $this->subscriptions->create($this->customer, $this->version, 'HUF'))
        ->toThrow(InvalidArgumentException::class, 'forgotten');
    expect(fn () => $this->payments->storePaymentMethod($this->customer, 'pm_uj', 'visa', '1111'))
        ->toThrow(InvalidArgumentException::class, 'forgotten');
});

it('ki nem állított számlával nem felejthető el', function () {
    cancel_forgettable();

    $account = (string) Str::uuid();
    DB::table('invoicer_accounts')->insert(['id' => $account, 'tenant_id' => $this->tenant->id, 'provider' => 'null', 'display_name' => 'T', 'created_at' => now(), 'updated_at' => now()]);
    DB::table('fiscal_documents')->insert([
        'id' => (string) Str::uuid(), 'tenant_id' => $this->tenant->id, 'billing_document_id' => $this->document,
        'invoicer_account_id' => $account, 'kind' => 'invoice', 'state' => 'failed', 'idempotency_key' => 'k-teszt',
        'created_at' => now(), 'updated_at' => now(),
    ]);

    expect(fn () => app(ForgetCustomer::class)->handle($this->customer))
        ->toThrow(CustomerNotForgettable::class, 'not yet issued');

    expect(DB::table('customers')->where('id', $this->customer)->value('name'))->toBe('Kovács Anna');
});

it('a számla vevőjét megőrzi, és elfelejtés után abból építi a fiskális kérést', function () {
    cancel_forgettable();

    app(ForgetCustomer::class)->handle($this->customer);

    $buyer = DB::table('fiscal_buyers')->where('customer_id', $this->customer)->first();

    expect($buyer->name)->toBe('Kovács Anna')
        ->and($buyer->postal_code)->toBe('1011')
        ->and($buyer->city)->toBe('Budapest')
        ->and($buyer->tax_number)->toBe('HU12345678');

    // Egy későbbi kiállítás (újrapróbálás, helyesbítő) a megőrzött vevőből épül,
    // nem bukik el a törölt címen.
    $invoicer = new ScriptedInvoicer(
        onIssue: fn () => new FiscalDocumentResult(
            externalId: 'X-1', number: 'X-1', kind: FiscalDocumentKind::Invoice,
            isFiscal: true, pdf: new PdfResult('%PDF-1.4 teszt'), navStatus: 'reported',
        ),
        onFetchPdf: fn (): PdfResult => new PdfResult('%PDF-1.4'),
    );
    app()->instance(Invoicer::class, $invoicer);
    app()->forgetInstance(FiscalIssuance::class);
    DB::table('invoicer_accounts')->insert([
        'id' => (string) Str::uuid(), 'tenant_id' => $this->tenant->id, 'provider' => 'null',
        'display_name' => 'Teszt', 'created_at' => now(), 'updated_at' => now(),
    ]);

    app(FiscalIssuance::class)->issueFor($this->document);

    expect($invoicer->lastInvoice?->buyer->name)->toBe('Kovács Anna')
        ->and($invoicer->lastInvoice?->buyer->street)->toBe('Fő utca 1.');
});
