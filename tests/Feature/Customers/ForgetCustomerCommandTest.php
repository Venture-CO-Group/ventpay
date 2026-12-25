<?php

declare(strict_types=1);

use App\Modules\Billing\Domain\Contracts\DocumentLinks;
use App\Modules\Billing\Domain\DocumentLinks\DocumentLinkOrigin;
use App\Modules\Catalog\Domain\Contracts\Catalogue;
use App\Modules\Catalog\Domain\Pricing\PricingModel;
use App\Modules\Customers\Domain\Contracts\Customers;
use App\Modules\Payments\Domain\CardUpdate\CardUpdateOrigin;
use App\Modules\Payments\Domain\Contracts\CardUpdateLinks;
use App\Modules\Payments\Domain\Contracts\Payments;
use App\Modules\Platform\Domain\Contracts\Reasons;
use App\Modules\Platform\Domain\Contracts\TenantContext;
use App\Modules\Platform\Domain\Money\Currency;
use App\Modules\Platform\Domain\Money\Money;
use App\Modules\Platform\Domain\Tenancy\Mode;
use App\Modules\Platform\Infrastructure\Eloquent\Tenant;
use App\Modules\Subscriptions\Domain\Contracts\Subscriptions;
use App\Modules\Subscriptions\Domain\SubscriptionState;
use App\Modules\Webhooks\Domain\Contracts\WebhookSender;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Tests\Concerns\RebuildsSchemaWithoutTransaction;

uses(RebuildsSchemaWithoutTransaction::class);

/**
 * M6.6: a `ventpay:forget-customer` owner-oldali fele. Tranzakció nélkül,
 * mert az owner kapcsolat nem látja egy nyitott teszttranzakció sorait.
 */
beforeEach(function () {
    $this->tenant = Tenant::create(['slug' => 'alpha', 'name' => 'Alpha Kft.', 'timezone' => 'Europe/Budapest']);
    app(TenantContext::class)->bind($this->tenant->id, Mode::Test);

    $huf = new Currency('HUF', 0);
    $catalogue = app(Catalogue::class);
    $plan = $catalogue->createPlan('ventstudio', 'pro', 'Pro');
    $version = $catalogue->draftVersion($plan->id);
    $catalogue->addPrice($version->id, $huf, 'month', PricingModel::Flat, Money::of(31_000, $huf));
    $catalogue->publish($version->id);

    $customers = app(Customers::class);
    $this->customer = $customers->create('Kovács Anna', 'anna@example.test', 'app:user-42')->id;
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

    // Egy dunning-folyamat a törlendő ügyfélre, egy felülbírálási
    // indoklással (HUMAN-QUEUE #72) — a `reasons` sornak a bérlő-cascade-on
    // kívül ez az egyetlen más útja, amin egy alanya elveszhet.
    // `void`, not `draft` — a still-open or draft document is "unsettled"
    // and would refuse the forget itself (`ForgetCustomer::handle()`),
    // which is not what this fixture is about.
    $document = (string) Str::uuid();
    DB::table('billing_documents')->insert([
        'id' => $document, 'tenant_id' => $this->tenant->id, 'subscription_id' => $this->subscription,
        'customer_id' => $this->customer, 'status' => 'void', 'currency' => 'HUF',
        'period_start' => $now, 'period_end' => $now->copy()->addMonth(), 'voided_at' => $now,
        'created_at' => $now, 'updated_at' => $now,
    ]);

    $this->dunningProcess = (string) Str::uuid();
    DB::table('dunning_processes')->insert([
        'id' => $this->dunningProcess, 'tenant_id' => $this->tenant->id, 'billing_document_id' => $document,
        'subscription_id' => $this->subscription, 'customer_id' => $this->customer,
        'state' => 'stopped', 'attempts' => 1, 'started_at' => $now, 'ended_at' => $now, 'ended_reason' => 'admin_override',
        'created_at' => $now, 'updated_at' => $now,
    ]);

    $this->dunningReason = app(Reasons::class)
        ->store('dunning_process', $this->dunningProcess, 'dunning.stopped_by_admin', 'Anna kérte, hogy ne keressük többet.');
});

it('a naplókból is kitakarítja a személyt, és ami adóbizonyíték, azt meghagyja', function () {
    $this->artisan('ventpay:forget-customer', ['customer' => $this->customer, '--tenant' => $this->tenant->id, '--force' => true])
        ->assertSuccessful();

    expect(DB::table('customers')->where('id', $this->customer)->value('name'))->toBe('[forgotten]')
        ->and(DB::table('subscription_events')->where('subscription_id', $this->subscription)->whereNotNull('note')->count())->toBe(0)
        ->and(DB::table('subscription_events')->where('subscription_id', $this->subscription)->where('reason', 'like', '%Anna%')->count())->toBe(0)
        ->and(DB::table('entitlement_snapshots')->where('customer_id', $this->customer)->count())->toBe(0)
        ->and(DB::table('audit_logs')->where('resource_type', 'customer')->where('resource_id', $this->customer)
            ->whereRaw("changes::text like '%app:user-42%'")->count())->toBe(0)
        ->and(DB::table('audit_logs')->where('resource_type', 'payment_method')->whereRaw("changes::text like '%4242%'")->count())->toBe(0)
        ->and(DB::table('maintenance_runs')->where('command', 'ventpay:forget-customer')->count())->toBe(1);
});

it('a törölt ügyfél dunning-folyamatainak indoklásait is törli (HUMAN-QUEUE #72, koordinátori SHOULD 1)', function () {
    // Egyetlen más útja sincs, ahogy egy `reasons` sor elveszhetne a bérlő
    // teljes törlésén kívül — ez az: a dunning-folyamat MARAD (nem az övé
    // a törlés), csak a benne szereplő szabad szöveg megy.
    $otherReason = app(Reasons::class)->store('dunning_process', (string) Str::uuid(), 'dunning.stopped_by_admin', 'Másik ügyfél, másik folyamat.');

    $this->artisan('ventpay:forget-customer', ['customer' => $this->customer, '--tenant' => $this->tenant->id, '--force' => true])
        ->assertSuccessful();

    expect(DB::table('dunning_processes')->where('id', $this->dunningProcess)->exists())->toBeTrue()
        ->and(DB::table('reasons')->where('id', $this->dunningReason)->exists())->toBeFalse()
        // Egy MÁSIK ügyfél (más dunning-folyamat) indoklása nem veszhet el.
        ->and(DB::table('reasons')->where('id', $otherReason)->exists())->toBeTrue();
});

it('a törölt ügyfél használati sorainak érvénytelenítési indoklásait is törli (#108 b)', function () {
    $record = (string) Str::uuid();
    DB::table('usage_records')->insert([
        'id' => $record, 'tenant_id' => $this->tenant->id, 'subscription_id' => $this->subscription,
        'meter_key' => 'api_calls', 'quantity' => 10, 'occurred_at' => now(), 'recorded_at' => now(),
        'reference' => 'ref-'.Str::random(6),
    ]);
    $reason = app(Reasons::class)->store('usage_record', $record, 'usage_record.voided', 'Anna kétszer jelentette.');
    DB::table('usage_records')->where('id', $record)->update(['voided_at' => now(), 'void_reason_ref' => $reason]);

    $this->artisan('ventpay:forget-customer', ['customer' => $this->customer, '--tenant' => $this->tenant->id, '--force' => true])
        ->expectsOutputToContain('1 usage void reason(s)')
        ->assertSuccessful();

    expect(DB::table('reasons')->where('id', $reason)->exists())->toBeFalse()
        ->and(DB::table('usage_records')->where('id', $record)->exists())->toBeTrue();
});

it('a törölt ügyfél lemondási megjegyzéseit is törli, a 730 nap előtt (M7.5)', function () {
    $reason = app(Reasons::class)->store('subscription', $this->subscription, 'subscription.cancellation_feedback', 'Anna szerint drága.');
    $other = app(Reasons::class)->store('subscription', (string) Str::uuid(), 'subscription.cancellation_feedback', 'Másik ügyfél.');

    $this->artisan('ventpay:forget-customer', ['customer' => $this->customer, '--tenant' => $this->tenant->id, '--force' => true])
        ->expectsOutputToContain('1 cancellation feedback text(s)')
        ->assertSuccessful();

    expect(DB::table('reasons')->where('id', $reason)->exists())->toBeFalse()
        ->and(DB::table('reasons')->where('id', $other)->exists())->toBeTrue();
});

it('a törölt ügyfél élő kártyafrissítő linkjeit visszavonja (M7.6, ADR 0007)', function () {
    $url = (string) app(CardUpdateLinks::class)
        ->issue($this->subscription, CardUpdateOrigin::Api)->url;

    $this->artisan('ventpay:forget-customer', ['customer' => $this->customer, '--tenant' => $this->tenant->id, '--force' => true])
        ->assertSuccessful();

    $link = DB::table('card_update_links')->first();

    expect($link->revoked_at)->not->toBeNull()
        ->and($link->revoke_reason)->toBe('customer_forgotten');

    app(TenantContext::class)->forget();
    $this->withoutVite()->get('/p/card/'.substr($url, strrpos($url, '/') + 1))->assertNotFound();
});

it('a törölt ügyfél élő bizonylatlinkjét visszavonja (M7.7, ADR 0007)', function () {
    $now = now();
    $document = (string) Str::uuid();
    DB::table('billing_documents')->insert([
        'id' => $document, 'tenant_id' => $this->tenant->id, 'subscription_id' => $this->subscription,
        'customer_id' => $this->customer, 'status' => 'paid', 'currency' => 'HUF',
        'period_start' => $now, 'period_end' => $now->copy()->addMonth(), 'finalized_at' => $now,
        'created_at' => $now, 'updated_at' => $now,
    ]);
    $url = (string) app(DocumentLinks::class)->issue($document, DocumentLinkOrigin::Api)->url;

    $this->artisan('ventpay:forget-customer', ['customer' => $this->customer, '--tenant' => $this->tenant->id, '--force' => true])
        ->assertSuccessful();

    $link = DB::table('document_links')->first();

    expect($link->revoked_at)->not->toBeNull()
        ->and($link->revoke_reason)->toBe('customer_forgotten');

    app(TenantContext::class)->forget();
    $this->withoutVite()->get('/p/invoice/'.substr($url, strrpos($url, '/') + 1))->assertNotFound();
});

it('a subject_ref-fel jelölt sort törli AKKOR IS, ha a címzett azóta megváltozott', function () {
    $now = now();
    $matching = (string) Str::uuid();
    $other = (string) Str::uuid();

    DB::table('mail_dispatches')->insert([
        [
            'id' => $matching, 'tenant_id' => $this->tenant->id, 'to' => 'anna@example.test',
            'subject' => '', 'template' => 'ventpay.dunning.customer_action_required',
            'data' => '{}', 'subject_ref' => 'customer:'.$this->customer,
            'status' => 'sent', 'attempts' => 1, 'created_at' => $now, 'updated_at' => $now,
        ],
        [
            'id' => $other, 'tenant_id' => $this->tenant->id, 'to' => 'masvalaki@example.test',
            'subject' => '', 'template' => 'ventpay.dunning.customer_action_required',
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

it('kitisztítja a customer_ref-et az outbox_events és a webhook_deliveries payloadjából, mást nem bánt', function () {
    // Az outbox_events és a webhook_deliveries append-only, gránttal védett
    // tábla (nem alkalmazáslogikával) — az alkalmazás-szerep nem törölheti a
    // sorokat, csak az owner tudja a payloadot módosítani. Egy publikálatlan
    // vagy holtlevél sor enélkül a végtelenségig hordozná a hivatkozást.
    //
    // Saját, előfizetés nélküli ügyfél — nem `$this->customer` —, hogy a
    // beforeEach saját (valódi, `customer_ref`-et is vivő) subscription.changed
    // eseményei ne keveredjenek a szám alá.
    $customer = app(Customers::class)->create('Nagy Péter', null, 'app:user-77')->id;

    $now = now();

    $outboxMatching = (string) Str::uuid();
    $outboxNoRef = (string) Str::uuid();
    $outboxOther = (string) Str::uuid();

    DB::table('outbox_events')->insert([
        [
            'id' => $outboxMatching, 'tenant_id' => $this->tenant->id, 'name' => 'subscription.changed',
            'payload' => json_encode(['subscription_id' => 'sub-1', 'customer_id' => $customer, 'customer_ref' => 'ventstudio:tenant_42']),
            'created_at' => $now, 'updated_at' => $now,
        ],
        // Ugyanennek az ügyfélnek, de a bevezetés előtti alakban — nincs
        // `customer_ref` kulcs. `jsonb_exists` ezt nem találja meg, és nem is
        // szabad: nincs mit '[forgotten]'-re cserélni egy kulcson, ami nincs
        // is ott.
        [
            'id' => $outboxNoRef, 'tenant_id' => $this->tenant->id, 'name' => 'subscription.created',
            'payload' => json_encode(['subscription_id' => 'sub-1', 'customer_id' => $customer]),
            'created_at' => $now, 'updated_at' => $now,
        ],
        // A kollégáé — ő marad érintetlen.
        [
            'id' => $outboxOther, 'tenant_id' => $this->tenant->id, 'name' => 'subscription.changed',
            'payload' => json_encode(['subscription_id' => 'sub-other', 'customer_id' => $this->colleague, 'customer_ref' => 'ventstudio:tenant_99']),
            'created_at' => $now, 'updated_at' => $now,
        ],
    ]);

    $endpointId = (string) Str::uuid();

    DB::table('webhook_endpoints')->insert([
        'id' => $endpointId, 'tenant_id' => $this->tenant->id, 'url' => 'https://ventsign.test/hooks',
        'event_names' => json_encode(['subscription.changed']), 'secret_version' => 1, 'active' => true,
        'created_at' => $now, 'updated_at' => $now,
    ]);

    $deliveryPending = (string) Str::uuid();
    $deliveryDeadLettered = (string) Str::uuid();
    $deliveryOther = (string) Str::uuid();

    DB::table('webhook_deliveries')->insert([
        [
            'id' => $deliveryPending, 'tenant_id' => $this->tenant->id, 'endpoint_id' => $endpointId,
            'event_id' => (string) Str::uuid(), 'event_name' => 'subscription.changed',
            'payload' => json_encode(['subscription_id' => 'sub-1', 'customer_id' => $customer, 'customer_ref' => 'ventstudio:tenant_42']),
            'status' => 'pending', 'attempts' => 0, 'dead_lettered_at' => null,
            'created_at' => $now, 'updated_at' => $now,
        ],
        // A holtlevél él a legtovább — pont ezért nem szabad kihagyni.
        [
            'id' => $deliveryDeadLettered, 'tenant_id' => $this->tenant->id, 'endpoint_id' => $endpointId,
            'event_id' => (string) Str::uuid(), 'event_name' => 'subscription.changed',
            'payload' => json_encode(['subscription_id' => 'sub-1', 'customer_id' => $customer, 'customer_ref' => 'ventstudio:tenant_42']),
            'status' => 'dead_lettered', 'attempts' => 6, 'dead_lettered_at' => $now,
            'created_at' => $now, 'updated_at' => $now,
        ],
        [
            'id' => $deliveryOther, 'tenant_id' => $this->tenant->id, 'endpoint_id' => $endpointId,
            'event_id' => (string) Str::uuid(), 'event_name' => 'subscription.changed',
            'payload' => json_encode(['subscription_id' => 'sub-other', 'customer_id' => $this->colleague, 'customer_ref' => 'ventstudio:tenant_99']),
            'status' => 'pending', 'attempts' => 0, 'dead_lettered_at' => null,
            'created_at' => $now, 'updated_at' => $now,
        ],
    ]);

    Artisan::call('ventpay:forget-customer', ['customer' => $customer, '--tenant' => $this->tenant->id, '--force' => true]);

    expect(json_decode((string) DB::table('outbox_events')->where('id', $outboxMatching)->value('payload'), true)['customer_ref'])->toBe('[forgotten]')
        ->and(json_decode((string) DB::table('outbox_events')->where('id', $outboxNoRef)->value('payload'), true))->not->toHaveKey('customer_ref')
        ->and(json_decode((string) DB::table('outbox_events')->where('id', $outboxOther)->value('payload'), true)['customer_ref'])->toBe('ventstudio:tenant_99')
        ->and(json_decode((string) DB::table('webhook_deliveries')->where('id', $deliveryPending)->value('payload'), true)['customer_ref'])->toBe('[forgotten]')
        ->and(json_decode((string) DB::table('webhook_deliveries')->where('id', $deliveryDeadLettered)->value('payload'), true)['customer_ref'])->toBe('[forgotten]')
        ->and(json_decode((string) DB::table('webhook_deliveries')->where('id', $deliveryOther)->value('payload'), true)['customer_ref'])->toBe('ventstudio:tenant_99');
});

it('egy ELŐTAGGAL szűrt végpont sorban álló kézbesítése a FELEJTÉS után SAJÁT hibakóddal áll meg', function () {
    // HUMAN-QUEUE #101 followup (PR #96 review, round 2): a parancs a már
    // sorban álló kézbesítés `customer_ref`-jét `'[forgotten]'`-re írja (fent,
    // "kitisztítja a customer_ref-et…"). Ha a végpont elő van véve egy
    // előtagra, ez korábban egy FÉLREVEZETŐ `customer_ref_prefix_mismatch`-ként
    // állt meg — a sor tényleg nem ment ki, de nem azért, mert a hivatkozás
    // egy MÁSIK appé, hanem mert az ügyfelet elfelejtettük.
    Http::fake(['https://ventstudio.test/*' => Http::response('', 200)]);

    $customer = app(Customers::class)->create('Tóth Gábor', null, 'app:user-55')->id;

    $now = now();
    $endpointId = (string) Str::uuid();

    DB::table('webhook_endpoints')->insert([
        'id' => $endpointId, 'tenant_id' => $this->tenant->id, 'url' => 'https://ventstudio.test/hooks',
        'event_names' => json_encode(['subscription.changed']), 'secret_version' => 1, 'active' => true,
        'customer_ref_prefix' => 'ventstudio',
        'created_at' => $now, 'updated_at' => $now,
    ]);

    $deliveryId = (string) Str::uuid();

    DB::table('webhook_deliveries')->insert([
        'id' => $deliveryId, 'tenant_id' => $this->tenant->id, 'endpoint_id' => $endpointId,
        'event_id' => (string) Str::uuid(), 'event_name' => 'subscription.changed',
        'payload' => json_encode(['subscription_id' => 'sub-1', 'customer_id' => $customer, 'customer_ref' => 'ventstudio:tenant_55']),
        'status' => 'pending', 'attempts' => 0, 'dead_lettered_at' => null,
        'created_at' => $now, 'updated_at' => $now,
    ]);

    Artisan::call('ventpay:forget-customer', ['customer' => $customer, '--tenant' => $this->tenant->id, '--force' => true]);

    expect(json_decode((string) DB::table('webhook_deliveries')->where('id', $deliveryId)->value('payload'), true)['customer_ref'])
        ->toBe('[forgotten]');

    app(WebhookSender::class)->deliverDue();

    Http::assertNothingSent();

    $row = DB::table('webhook_deliveries')->where('id', $deliveryId)->first();

    expect($row->status)->toBe('dead_lettered')
        ->and($row->failure)->toBe('customer_forgotten')
        ->and($row->dead_lettered_at)->not->toBeNull();
});

it('másodszor futtatva a customer_ref-kitisztítás is nullát jelent', function () {
    $customer = app(Customers::class)->create('Szabó Éva', null, 'app:user-88')->id;

    $now = now();

    DB::table('outbox_events')->insert([
        'id' => (string) Str::uuid(), 'tenant_id' => $this->tenant->id, 'name' => 'subscription.changed',
        'payload' => json_encode(['subscription_id' => 'sub-2', 'customer_id' => $customer, 'customer_ref' => 'ventstudio:tenant_42']),
        'created_at' => $now, 'updated_at' => $now,
    ]);

    $this->artisan('ventpay:forget-customer', ['customer' => $customer, '--tenant' => $this->tenant->id, '--force' => true])
        ->assertSuccessful()
        ->expectsOutputToContain('1 outbox customer_ref(s)');

    $this->artisan('ventpay:forget-customer', ['customer' => $customer, '--tenant' => $this->tenant->id, '--force' => true])
        ->assertSuccessful()
        // One expectation: both counts are on the same output line, and a
        // matched line is consumed by the first expectation that finds it.
        ->expectsOutputToContain('0 outbox customer_ref(s), 0 webhook delivery customer_ref(s)');
});

it('bérlő nélkül nem fut', function () {
    $this->artisan('ventpay:forget-customer', ['customer' => $this->customer, '--force' => true])->assertFailed();

    expect(DB::table('customers')->where('id', $this->customer)->value('name'))->toBe('Kovács Anna');
});
