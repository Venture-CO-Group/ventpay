<?php

declare(strict_types=1);

use App\Modules\Catalog\Domain\Contracts\Catalogue;
use App\Modules\Catalog\Domain\Contracts\PriceOverrides;
use App\Modules\Catalog\Domain\Pricing\PricingModel;
use App\Modules\Customers\Domain\Contracts\Customers;
use App\Modules\Payments\Domain\Contracts\Payments;
use App\Modules\Platform\Domain\Contracts\TenantContext;
use App\Modules\Platform\Domain\Contracts\TenantSettings;
use App\Modules\Platform\Domain\Money\Currency;
use App\Modules\Platform\Domain\Money\Money;
use App\Modules\Platform\Domain\Tenancy\Mode;
use App\Modules\Platform\Infrastructure\Eloquent\Tenant;
use App\Modules\Reporting\Domain\Contracts\CustomerAccountReport;
use App\Modules\Reporting\Domain\Contracts\MrrMovementReport;
use App\Modules\Reporting\Domain\Contracts\RevenueReport;
use App\Modules\Subscriptions\Domain\Contracts\Subscriptions;
use App\Modules\Subscriptions\Domain\SubscriptionState;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Tests\Concerns\LoadsTaxRates;
use Tests\Concerns\RefreshesSchema;

uses(RefreshesSchema::class, LoadsTaxRates::class);

/**
 * M7.10 / HUMAN-QUEUE #178 (g) + (e8): the MRR, revenue and customer reports
 * read the amount PINNED on the phase — the country override (M7.3) and the
 * MNB-derived price (v1.48.0) — and not the base list price.
 *
 * A subscription sold at a derived EUR price has an item that points at the
 * base-currency (HUF) price; read as the list price it was counted as forints
 * it never paid. A subscription pinned to a country with an override was
 * counted at the unreduced list price.
 */
beforeEach(function () {
    Queue::fake();
    config(['ventpay.billing.timing' => 'arrears']);
    config()->set('ventpay.fx.provider', 'mnb');
    config()->set('ventpay.live.fx', true);

    $this->context = app(TenantContext::class);
    $this->catalogue = app(Catalogue::class);
    $this->subscriptions = app(Subscriptions::class);
    $this->overrides = app(PriceOverrides::class);
    $this->settings = app(TenantSettings::class);

    $this->tenant = Tenant::create(['slug' => 'pinned', 'name' => 'Pinned Kft.', 'timezone' => 'Europe/Budapest', 'default_currency' => 'HUF']);
    $this->context->bind($this->tenant->id, Mode::Test);

    $this->huf = new Currency('HUF', 0);
    $this->eur = new Currency('EUR', 2);
    $this->loadTaxRate('DE', 'standard', 1900);
    $this->loadTaxRate('AT', 'standard', 2000);

    Carbon::setTestNow(Carbon::parse('2026-03-01T10:00:00', 'Europe/Budapest'));
});

afterEach(fn () => Carbon::setTestNow());

function pin_rate(string $rate, string $date): void
{
    DB::table('fx_rates')->insert([
        'id' => (string) Str::uuid(), 'currency' => 'EUR', 'unit' => 1, 'rate' => $rate, 'quote_date' => $date,
        'source' => 'mnb', 'fetched_at' => now(), 'created_at' => now(), 'updated_at' => now(),
    ]);
}

function pin_customer(string $country = 'DE'): string
{
    $customers = app(Customers::class);
    $id = $customers->create('Vevő '.Str::random(6))->id;
    $address = $customers->setBillingAddress($id, $country, '10115', 'Stadt', 'Straße 1');
    $customers->setBillingProfile($id, 'EUR', $address, null);

    $payments = app(Payments::class);
    $method = $payments->storePaymentMethod($id, 'pm_'.Str::random(10), 'visa', '4242', $country);
    $payments->acceptMandate($method->id, 'v1', 'I agree.', $country);

    return $id;
}

/** @param array<string, int> $overrides country => EUR minor units */
function pin_version(object $test, Currency $currency, int $base, array $overrides = []): string
{
    $plan = $test->catalogue->createPlan('ventstudio', 'p'.Str::lower(Str::random(6)), 'Plan');
    $version = $test->catalogue->draftVersion($plan->id);
    $price = $test->catalogue->addPrice($version->id, $currency, 'month', PricingModel::PerUnit, Money::of($base, $currency));

    foreach ($overrides as $country => $amount) {
        $test->overrides->set($price->id, $country, Money::of($amount, $currency));
    }

    $test->catalogue->publish($version->id);

    return $version->id;
}

function pin_subscribe(object $test, string $customer, string $version, string $currency, int $seats): string
{
    $subscription = $test->subscriptions->create($customer, $version, $currency, quantity: $seats);
    $test->subscriptions->transition($subscription->id, SubscriptionState::Active, 'fizetve');

    return $subscription->id;
}

it('az MRR a fázison rögzített származtatott árat olvassa, nem a HUF listaárat', function () {
    $version = pin_version($this, $this->huf, 3_000);
    pin_rate('400.00', '2026-03-01');
    $this->settings->setFxFallbackEnabled(true);
    pin_subscribe($this, pin_customer(), $version, 'EUR', 4);

    $snapshot = app(RevenueReport::class)->asOf(Carbon::now());

    // 4 seats x 7.50 EUR pinned. The list price (4 x 3 000 Ft) is a
    // different number in a different currency that was never charged.
    expect($snapshot->monthlyIn('EUR')->amountMinor)->toBe(3_000)
        ->and($snapshot->monthlyIn('HUF')->amountMinor)->toBe(0)
        ->and($snapshot->monthlyHuf->amountMinor)->toBe(12_000);
});

it('a származtatott ár rögzített: az árfolyam mozgása nem mozgatja az MRR EUR összegét', function () {
    $version = pin_version($this, $this->huf, 3_000);
    pin_rate('400.00', '2026-03-01');
    $this->settings->setFxFallbackEnabled(true);
    pin_subscribe($this, pin_customer(), $version, 'EUR', 1);

    pin_rate('500.00', '2026-03-02');
    Carbon::setTestNow(Carbon::parse('2026-03-02T10:00:00', 'Europe/Budapest'));

    $snapshot = app(RevenueReport::class)->asOf(Carbon::now());

    // The EUR amount stays 7.50; only its forint value follows today's quotation.
    expect($snapshot->monthlyIn('EUR')->amountMinor)->toBe(750)
        ->and($snapshot->monthlyHuf->amountMinor)->toBe(3_750);
});

it('az országfelülírással rögzített fázis MRR-je a felülírt összeg', function () {
    $version = pin_version($this, $this->eur, 1_000, ['DE' => 800]);
    pin_subscribe($this, pin_customer('DE'), $version, 'EUR', 3);

    $snapshot = app(RevenueReport::class)->asOf(Carbon::now());

    expect(DB::table('subscription_phases')->value('price_country'))->toBe('DE')
        ->and($snapshot->monthlyIn('EUR')->amountMinor)->toBe(2_400);
});

it('felülírás nélküli országban a listaár marad', function () {
    $version = pin_version($this, $this->eur, 1_000, ['DE' => 800]);
    pin_subscribe($this, pin_customer('AT'), $version, 'EUR', 3);

    expect(app(RevenueReport::class)->asOf(Carbon::now())->monthlyIn('EUR')->amountMinor)->toBe(3_000);
});

it('az MRR-mozgás (új és lemorzsolódott) is a rögzített összegen számol', function () {
    $overridden = pin_version($this, $this->eur, 1_000, ['DE' => 800]);
    $derived = pin_version($this, $this->huf, 3_000);
    pin_rate('400.00', '2026-03-01');
    $this->settings->setFxFallbackEnabled(true);

    $from = Carbon::now()->subDay();
    pin_subscribe($this, pin_customer('DE'), $overridden, 'EUR', 2);
    $churned = pin_subscribe($this, pin_customer('DE'), $derived, 'EUR', 2);

    $movement = app(MrrMovementReport::class)->between($from, Carbon::now()->addDay());

    // 2 x 8.00 EUR + 2 x 7.50 EUR = 31.00 EUR x 400 = 12 400 Ft
    expect($movement->new->amountMinor)->toBe(12_400);

    app(Subscriptions::class)->cancel($churned, immediately: true, reason: 'a vevő kérte');
    $movement = app(MrrMovementReport::class)->between($from, Carbon::now()->addDay());

    // The churned one is valued at ITS pin too: 2 x 7.50 EUR x 400 = 6 000 Ft.
    expect($movement->churn->amountMinor)->toBe(6_000);
});

it('a pin beolvasása nem kérdez újra árat csomagonként: a lekérdezésszám nem nő a darabszámmal', function () {
    $version = pin_version($this, $this->eur, 1_000, ['DE' => 800]);

    for ($i = 0; $i < 6; $i++) {
        pin_subscribe($this, pin_customer('DE'), $version, 'EUR', 1);
    }

    // Warm: the first call pays for caches (currencies, the tenant) that are not the report's.
    app(RevenueReport::class)->asOf(Carbon::now());

    DB::flushQueryLog();
    DB::enableQueryLog();
    app(RevenueReport::class)->asOf(Carbon::now());
    $six = count(DB::getQueryLog());

    for ($i = 0; $i < 6; $i++) {
        pin_subscribe($this, pin_customer('DE'), $version, 'EUR', 1);
    }

    DB::flushQueryLog();
    app(RevenueReport::class)->asOf(Carbon::now());
    $twelve = count(DB::getQueryLog());
    DB::disableQueryLog();

    expect($twelve)->toBe($six);
});

it('az ügyfél-riport licenc-sora is a rögzített árat olvassa', function () {
    $version = pin_version($this, $this->huf, 3_000);
    pin_rate('400.00', '2026-03-01');
    $this->settings->setFxFallbackEnabled(true);
    $customer = pin_customer();
    pin_subscribe($this, $customer, $version, 'EUR', 4);

    pin_rate('800.00', '2026-03-02');
    Carbon::setTestNow(Carbon::parse('2026-03-02T10:00:00', 'Europe/Budapest'));

    $licences = app(CustomerAccountReport::class)->licences($customer, Carbon::now());

    // 4 x 7.50 EUR x today's 800 = 24 000 Ft; the list price would say 12 000.
    expect($licences)->toHaveCount(1)
        ->and($licences[0]->monthlyHuf)->toBe(24_000);
});
