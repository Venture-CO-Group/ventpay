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
use App\Modules\Platform\Infrastructure\Outbox\RelayOutbox;
use App\Modules\Subscriptions\Domain\Contracts\Subscriptions;
use App\Modules\Subscriptions\Domain\SubscriptionState;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Tests\Concerns\RebuildsSchemaWithoutTransaction;

uses(RebuildsSchemaWithoutTransaction::class);

/**
 * HUMAN-QUEUE #96 (b) × #80 (a), owner decisions of 2026-10-01, reworked per
 * the PR #102 review (design SHOULD accepted 2026-10-02): the lost dispute's
 * own subscription consequence now lives in the Dunning module's listener —
 * and that listener is exactly where the offboarded-tenant freeze has to be
 * checked, since Payments no longer knows this consequence exists at all.
 *
 * `RebuildsSchemaWithoutTransaction`, not `RefreshesSchema` (the same reason
 * `OffboardedTenantDunningTest`/`OffboardedTenantBillingTest` need it): the
 * offboarding flag can only be written through the OWNER connection — the
 * application role gets only `select`/`insert` on `tenants` — and a second
 * connection cannot see this test's own (otherwise rolled-back) transaction's
 * uncommitted tenant row. Without a transaction, both connections see the
 * same, genuinely committed, row.
 */
beforeEach(function () {
    Carbon::setTestNow(Carbon::parse('2026-03-01T00:00:00', 'Europe/Budapest'));

    $this->tenant = Tenant::create(['slug' => 'off-dispute', 'name' => 'Alpha Kft.', 'timezone' => 'Europe/Budapest']);
    app(TenantContext::class)->bind($this->tenant->id);

    $this->huf = new Currency('HUF', 0);
    $catalogue = app(Catalogue::class);
    $plan = $catalogue->createPlan('ventstudio', 'pro', 'Pro');
    $version = $catalogue->draftVersion($plan->id);
    $catalogue->addPrice($version->id, $this->huf, 'month', PricingModel::Flat, Money::of(31_000, $this->huf));
    $catalogue->publish($version->id);

    $customer = untaxed_customer(app(Customers::class)->create('Kivezetett Vitás Kft.')->id);
    $this->subscriptionId = app(Subscriptions::class)->create($customer, $version->id, 'HUF')->id;
    app(Subscriptions::class)->transition($this->subscriptionId, SubscriptionState::Active, 'fizetve');

    $periodEnd = app(Subscriptions::class)->find($this->subscriptionId)->currentPeriodEnd;
    Carbon::setTestNow($periodEnd->copy()->addMinutes(5));
    app(BillingRun::class)->execute(Carbon::now());

    $documentId = (string) DB::table('billing_documents')->where('subscription_id', $this->subscriptionId)->value('id');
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
    $before = DB::table('outbox_events')->where('name', 'subscription.changed')->count();

    $dispute = $this->payments->openDispute(
        $this->payment->id, 'dp_offboarded', DisputeState::NeedsResponse, Money::of(31_000, $this->huf)
    );

    // Kivezetés a vita megnyitása UTÁN, a lezárás ELŐTT: a kártyatársaság
    // döntése a kivezetés pillanatában még nyitott, és pontosan ez a
    // TOCTOU-eset az, amit a #80 (a) már a dunning-oldalon is kezel.
    offboarded_dispute_offboard($this->tenant->id);

    $lost = $this->payments->advanceDispute($dispute->id, DisputeState::Lost);

    // A vita saját könyvelése a kivezetéstől függetlenül megtörtént — ez
    // NEM a listener dolga, Payments ezt magától, a maga tranzakciójában
    // végezte el.
    expect($lost->state)->toBe(DisputeState::Lost)
        ->and(DB::table('outbox_events')->where('name', 'dispute.lost')->count())->toBe(1);

    app(RelayOutbox::class)->handle();

    expect(DB::table('outbox_events')->where('name', 'subscription.changed')->count())->toBe($before)
        ->and(app(Subscriptions::class)->find($this->subscriptionId)->state)->toBe(SubscriptionState::Active);
});
