<?php

declare(strict_types=1);

use App\Modules\Billing\Domain\Contracts\BillingRun;
use App\Modules\Billing\Domain\Contracts\ProrationPlanner;
use App\Modules\Catalog\Domain\Contracts\Catalogue;
use App\Modules\Catalog\Domain\PriceNotAvailable as NoPrice;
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
use App\Modules\Subscriptions\Domain\Cancellation\ClosingCharge;
use App\Modules\Subscriptions\Domain\ChangeReason;
use App\Modules\Subscriptions\Domain\Contracts\CancellationFlow;
use App\Modules\Subscriptions\Domain\Contracts\Subscriptions;
use App\Modules\Subscriptions\Domain\SubscriptionState;
use Illuminate\Database\QueryException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Concerns\LoadsTaxRates;
use Tests\Concerns\RefreshesSchema;

uses(RefreshesSchema::class, LoadsTaxRates::class);

/**
 * HUMAN-QUEUE #178 (e): an MNB-derived price is PINNED on the phase that opens
 * with it. Re-resolution — the billing run, the preview, the proration, a seat
 * change — reads the pin and never the rate, so a running subscription's price
 * moves neither with the market nor with the tenant's switch.
 */
beforeEach(function () {
    config(['ventpay.billing.timing' => 'arrears']);
    config()->set('ventpay.fx.provider', 'mnb');
    config()->set('ventpay.live.fx', true);

    $this->context = app(TenantContext::class);
    $this->catalogue = app(Catalogue::class);
    $this->subscriptions = app(Subscriptions::class);
    $this->customers = app(Customers::class);
    $this->settings = app(TenantSettings::class);
    $this->run = app(BillingRun::class);

    $this->tenant = Tenant::create(['slug' => 'alpha', 'name' => 'Alpha Kft.', 'timezone' => 'Europe/Budapest', 'default_currency' => 'HUF']);
    $this->context->bind($this->tenant->id, Mode::Test);

    $this->huf = new Currency('HUF', 0);
    $this->loadTaxRate('DE', 'standard', 1900);

    Carbon::setTestNow(Carbon::parse('2026-03-01T00:00:00', 'Europe/Budapest'));
});

afterEach(fn () => Carbon::setTestNow());

function fxbill_rate(string $rate, string $date): string
{
    $id = (string) Str::uuid();

    DB::table('fx_rates')->insert([
        'id' => $id, 'currency' => 'EUR', 'unit' => 1, 'rate' => $rate, 'quote_date' => $date,
        'source' => 'mnb', 'fetched_at' => now(), 'created_at' => now(), 'updated_at' => now(),
    ]);

    return $id;
}

/** A published version priced in HUF only: the tenant's base currency. */
function fxbill_version(object $test, int $unit, ?string $planId = null): array
{
    $planId ??= $test->catalogue->createPlan('ventstudio', 'p'.Str::lower(Str::random(6)), 'Plan')->id;
    $version = $test->catalogue->draftVersion($planId);
    $test->catalogue->addPrice($version->id, $test->huf, 'month', PricingModel::PerUnit, Money::of($unit, $test->huf));
    $test->catalogue->publish($version->id);

    return [$version->id, $planId];
}

function fxbill_customer(): string
{
    $customers = app(Customers::class);
    $id = $customers->create('Vevő '.Str::random(6))->id;
    $address = $customers->setBillingAddress($id, 'DE', '10115', 'Stadt', 'Straße 1');
    $customers->setBillingProfile($id, 'EUR', $address, null);

    $payments = app(Payments::class);
    $method = $payments->storePaymentMethod($id, 'pm_'.Str::random(10), 'visa', '4242', 'DE');
    $payments->acceptMandate($method->id, 'v1', 'I agree.', 'DE');

    return $id;
}

function fxbill_subscribe(object $test, string $version, int $quantity = 1): string
{
    $subscription = $test->subscriptions->create(fxbill_customer(), $version, 'EUR', quantity: $quantity);
    $test->subscriptions->transition($subscription->id, SubscriptionState::Active, 'fizetve');

    return $subscription->id;
}

function fxbill_sweep(string $moment): int
{
    Carbon::setTestNow(Carbon::parse($moment, 'Europe/Budapest'));

    return app(BillingRun::class)->execute(Carbon::now());
}

function fxbill_phases(string $subscriptionId): array
{
    return DB::table('subscription_phases')->where('subscription_id', $subscriptionId)->orderBy('ordinal')->get()->all();
}

it('kikapcsolt bérlőn a deviza ár nélküli előfizetés létrehozása PriceNotAvailable, és semmi nem íródik', function () {
    [$version] = fxbill_version($this, 3_000);
    fxbill_rate('400.00', '2026-03-01');

    expect(fn () => $this->subscriptions->create(fxbill_customer(), $version, 'EUR'))->toThrow(NoPrice::class)
        ->and(DB::table('subscriptions')->count())->toBe(0);
});

it('bekapcsolva a fázis rögzíti a származtatott árat, a forrást és az árfolyam hivatkozását', function () {
    [$version] = fxbill_version($this, 3_000);
    $rate = fxbill_rate('400.00', '2026-03-01');
    $this->settings->setFxFallbackEnabled(true);

    $subscription = fxbill_subscribe($this, $version);
    $phase = fxbill_phases($subscription)[0];

    expect($phase->price_source)->toBe('fx_derived')
        // 3 000 Ft / 400 = 7.50 EUR
        ->and((int) $phase->price_amount_minor)->toBe(750)
        ->and($phase->price_currency)->toBe('EUR')
        ->and($phase->price_base_currency)->toBe('HUF')
        ->and(json_decode((string) $phase->price_fx_rate_ids, true))->toBe([$rate])
        ->and((string) $phase->price_fx_quote_date)->toStartWith('2026-03-01')
        // The item points at the base price: there is no EUR price row.
        ->and(DB::table('subscription_items')->where('subscription_id', $subscription)->count())->toBe(1);
});

it('az árfolyam mozgása és a kapcsoló kikapcsolása a futó előfizetés számláját nem változtatja — az előnézet és a számla egyezik', function () {
    [$version] = fxbill_version($this, 3_000);
    fxbill_rate('400.00', '2026-03-01');
    $this->settings->setFxFallbackEnabled(true);
    $subscription = fxbill_subscribe($this, $version, 4);

    // The market moves a lot and the tenant switches the fallback off; the
    // rate on file for 1 April is 5 weeks newer than the phase's pin.
    fxbill_rate('800.00', '2026-03-31');
    $this->settings->setFxFallbackEnabled(false);

    Carbon::setTestNow(Carbon::parse('2026-03-20T00:00:00', 'Europe/Budapest'));
    $preview = $this->run->previewNext($subscription);
    expect($preview)->not->toBeNull();

    fxbill_sweep('2026-04-01T00:05:00');

    $document = DB::table('billing_documents')->where('subscription_id', $subscription)->first();
    $line = DB::table('billing_document_lines')->where('billing_document_id', $document->id)->first();

    // 4 seats × 7.50 EUR — not 3.75 (the new rate) and not a refusal.
    expect((int) $document->subtotal_minor)->toBe(3_000)
        ->and((int) $line->unit_amount_minor)->toBe(750)
        ->and($document->currency)->toBe('EUR')
        ->and($preview->subtotal->amountMinor)->toBe(3_000);
});

it('létszámváltás örökli a rögzítést, és a rögzített áron arányosít — árfolyam nélkül', function () {
    [$version] = fxbill_version($this, 3_000);
    $rate = fxbill_rate('400.00', '2026-03-01');
    $this->settings->setFxFallbackEnabled(true);
    $subscription = fxbill_subscribe($this, $version, 2);

    // No rate within reach any more, and the switch is off.
    $this->settings->setFxFallbackEnabled(false);
    Carbon::setTestNow(Carbon::parse('2026-03-16T00:00:00', 'Europe/Budapest'));
    $this->subscriptions->changeNow($subscription, $version, ChangeReason::CustomerRequest, quantity: 3);

    $phases = fxbill_phases($subscription);

    expect($phases)->toHaveCount(2)
        ->and($phases[1]->price_source)->toBe('fx_derived')
        ->and((int) $phases[1]->price_amount_minor)->toBe(750)
        ->and(json_decode((string) $phases[1]->price_fx_rate_ids, true))->toBe([$rate]);

    fxbill_sweep('2026-04-01T00:05:00');

    $document = DB::table('billing_documents')->where('subscription_id', $subscription)->first();
    $lines = DB::table('billing_document_lines')->where('billing_document_id', $document->id)->orderBy('line_number')
        ->get(['kind', 'amount_minor'])->map(fn ($l): array => [$l->kind, (int) $l->amount_minor])->all();

    // 2 seats for the month at 7.50 EUR = 15.00; the third seat joined on the 16th (15 of 31 days left).
    expect($lines[0])->toBe(['subscription', 1_500])
        ->and($lines)->toHaveCount(3);
});

it('csomagváltásnál az új fázis a váltás napjának árfolyamán származtat újra, a régi fázis rögzítése marad', function () {
    [$v1, $plan] = fxbill_version($this, 3_000);
    [$v2] = fxbill_version($this, 6_000, $plan);
    $first = fxbill_rate('400.00', '2026-03-01');
    $this->settings->setFxFallbackEnabled(true);
    $subscription = fxbill_subscribe($this, $v1);

    $second = fxbill_rate('500.00', '2026-03-16');
    Carbon::setTestNow(Carbon::parse('2026-03-16T10:00:00', 'Europe/Budapest'));
    $this->subscriptions->changeNow($subscription, $v2, ChangeReason::CustomerRequest);

    $phases = fxbill_phases($subscription);

    expect((int) $phases[0]->price_amount_minor)->toBe(750)
        ->and(json_decode((string) $phases[0]->price_fx_rate_ids, true))->toBe([$first])
        // 6 000 Ft / 500 = 12.00 EUR, at the rate valid on the change's day.
        ->and((int) $phases[1]->price_amount_minor)->toBe(1_200)
        ->and(json_decode((string) $phases[1]->price_fx_rate_ids, true))->toBe([$second]);
});

it('az explicit devizaáras előfizetés fázisán nincs rögzítés', function () {
    $plan = $this->catalogue->createPlan('ventstudio', 'x'.Str::lower(Str::random(6)), 'X');
    $draft = $this->catalogue->draftVersion($plan->id);
    $this->catalogue->addPrice($draft->id, $this->huf, 'month', PricingModel::PerUnit, Money::of(3_000, $this->huf));
    $this->catalogue->addPrice($draft->id, new Currency('EUR', 2), 'month', PricingModel::PerUnit, Money::of(900, new Currency('EUR', 2)));
    $this->catalogue->publish($draft->id);
    $this->settings->setFxFallbackEnabled(true);

    $subscription = fxbill_subscribe($this, $draft->id);
    $phase = fxbill_phases($subscription)[0];

    expect($phase->price_source)->toBeNull()
        ->and($phase->price_amount_minor)->toBeNull()
        ->and($phase->price_fx_rate_ids)->toBeNull();
});

it('a séma: a rögzítés mind-vagy-semmi, és csak ismert forrást fogad', function () {
    [$version] = fxbill_version($this, 3_000);
    fxbill_rate('400.00', '2026-03-01');
    $this->settings->setFxFallbackEnabled(true);
    $subscription = fxbill_subscribe($this, $version);

    $bad = fn (array $columns) => fn () => DB::transaction(fn () => DB::table('subscription_phases')
        ->where('subscription_id', $subscription)->update($columns));

    // The phase is pinned: taking one column away, naming an unknown source
    // and a zero amount are each refused.
    $cases = [
        ['price_amount_minor' => null],
        ['price_source' => 'wat'],
        ['price_source' => null],
        ['price_amount_minor' => 0],
        ['price_fx_rate_ids' => '{}'],
        ['price_fx_rate_ids' => '[]'],
        ['price_currency' => null],
        ['price_base_currency' => null],
        ['price_currency' => 'HUF'],
        ['price_currency' => 'eur'],
    ];

    foreach ($cases as $change) {
        expect($bad($change))->toThrow(QueryException::class, 'subscription_phases_fx_pin_whole');
    }
});

/** Stripe-free: advance billing of a derived subscription, then the market moves and the tenant switches off. */
it('ELŐRE számlázásnál (éles útvonal) a következő periódus díja is a rögzített ár — árfolyammozgás és kikapcsolt kapcsoló mellett', function () {
    config(['ventpay.billing.timing' => 'advance']);
    [$version] = fxbill_version($this, 3_000);
    fxbill_rate('400.00', '2026-03-01');
    $this->settings->setFxFallbackEnabled(true);
    $subscription = fxbill_subscribe($this, $version, 4);

    fxbill_sweep('2026-03-01T00:05:00');

    fxbill_rate('800.00', '2026-03-31');
    $this->settings->setFxFallbackEnabled(false);

    // advanceFeeLines and opensOnUsagePrice both price the phase here; either
    // asking the catalogue for a EUR price row would throw.
    fxbill_sweep('2026-04-01T00:05:00');

    $documents = DB::table('billing_documents')->where('subscription_id', $subscription)->orderBy('period_start')->get()->all();

    expect($documents)->toHaveCount(2)
        ->and((int) $documents[0]->subtotal_minor)->toBe(3_000)
        ->and((int) $documents[1]->subtotal_minor)->toBe(3_000)
        ->and($documents[1]->currency)->toBe('EUR');
});

it('ütemezett SIMA létszámváltás: kikapcsolt kapcsoló mellett is ütemezhető, és a határon örökli a rögzítést', function () {
    [$version] = fxbill_version($this, 3_000);
    $rate = fxbill_rate('400.00', '2026-03-01');
    $this->settings->setFxFallbackEnabled(true);
    $subscription = fxbill_subscribe($this, $version, 2);
    $this->settings->setFxFallbackEnabled(false);

    // Same version: the pin carries it, no rate and no switch are asked.
    $this->subscriptions->scheduleChange($subscription, $version, 3);

    Carbon::setTestNow(Carbon::parse('2026-04-01T00:10:00', 'Europe/Budapest'));
    expect($this->subscriptions->applyDueSchedules())->toBe(1);

    $phases = fxbill_phases($subscription);

    expect($phases)->toHaveCount(2)
        ->and((int) $phases[1]->quantity)->toBe(3)
        ->and($phases[1]->price_source)->toBe('fx_derived')
        ->and((int) $phases[1]->price_amount_minor)->toBe(750)
        ->and(json_decode((string) $phases[1]->price_fx_rate_ids, true))->toBe([$rate]);
});

it('ütemezett CSOMAGVÁLTÁS: a HATÁR napjának árfolyamán származtat újra, késői futás mellett is', function () {
    [$v1, $plan] = fxbill_version($this, 3_000);
    [$v2] = fxbill_version($this, 6_000, $plan);
    fxbill_rate('400.00', '2026-03-01');
    $this->settings->setFxFallbackEnabled(true);
    $subscription = fxbill_subscribe($this, $v1);

    $this->subscriptions->scheduleChange($subscription, $v2);

    $atBoundary = fxbill_rate('500.00', '2026-04-01');
    fxbill_rate('800.00', '2026-04-03');

    // The sweep is two days late; the boundary's quotation is the one that applies.
    Carbon::setTestNow(Carbon::parse('2026-04-03T09:00:00', 'Europe/Budapest'));
    expect($this->subscriptions->applyDueSchedules())->toBe(1);

    $phases = fxbill_phases($subscription);

    // 6 000 Ft / 500 = 12.00 EUR — not 7.50 (the sweep day's 800).
    expect((int) $phases[1]->price_amount_minor)->toBe(1_200)
        ->and(json_decode((string) $phases[1]->price_fx_rate_ids, true))->toBe([$atBoundary])
        ->and((string) $phases[1]->price_fx_quote_date)->toStartWith('2026-04-01');
});

it('a lemondási oldal záró díja FX-származtatott fázison is feloldódik, kikapcsolt kapcsolóval', function () {
    [$version] = fxbill_version($this, 3_000);
    fxbill_rate('400.00', '2026-03-01');
    $this->settings->setFxFallbackEnabled(true);
    $subscription = fxbill_subscribe($this, $version);
    $this->settings->setFxFallbackEnabled(false);

    $issued = app(CancellationFlow::class)
        ->openSession($subscription, null, null, hash('sha256', 'k'), hash('sha256', 'x'));
    $page = app(CancellationFlow::class)
        ->page(substr((string) $issued->url, strrpos((string) $issued->url, '/') + 1));

    expect($page)->not->toBeNull()
        ->and($page->closingCharge)->toBe(ClosingCharge::Period);
});

it('az ügyfélszámla-riport licence-sora a rögzített árat mutatja forintban — kikapcsolt kapcsolóval, mozgó árfolyammal', function () {
    [$version] = fxbill_version($this, 3_000);
    // Two days old at creation: still inside the staleness threshold.
    fxbill_rate('400.00', '2026-02-27');
    $this->settings->setFxFallbackEnabled(true);
    $customerId = fxbill_customer();
    $subscription = $this->subscriptions->create($customerId, $version, 'EUR', quantity: 4);
    $this->subscriptions->transition($subscription->id, SubscriptionState::Active, 'fizetve');
    $this->settings->setFxFallbackEnabled(false);
    fxbill_rate('800.00', '2026-03-01');

    $licences = app(CustomerAccountReport::class)->licences($customerId, Carbon::now());

    // 4 seats × 7.50 EUR = 30.00 EUR, in forint at the rate of the day (the day's own quotation).
    expect($licences)->toHaveCount(1)
        ->and($licences[0]->currency)->toBe('EUR')
        ->and($licences[0]->monthlyHuf)->toBe(24_000);
});

it('a csomagváltás előnézete: a jóváírás a RÖGZÍTETT áron, a terhelés az új verzió friss származtatásán', function () {
    [$v1, $plan] = fxbill_version($this, 3_000);
    [$v2] = fxbill_version($this, 6_000, $plan);
    fxbill_rate('400.00', '2026-03-01');
    $this->settings->setFxFallbackEnabled(true);
    $subscription = fxbill_subscribe($this, $v1);

    fxbill_rate('500.00', '2026-03-16');
    Carbon::setTestNow(Carbon::parse('2026-03-16T00:00:00', 'Europe/Budapest'));

    $planner = app(ProrationPlanner::class);
    $preview = $planner->preview($subscription, $v2);

    // 16 of 31 days left: 750 EUR-cents credited, 1 200 charged.
    expect($preview->lines)->toHaveCount(2)
        ->and($preview->lines[0]->amount->amountMinor)->toBe(-387)
        ->and($preview->lines[1]->amount->amountMinor)->toBe(619)
        ->and($preview->lines[0]->amount->currency->code)->toBe('EUR');

    // A seat-only preview works with the switch off: the pin carries it.
    $this->settings->setFxFallbackEnabled(false);
    $seats = $planner->preview($subscription, $v1, 3);

    expect($seats->lines)->not->toBe([]);
});
