<?php

declare(strict_types=1);

use App\Modules\Catalog\Domain\Contracts\Catalogue;
use App\Modules\Catalog\Domain\Pricing\PricingModel;
use App\Modules\Customers\Domain\Contracts\Customers;
use App\Modules\Payments\Domain\Contracts\Payments;
use App\Modules\Platform\Domain\Contracts\TenantContext;
use App\Modules\Platform\Domain\Money\Currency;
use App\Modules\Platform\Domain\Money\Money;
use App\Modules\Platform\Infrastructure\Eloquent\Tenant;
use App\Modules\Subscriptions\Domain\Contracts\Subscriptions;
use App\Modules\Subscriptions\Domain\SubscriptionState;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Concerns\RebuildsSchemaWithoutTransaction;

uses(RebuildsSchemaWithoutTransaction::class);

/**
 * M6.6: a `ventpay:forget-customer` owner-oldali fele. Tranzakció nélkül,
 * mert az owner kapcsolat nem látja egy nyitott teszttranzakció sorait.
 */
beforeEach(function () {
    $this->tenant = Tenant::create(['slug' => 'alpha', 'name' => 'Alpha Kft.', 'timezone' => 'Europe/Budapest']);
    app(TenantContext::class)->bind($this->tenant->id);

    $huf = new Currency('HUF', 0);
    $catalogue = app(Catalogue::class);
    $plan = $catalogue->createPlan('ventstudio', 'pro', 'Pro');
    $version = $catalogue->draftVersion($plan->id);
    $catalogue->addPrice($version->id, $huf, 'month', PricingModel::Flat, Money::of(31_000, $huf));
    $catalogue->publish($version->id);

    $customers = app(Customers::class);
    $this->customer = $customers->create('Kovács Anna', 'anna@example.test', 'app-user-42')->id;
    $identity = $customers->setTaxIdentity($this->customer, 'eu_vat', 'HU12345678', 'HU');
    $customers->setBillingProfile($this->customer, 'HUF', $customers->setBillingAddress($this->customer, 'HU', '1011', 'Budapest', 'Fő utca 1.'), $identity);

    app(Payments::class)->storePaymentMethod($this->customer, 'pm_anna', 'visa', '4242');

    // Egy másik vevő ugyanazzal az adószámmal (egy cég két fiókja): az ő
    // gyorsítótára nem tűnhet el Anna kérésére.
    $this->colleague = $customers->create('Kovács Kft. másik fiók')->id;
    $customers->setTaxIdentity($this->colleague, 'eu_vat', 'HU 1234 5678', 'HU');

    $subscriptions = app(Subscriptions::class);
    $this->subscription = $subscriptions->create($this->customer, $version->id, 'HUF')->id;
    $subscriptions->transition($this->subscription, SubscriptionState::Active, 'Anna kérte telefonon');
    $subscriptions->transition($this->subscription, SubscriptionState::Canceled, 'Anna szerint drága');

    $now = now();
    DB::table('entitlement_snapshots')->insert([
        'id' => (string) Str::uuid(), 'tenant_id' => $this->tenant->id, 'customer_id' => $this->customer,
        'version' => 1, 'plan_key' => 'pro', 'status' => 'canceled', 'access' => 'revoked', 'features' => '{}',
        'etag' => str_repeat('a', 64), 'created_at' => $now, 'updated_at' => $now,
    ]);

    // Két VIES-ellenőrzés: egyikre egy adódöntés hivatkozik, a másikra nem.
    $this->citedCheck = (string) Str::uuid();
    $this->looseCheck = (string) Str::uuid();

    foreach ([$this->citedCheck, $this->looseCheck] as $id) {
        DB::table('vies_checks')->insert([
            'id' => $id, 'tenant_id' => $this->tenant->id, 'vat_number' => 'HU12345678', 'country' => 'HU',
            'requested_at' => $now, 'valid' => true, 'created_at' => $now, 'updated_at' => $now,
        ]);
    }

    DB::table('tax_determinations')->insert([
        'id' => (string) Str::uuid(), 'tenant_id' => $this->tenant->id, 'treatment' => 'domestic',
        'rate_bps' => 0, 'vies_check_id' => $this->citedCheck, 'reference' => '', 'decided_at' => $now,
        'created_at' => $now, 'updated_at' => $now,
    ]);
});

it('a naplókból is kitakarítja a személyt, és ami adóbizonyíték, azt meghagyja', function () {
    $this->artisan('ventpay:forget-customer', ['customer' => $this->customer, '--tenant' => $this->tenant->id, '--force' => true])
        ->assertSuccessful();

    expect(DB::table('customers')->where('id', $this->customer)->value('name'))->toBe('[forgotten]')
        ->and(DB::table('subscription_events')->where('subscription_id', $this->subscription)->whereNotNull('note')->count())->toBe(0)
        ->and(DB::table('subscription_events')->where('subscription_id', $this->subscription)->where('reason', 'like', '%Anna%')->count())->toBe(0)
        ->and(DB::table('entitlement_snapshots')->where('customer_id', $this->customer)->count())->toBe(0)
        ->and(DB::table('audit_logs')->where('resource_type', 'customer')->where('resource_id', $this->customer)
            ->whereRaw("changes::text like '%app-user-42%'")->count())->toBe(0)
        ->and(DB::table('audit_logs')->where('resource_type', 'payment_method')->whereRaw("changes::text like '%4242%'")->count())->toBe(0)
        ->and(DB::table('maintenance_runs')->where('command', 'ventpay:forget-customer')->count())->toBe(1);
});

it('a subject_ref-fel jelölt sort törli AKKOR IS, ha a címzett azóta megváltozott', function () {
    $now = now();
    $matching = (string) Str::uuid();
    $other = (string) Str::uuid();

    DB::table('mail_dispatches')->insert([
        [
            'id' => $matching, 'tenant_id' => $this->tenant->id, 'to' => 'anna@example.test',
            'subject' => 'Action needed on your payment', 'template' => 'dunning.customer_action_required',
            'data' => '{}', 'subject_ref' => 'customer:'.$this->customer,
            'status' => 'sent', 'attempts' => 1, 'created_at' => $now, 'updated_at' => $now,
        ],
        [
            'id' => $other, 'tenant_id' => $this->tenant->id, 'to' => 'masvalaki@example.test',
            'subject' => 'Action needed on your payment', 'template' => 'dunning.customer_action_required',
            'data' => '{}', 'subject_ref' => 'customer:'.$this->colleague,
            'status' => 'sent', 'attempts' => 1, 'created_at' => $now, 'updated_at' => $now,
        ],
    ]);

    // A cím azóta más — a sor mégis megtalálható, mert az elsődleges
    // egyeztetés a subject_ref-en megy, nem az akkori címen.
    DB::table('customers')->where('id', $this->customer)->update(['email' => 'uj-cim@example.test']);

    $this->artisan('ventpay:forget-customer', ['customer' => $this->customer, '--tenant' => $this->tenant->id, '--force' => true])
        ->assertSuccessful();

    expect(DB::table('mail_dispatches')->where('id', $matching)->exists())->toBeFalse()
        ->and(DB::table('mail_dispatches')->where('id', $other)->exists())->toBeTrue();
});

it('subject_ref nélküli sort a CÍM alapján találja meg — az invoice_email-t is, az email-t is', function () {
    $addressId = app(Customers::class)->setBillingAddress($this->customer, 'HU', '1011', 'Budapest', 'Fő utca 1.');
    app(Customers::class)->setBillingProfile($this->customer, 'HUF', $addressId, invoiceEmail: 'szamla@example.test');

    $now = now();
    $viaEmail = (string) Str::uuid();
    $viaInvoiceEmail = (string) Str::uuid();
    $other = (string) Str::uuid();

    DB::table('mail_dispatches')->insert([
        [
            // Vegyes írásmód — a lower() nélkül nem esne egybe.
            'id' => $viaEmail, 'tenant_id' => $this->tenant->id, 'to' => 'ANNA@example.test',
            'subject' => 's', 'template' => 't', 'data' => '{}', 'subject_ref' => null,
            'status' => 'sent', 'attempts' => 1, 'created_at' => $now, 'updated_at' => $now,
        ],
        [
            'id' => $viaInvoiceEmail, 'tenant_id' => $this->tenant->id, 'to' => 'szamla@example.test',
            'subject' => 's', 'template' => 't', 'data' => '{}', 'subject_ref' => null,
            'status' => 'sent', 'attempts' => 1, 'created_at' => $now, 'updated_at' => $now,
        ],
        [
            'id' => $other, 'tenant_id' => $this->tenant->id, 'to' => 'masvalaki@example.test',
            'subject' => 's', 'template' => 't', 'data' => '{}', 'subject_ref' => null,
            'status' => 'sent', 'attempts' => 1, 'created_at' => $now, 'updated_at' => $now,
        ],
    ]);

    $this->artisan('ventpay:forget-customer', ['customer' => $this->customer, '--tenant' => $this->tenant->id, '--force' => true])
        ->assertSuccessful();

    expect(DB::table('mail_dispatches')->where('id', $viaEmail)->exists())->toBeFalse()
        ->and(DB::table('mail_dispatches')->where('id', $viaInvoiceEmail)->exists())->toBeFalse()
        ->and(DB::table('mail_dispatches')->where('id', $other)->exists())->toBeTrue();
});

it('e-mail nélküli ügyfélre nem nyúl a mail_dispatches táblához', function () {
    $other = app(Customers::class)->create('Nincs email Kft.')->id;

    $now = now();
    $unrelated = (string) Str::uuid();

    DB::table('mail_dispatches')->insert([
        'id' => $unrelated, 'tenant_id' => $this->tenant->id, 'to' => 'masvalaki@example.test',
        'subject' => 's', 'template' => 't', 'data' => '{}', 'status' => 'sent', 'attempts' => 1,
        'created_at' => $now, 'updated_at' => $now,
    ]);

    $this->artisan('ventpay:forget-customer', ['customer' => $other, '--tenant' => $this->tenant->id, '--force' => true])
        ->assertSuccessful();

    expect(DB::table('mail_dispatches')->where('id', $unrelated)->exists())->toBeTrue();
});

it('a döntésre nem hivatkozó VIES-ellenőrzést törli, ha az adószámot más vevő nem használja', function () {
    // A kolléga (ugyanaz a szám, más írásmóddal) előbb elmegy — onnantól a
    // szám csak Annáé, és az ő kérésére a gyorsítótár is mehet.
    DB::table('tax_identities')->where('customer_id', $this->colleague)->delete();

    $this->artisan('ventpay:forget-customer', ['customer' => $this->customer, '--tenant' => $this->tenant->id, '--force' => true])
        ->assertSuccessful();

    expect(DB::table('vies_checks')->where('id', $this->looseCheck)->exists())->toBeFalse()
        ->and(DB::table('vies_checks')->where('id', $this->citedCheck)->exists())->toBeTrue();
});

it('más vevő által is használt adószám ellenőrzéseit meghagyja', function () {
    $this->artisan('ventpay:forget-customer', ['customer' => $this->customer, '--tenant' => $this->tenant->id, '--force' => true])
        ->assertSuccessful();

    expect(DB::table('vies_checks')->where('id', $this->looseCheck)->exists())->toBeTrue();
});

it('másodszor futtatva sikeres, és semmit nem ír újra', function () {
    $this->artisan('ventpay:forget-customer', ['customer' => $this->customer, '--tenant' => $this->tenant->id, '--force' => true])
        ->assertSuccessful();
    $this->artisan('ventpay:forget-customer', ['customer' => $this->customer, '--tenant' => $this->tenant->id, '--force' => true])
        ->assertSuccessful()
        ->expectsOutputToContain('Cleared: 0 change');
});

it('élő előfizetésnél semmihez nem nyúl, és hibával lép ki', function () {
    $other = app(Customers::class)->create('Nagy Béla')->id;
    $version = (string) DB::table('plan_versions')->value('id');
    $subscription = app(Subscriptions::class)->create($other, $version, 'HUF')->id;
    app(Subscriptions::class)->transition($subscription, SubscriptionState::Active, 'fizetve');

    $this->artisan('ventpay:forget-customer', ['customer' => $other, '--tenant' => $this->tenant->id, '--force' => true])
        ->assertFailed();

    expect(DB::table('customers')->where('id', $other)->value('name'))->toBe('Nagy Béla')
        ->and(DB::table('subscription_events')->where('subscription_id', $subscription)->where('reason', 'fizetve')->exists())->toBeTrue();
});

it('bérlő nélkül nem fut', function () {
    $this->artisan('ventpay:forget-customer', ['customer' => $this->customer, '--force' => true])->assertFailed();

    expect(DB::table('customers')->where('id', $this->customer)->value('name'))->toBe('Kovács Anna');
});
