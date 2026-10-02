<?php

declare(strict_types=1);

use App\Modules\Billing\Application\RunBillingCycle;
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
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Tests\Concerns\LoadsTaxRates;
use Tests\Concerns\RebuildsSchemaWithoutTransaction;

uses(RebuildsSchemaWithoutTransaction::class, LoadsTaxRates::class);

/**
 * HUMAN-QUEUE #80 (a): a kivezetett bérlőt a számlázási lánc kihagyja — se
 * felvetés, se adódöntés, se véglegesítés, se terhelés. A bérlő pénze, de a
 * tulajdonosi döntés (2026-10-01) szerint a lánc egyszerűen megáll rajta.
 *
 * `RebuildsSchemaWithoutTransaction`, nem `RefreshesSchema` (mint a
 * `BillingCycleTest` többi tesztje): a kivezetés jelzőjét csak az OWNER
 * kapcsolat írhatja — az alkalmazás-szerep csak SELECT-et és INSERT-et kap a
 * `tenants` táblán (`enable_row_level_security` migráció) —, és egy másik
 * kapcsolat nem látja ennek a tesztnek a (különben visszagörgetett)
 * tranzakciójában még el nem köteleződött bérlő-sort. Tranzakció nélkül
 * mindkét kapcsolat ugyanazt a, valóban elkötelezett, sort látja.
 */
beforeEach(function () {
    $this->context = app(TenantContext::class);
    $this->tenant = Tenant::create(['slug' => 'off-bill', 'name' => 'Alpha Kft.', 'timezone' => 'Europe/Budapest']);
    $this->context->bind($this->tenant->id);

    $huf = new Currency('HUF', 0);
    $catalogue = app(Catalogue::class);
    $plan = $catalogue->createPlan('ventstudio', 'pro', 'Pro');
    $version = $catalogue->draftVersion($plan->id);
    $catalogue->addPrice($version->id, $huf, 'month', PricingModel::Flat, Money::of(31_000, $huf));
    $catalogue->publish($version->id);
    $this->version = $version->id;

    $this->loadTaxRate('HU', 'standard', 2700);

    Carbon::setTestNow(Carbon::parse('2026-03-01T00:00:00', 'Europe/Budapest'));
});

afterEach(fn () => Carbon::setTestNow());

function offboarded_billing_customer(string $name): string
{
    $customers = app(Customers::class);
    $id = $customers->create($name)->id;
    $customers->setBillingProfile($id, 'HUF', $customers->setBillingAddress($id, 'HU', '1011', 'Budapest', 'Fő utca 1.'));

    $payments = app(Payments::class);
    $method = $payments->storePaymentMethod($id, 'pm_'.substr(md5($name), 0, 8), 'visa', '4242');
    $payments->acceptMandate($method->id, 'v1', 'Hozzájárulok.', 'HU');

    return $id;
}

function offboarded_billing_subscription(string $customerId): string
{
    $subscriptions = app(Subscriptions::class);
    $subscription = $subscriptions->create($customerId, test()->version, 'HUF');
    $subscriptions->transition($subscription->id, SubscriptionState::Active, 'fizetve');

    return $subscription->id;
}

function offboarded_billing_cycle_at(string $moment): array
{
    Carbon::setTestNow(Carbon::parse($moment, 'Europe/Budapest'));

    return app(RunBillingCycle::class)->handle(Carbon::now());
}

it('a kivezetett bérlőt a számlázási lánc teljesen kihagyja', function () {
    config()->set('ventpay.live.payments', true);
    $subscription = offboarded_billing_subscription(offboarded_billing_customer('Kilépő Kft.'));

    DB::connection('pgsql_owner')->table('tenants')->where('id', $this->tenant->id)->update(['offboarded_at' => now()]);

    $report = offboarded_billing_cycle_at('2026-04-01T00:05:00');

    expect($report)->toMatchArray(['raised' => 0, 'reassessed' => 0, 'finalized' => 0, 'charged' => 0, 'no_method' => 0, 'outside_window' => 0, 'failed' => 0])
        ->and(DB::table('billing_documents')->where('subscription_id', $subscription)->count())->toBe(0)
        ->and(DB::table('payments')->count())->toBe(0);
});

it('a kivezetés UTÁN is kihagyja a láncot — egy már felvetett bizonylatot sem véglegesít tovább, sem terhel', function () {
    config()->set('ventpay.live.payments', false);
    $subscription = offboarded_billing_subscription(offboarded_billing_customer('Később Kilépő Kft.'));

    // Kivezetés előtt: a felvetés és a véglegesítés a szokásos módon
    // lezajlik — a kapcsoló csak a TERHELÉST tartja vissza (lásd
    // `BillingCycleTest`, „PAYMENTS_LIVE nélkül nem terhel").
    offboarded_billing_cycle_at('2026-04-01T00:05:00');
    $raised = DB::table('billing_documents')->where('subscription_id', $subscription)->first();
    expect($raised)->not->toBeNull();
    $statusBefore = $raised->status;

    DB::connection('pgsql_owner')->table('tenants')->where('id', $this->tenant->id)->update(['offboarded_at' => now()]);
    config()->set('ventpay.live.payments', true);

    $report = offboarded_billing_cycle_at('2026-04-01T01:05:00');

    expect($report)->toMatchArray(['finalized' => 0, 'charged' => 0])
        ->and(DB::table('billing_documents')->where('subscription_id', $subscription)->value('status'))->toBe($statusBefore)
        ->and(DB::table('payments')->count())->toBe(0);
});

it('nem kivezetett bérlőnél a kihagyás nem fut le — a lánc a szokásos módon véglegesít és terhel', function () {
    config()->set('ventpay.live.payments', true);
    $subscription = offboarded_billing_subscription(offboarded_billing_customer('Maradó Kft.'));

    $report = offboarded_billing_cycle_at('2026-04-01T00:05:00');

    expect($report)->toMatchArray(['raised' => 1, 'finalized' => 1, 'charged' => 1])
        ->and(DB::table('billing_documents')->where('subscription_id', $subscription)->value('status'))->toBe('paid');
});
