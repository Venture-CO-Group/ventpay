<?php

declare(strict_types=1);

use App\Modules\Billing\Domain\Contracts\BillingDocuments;
use App\Modules\Billing\Domain\Contracts\BillingRun;
use App\Modules\Catalog\Domain\Contracts\Catalogue;
use App\Modules\Catalog\Domain\Pricing\PricingModel;
use App\Modules\Customers\Domain\Contracts\Customers;
use App\Modules\Payments\Domain\Contracts\Payments;
use App\Modules\Payments\Domain\Payment\DisputeState;
use App\Modules\Platform\Domain\Contracts\TenantContext;
use App\Modules\Platform\Domain\Money\Currency;
use App\Modules\Platform\Domain\Money\Money;
use App\Modules\Platform\Infrastructure\Eloquent\Tenant;
use App\Modules\Subscriptions\Domain\Contracts\Subscriptions;
use App\Modules\Subscriptions\Domain\SubscriptionState;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Tests\Concerns\RebuildsSchemaWithoutTransaction;

uses(RebuildsSchemaWithoutTransaction::class);

/**
 * HUMAN-QUEUE #96 (b): a vita vesztésének saját előfizetés-következménye is
 * egy olyan ÍRÁS, amit a #80 (a) tulajdonosi döntése (2026-10-01) kivezetett
 * bérlőn megállít — ugyanúgy, ahogy a számlázási láncot és a behajtást is.
 *
 * A DISPUTE FELDOLGOZÁSA MAGA NEM áll meg: a kártyatársaság döntése attól
 * még megtörtént, hogy a bérlőt kivezettük, és a `dispute.lost` esemény —
 * amire a ledger-ellentételezés épül — ugyanúgy kimegy. Csak az ÚJ, ebben a
 * csomagban épült lépés marad el: az előfizetés nem mozdul `unpaid`-re, mert
 * az egy döntés-jellegű írás, pontosan az a fajta, amit a #80 (a) megállít.
 *
 * `RebuildsSchemaWithoutTransaction`, nem `RefreshesSchema`: a kivezetés
 * jelzőjét csak az OWNER kapcsolat írhatja (az alkalmazás-szerep csak
 * SELECT-et és INSERT-et kap a `tenants` táblán), és egy másik kapcsolat nem
 * látja ennek a tesztnek a (különben visszagörgetett) tranzakciójában még el
 * nem köteleződött bérlő-sort.
 */
beforeEach(function () {
    $this->context = app(TenantContext::class);
    $this->tenant = Tenant::create(['slug' => 'off-dispute', 'name' => 'Alpha Kft.', 'timezone' => 'Europe/Budapest']);
    $this->context->bind($this->tenant->id);

    $this->huf = new Currency('HUF', 0);
    $catalogue = app(Catalogue::class);
    $plan = $catalogue->createPlan('ventstudio', 'pro', 'Pro');
    $version = $catalogue->draftVersion($plan->id);
    $catalogue->addPrice($version->id, $this->huf, 'month', PricingModel::Flat, Money::of(31_000, $this->huf));
    $catalogue->publish($version->id);

    Carbon::setTestNow(Carbon::parse('2026-03-01T00:00:00', 'Europe/Budapest'));

    $customer = untaxed_customer(app(Customers::class)->create('Kivezetett Vitás Kft.')->id);
    $this->subscriptionId = app(Subscriptions::class)->create($customer, $version->id, 'HUF')->id;
    app(Subscriptions::class)->transition($this->subscriptionId, SubscriptionState::Active, 'fizetve');

    Carbon::setTestNow(Carbon::parse('2026-04-01T00:05:00', 'Europe/Budapest'));
    app(BillingRun::class)->execute(Carbon::now());

    $documentId = (string) DB::table('billing_documents')->value('id');
    app(BillingDocuments::class)->finalize($documentId);

    $this->payments = app(Payments::class);
    $method = $this->payments->storePaymentMethod($customer, 'pm_teszt', 'visa', '4242');
    $this->payment = $this->payments->payDocument($documentId, $method->id);
});

afterEach(fn () => Carbon::setTestNow());

function offboarded_dispute_offboard(string $tenantId): void
{
    DB::connection('pgsql_owner')->table('tenants')->where('id', $tenantId)->update(['offboarded_at' => now()]);
}

it('a kivezetett bérlőnél az elvesztett vita eseménye kimegy, de az előfizetés nem mozdul', function () {
    // Alapzaj: a `beforeEach` maga is ad egy `subscription.changed` eseményt
    // (incomplete → active, a fixture felvetele közben).
    $before = DB::table('outbox_events')->where('name', 'subscription.changed')->count();

    $dispute = $this->payments->openDispute(
        $this->payment->id, 'dp_offboarded', DisputeState::NeedsResponse, Money::of(31_000, $this->huf)
    );

    // Kivezetés a vita megnyitása UTÁN, a lezárás ELŐTT: a kártyatársaság
    // döntése a kivezetés pillanatában még nyitott, és pontosan ez a
    // TOCTOU-eset az, amit a #80 (a) már a dunning-oldalon is kezel.
    offboarded_dispute_offboard($this->tenant->id);

    $lost = $this->payments->advanceDispute($dispute->id, DisputeState::Lost);

    expect($lost->state)->toBe(DisputeState::Lost)
        ->and(DB::table('outbox_events')->where('name', 'dispute.lost')->count())->toBe(1)
        ->and(DB::table('outbox_events')->where('name', 'subscription.changed')->count())->toBe($before)
        ->and(app(Subscriptions::class)->find($this->subscriptionId)->state)->toBe(SubscriptionState::Active);
});
