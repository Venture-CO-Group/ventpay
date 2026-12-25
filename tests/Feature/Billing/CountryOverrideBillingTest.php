<?php

declare(strict_types=1);

use App\Modules\Billing\Domain\Contracts\BillingRun;
use App\Modules\Billing\Domain\Contracts\ProrationPlanner;
use App\Modules\Catalog\Domain\Contracts\Catalogue;
use App\Modules\Catalog\Domain\Contracts\PriceOverrides;
use App\Modules\Catalog\Domain\Pricing\PricingModel;
use App\Modules\Customers\Domain\Contracts\Customers;
use App\Modules\Payments\Domain\Contracts\Payments;
use App\Modules\Platform\Domain\Contracts\TenantContext;
use App\Modules\Platform\Domain\Money\Currency;
use App\Modules\Platform\Domain\Money\Money;
use App\Modules\Platform\Domain\Tenancy\Mode;
use App\Modules\Platform\Infrastructure\Eloquent\Tenant;
use App\Modules\Subscriptions\Domain\ChangeReason;
use App\Modules\Subscriptions\Domain\Contracts\Subscriptions;
use App\Modules\Subscriptions\Domain\SubscriptionState;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Concerns\LoadsTaxRates;
use Tests\Concerns\RefreshesSchema;

uses(RefreshesSchema::class, LoadsTaxRates::class);

/**
 * M7.3 (ADR 0008 5., 6., 7.): the override reaches the invoice, and the
 * preview and the invoice agree about it — they are ONE calculator.
 *
 * The country a subscription's price was resolved for is PINNED on the phase
 * when the phase opens (creation, plan change, scheduled change). A plain
 * renewal, a seat change, or the customer's evidence moving never re-prices.
 */
beforeEach(function () {
    config(['ventpay.billing.timing' => 'arrears']);

    $this->context = app(TenantContext::class);
    $this->catalogue = app(Catalogue::class);
    $this->overrides = app(PriceOverrides::class);
    $this->subscriptions = app(Subscriptions::class);
    $this->customers = app(Customers::class);
    $this->run = app(BillingRun::class);
    $this->planner = app(ProrationPlanner::class);

    $this->tenant = Tenant::create(['slug' => 'alpha', 'name' => 'Alpha Kft.', 'timezone' => 'Europe/Budapest']);
    $this->context->bind($this->tenant->id, Mode::Test);

    $this->eur = new Currency('EUR', 2);
    $this->huf = new Currency('HUF', 0);
    $this->loadTaxRate('DE', 'standard', 1900);
    $this->loadTaxRate('AT', 'standard', 2000);
    $this->loadTaxRate('HU', 'standard', 2700);

    Carbon::setTestNow(Carbon::parse('2026-03-01T00:00:00', 'Europe/Budapest'));
});

afterEach(fn () => Carbon::setTestNow());

/**
 * One published version: a per-unit price in the currency, with an override per country.
 *
 * @param  array<string, int>  $overrides  country => amount_minor
 */
function override_version(object $test, Currency $currency, int $base, array $overrides, ?string $planId = null): array
{
    $planId ??= $test->catalogue->createPlan('ventstudio', 'p'.Str::lower(Str::random(6)), 'Plan')->id;
    $version = $test->catalogue->draftVersion($planId);
    $price = $test->catalogue->addPrice($version->id, $currency, 'month', PricingModel::PerUnit, Money::of($base, $currency));

    foreach ($overrides as $country => $amount) {
        $test->overrides->set($price->id, $country, Money::of($amount, $currency));
    }

    $test->catalogue->publish($version->id);

    return [$version->id, $planId];
}

/**
 * A customer the tax engine and the price resolver both place in `$country`:
 * the billing address, the card's country and the mandate's country agree.
 */
function located_customer(string $country, string $currency = 'EUR', ?string $name = null): string
{
    $customers = app(Customers::class);
    $id = $customers->create($name ?? 'Vevő '.Str::random(6))->id;
    $address = $customers->setBillingAddress($id, $country, '10115', 'Stadt', 'Straße 1');
    $customers->setBillingProfile($id, $currency, $address, null);

    $payments = app(Payments::class);
    $method = $payments->storePaymentMethod($id, 'pm_'.Str::random(10), 'visa', '4242', $country);
    $payments->acceptMandate($method->id, 'v1', 'I agree.', $country);

    return $id;
}

/** A customer with only a billing address — one piece of evidence, not two. */
function address_only_customer(string $country, string $currency = 'EUR'): string
{
    $customers = app(Customers::class);
    $id = $customers->create('Egy bizonyíték '.Str::random(6))->id;
    $address = $customers->setBillingAddress($id, $country, '10115', 'Stadt', 'Straße 1');
    $customers->setBillingProfile($id, $currency, $address, null);

    return $id;
}

function override_subscribe(object $test, string $customerId, string $version, string $currency = 'EUR', int $quantity = 1): string
{
    $subscription = $test->subscriptions->create($customerId, $version, $currency, quantity: $quantity);
    $test->subscriptions->transition($subscription->id, SubscriptionState::Active, 'fizetve');

    return $subscription->id;
}

function override_sweep(string $moment): int
{
    Carbon::setTestNow(Carbon::parse($moment, 'Europe/Budapest'));

    return app(BillingRun::class)->execute(Carbon::now());
}

function override_document(string $subscriptionId, int $nth = 0): object
{
    return DB::table('billing_documents')->where('subscription_id', $subscriptionId)->orderBy('period_start')->get()->all()[$nth];
}

function override_pin(string $subscriptionId): ?string
{
    $pin = DB::table('subscription_phases')->where('subscription_id', $subscriptionId)->orderBy('ordinal', 'desc')->value('price_country');

    return $pin === null ? null : (string) $pin;
}

it('a megerősített ország felülírt ára kerül a számlára, az adó a felülírt nettón számolódik', function () {
    [$version] = override_version($this, $this->eur, 3_000, ['DE' => 2_500]);
    $subscription = override_subscribe($this, located_customer('DE'), $version, quantity: 4);

    override_sweep('2026-04-01T00:05:00');

    $document = override_document($subscription);

    expect(override_pin($subscription))->toBe('DE')
        ->and((int) $document->subtotal_minor)->toBe(10_000)
        ->and((int) $document->tax_minor)->toBe(1_900)
        ->and((int) $document->total_minor)->toBe(11_900)
        ->and(DB::table('billing_document_lines')->where('billing_document_id', $document->id)->value('unit_amount_minor'))->toBe(2_500);
});

it('előre számlázásnál is a felülírt ár — ugyanaz az eredmény, mint utólag', function () {
    config(['ventpay.billing.timing' => 'advance']);

    [$version] = override_version($this, $this->eur, 3_000, ['DE' => 2_500]);
    $subscription = override_subscribe($this, located_customer('DE'), $version, quantity: 4);

    override_sweep('2026-03-01T00:05:00');

    expect((int) override_document($subscription)->subtotal_minor)->toBe(10_000);
});

it('egyetlen bizonyíték — csak a cím — nem hoz felülírást: a deviza ára, nincs rögzített ország', function () {
    [$version] = override_version($this, $this->eur, 3_000, ['DE' => 2_500]);
    $subscription = override_subscribe($this, address_only_customer('DE'), $version);

    override_sweep('2026-04-01T00:05:00');

    expect(override_pin($subscription))->toBeNull()
        ->and((int) override_document($subscription)->subtotal_minor)->toBe(3_000);
});

it('olyan ország, amelyre nincs felülírás, a deviza árát kapja — a rögzítés az országot tárolja', function () {
    [$version] = override_version($this, $this->eur, 3_000, ['AT' => 2_800]);
    $subscription = override_subscribe($this, located_customer('DE'), $version);

    override_sweep('2026-04-01T00:05:00');

    expect(override_pin($subscription))->toBe('DE')
        ->and((int) override_document($subscription)->subtotal_minor)->toBe(3_000);
});

it('a futó előfizetés ára a megújításig nem változik: ország-bizonyíték mozgása, megújítás és létszámváltás nem áraz újra', function () {
    [$version] = override_version($this, $this->eur, 3_000, ['DE' => 2_500]);
    $customer = located_customer('DE');
    $subscription = override_subscribe($this, $customer, $version, quantity: 2);

    override_sweep('2026-04-01T00:05:00');

    // The customer's evidence now contradicts itself (the address moved to AT,
    // the card and the mandate stay DE): there is no confirmed country at all.
    $address = $this->customers->setBillingAddress($customer, 'AT', '1010', 'Wien', 'Ring 1');
    $this->customers->setBillingProfile($customer, 'EUR', $address, null);

    // A seat change is not a renewal: the phase it opens inherits the pin.
    Carbon::setTestNow(Carbon::parse('2026-04-10T00:00:00', 'Europe/Budapest'));
    $this->subscriptions->changeNow($subscription, $version, ChangeReason::CustomerRequest, quantity: 3);

    expect(override_pin($subscription))->toBe('DE');

    override_sweep('2026-05-01T00:05:00');

    $april = override_document($subscription, 1);
    $lines = DB::table('billing_document_lines')->where('billing_document_id', $april->id)->orderBy('line_number')
        ->get(['kind', 'unit_amount_minor', 'amount_minor'])->map(fn ($l): array => [$l->kind, (int) $l->unit_amount_minor, (int) $l->amount_minor])->all();

    // March: 2 seats at the DE price. April: the same 2 seats, and the seat change
    // (2 → 3 on the 10th, 21 of 30 days left) credited and debited at the DE price —
    // never at the list price of 30.00, whatever the evidence says by then.
    expect((int) override_document($subscription, 0)->subtotal_minor)->toBe(5_000)
        ->and($lines)->toBe([['subscription', 2_500, 5_000], ['proration_credit', -3_500, -3_500], ['proration_debit', 5_250, 5_250]]);
});

it('csomagváltásnál az új fázis az AKKORI megerősített országot rögzíti újra', function () {
    [$v1, $plan] = override_version($this, $this->eur, 3_000, ['DE' => 2_500]);
    [$v2] = override_version($this, $this->eur, 6_000, ['DE' => 5_000], $plan);

    $deCustomer = located_customer('DE');
    $subscription = override_subscribe($this, $deCustomer, $v1);

    Carbon::setTestNow(Carbon::parse('2026-03-16T00:00:00', 'Europe/Budapest'));
    $this->subscriptions->changeNow($subscription, $v2, ChangeReason::CustomerRequest);

    expect(override_pin($subscription))->toBe('DE');

    // Another customer, who had no confirmed country when they bought and has
    // one when they upgrade: the NEW phase carries it, the old one does not.
    $late = address_only_customer('DE');
    $lateSubscription = override_subscribe($this, $late, $v1);
    expect(override_pin($lateSubscription))->toBeNull();

    $payments = app(Payments::class);
    $method = $payments->storePaymentMethod($late, 'pm_'.Str::random(10), 'visa', '4242', 'DE');
    $payments->acceptMandate($method->id, 'v1', 'I agree.', 'DE');

    Carbon::setTestNow(Carbon::parse('2026-03-20T00:00:00', 'Europe/Budapest'));
    $this->subscriptions->changeNow($lateSubscription, $v2, ChangeReason::CustomerRequest);

    $phases = DB::table('subscription_phases')->where('subscription_id', $lateSubscription)->orderBy('ordinal')->pluck('price_country')->all();

    expect($phases)->toBe([null, 'DE']);
});

it('az arányosítás a fázisok SAJÁT országával számol: a jóváírás az ország régi, a terhelés az új ára', function () {
    [$v1, $plan] = override_version($this, $this->eur, 3_100, ['DE' => 3_000]);
    [$v2] = override_version($this, $this->eur, 6_200, ['DE' => 6_000], $plan);
    $subscription = override_subscribe($this, located_customer('DE'), $v1);

    Carbon::setTestNow(Carbon::parse('2026-03-17T00:00:00', 'Europe/Budapest'));
    $this->subscriptions->changeNow($subscription, $v2, ChangeReason::CustomerRequest);

    override_sweep('2026-04-01T00:05:00');

    $lines = DB::table('billing_document_lines')->where('billing_document_id', override_document($subscription)->id)
        ->orderBy('line_number')->get(['kind', 'amount_minor'])->map(fn ($l): array => [$l->kind, (int) $l->amount_minor])->all();

    // 15 of 31 days remain (March 17 → April 1): credit 15/31 of 30.00 = 14.52, charge 15/31 of 60.00 = 29.03.
    expect($lines)->toBe([['subscription', 3_000], ['proration_credit', -1_452], ['proration_debit', 2_903]]);
});

it('property: az előnézet és a számlázás ugyanazt adja a felülírt országra — EUR és HUF, véletlen ár, felülírás, mennyiség', function () {
    mt_srand(20261225);
    $cases = [];

    foreach ([[$this->eur, 'EUR'], [$this->huf, 'HUF']] as [$currency, $code]) {
        for ($i = 0; $i < 8; $i++) {
            $base = mt_rand(100, 900_000);
            $override = mt_rand(0, $base * 2);
            $quantity = mt_rand(1, 40);

            [$version] = override_version($this, $currency, $base, ['DE' => $override]);
            $cases[] = [override_subscribe($this, located_customer('DE', $code), $version, $code, $quantity), $override * $quantity];
        }
    }

    Carbon::setTestNow(Carbon::parse('2026-03-20T00:00:00', 'Europe/Budapest'));

    $figures = fn ($subtotal, $tax, $total, array $lines): array => compact('subtotal', 'tax', 'total', 'lines');
    $previews = [];

    foreach ($cases as [$subscription]) {
        $preview = $this->run->previewNext($subscription);
        expect($preview)->not->toBeNull();
        $previews[$subscription] = $figures(
            $preview->subtotal->amountMinor,
            $preview->tax->amountMinor,
            $preview->total->amountMinor,
            array_map(fn ($line): array => [$line->kind->value, $line->amount->amountMinor], $preview->lines),
        );
    }

    expect(DB::table('billing_documents')->count())->toBe(0);

    override_sweep('2026-04-01T00:05:00');

    foreach ($cases as [$subscription, $expectedNet]) {
        $document = override_document($subscription);
        $billed = $figures(
            (int) $document->subtotal_minor,
            (int) $document->tax_minor,
            (int) $document->total_minor,
            DB::table('billing_document_lines')->where('billing_document_id', $document->id)->orderBy('line_number')->get()
                ->map(fn ($line): array => [$line->kind, (int) $line->amount_minor])->all(),
        );

        // The preview IS the invoice, and both are the override's amount times the seats.
        expect($billed)->toBe($previews[$subscription])
            ->and($billed['subtotal'])->toBe($expectedNet);
    }
});

it('property: a csomagváltás előnézete és a végrehajtott váltás ugyanazt adja a felülírt országra', function () {
    mt_srand(20261226);

    for ($i = 0; $i < 6; $i++) {
        $baseOld = mt_rand(1_000, 90_000);
        $baseNew = mt_rand(1_000, 90_000);
        $overrideOld = mt_rand(500, $baseOld);
        $overrideNew = mt_rand(500, $baseNew);

        [$v1, $plan] = override_version($this, $this->huf, $baseOld, ['DE' => $overrideOld]);
        [$v2] = override_version($this, $this->huf, $baseNew, ['DE' => $overrideNew], $plan);

        Carbon::setTestNow(Carbon::parse('2026-03-01T00:00:00', 'Europe/Budapest'));
        $subscription = override_subscribe($this, located_customer('DE', 'HUF'), $v1, 'HUF', mt_rand(1, 9));

        $quantity = mt_rand(1, 9);
        $subscription = override_subscribe($this, located_customer('DE', 'HUF'), $v1, 'HUF', $quantity);

        // On a day boundary, so the days left are a whole number: March has 31 days.
        $day = mt_rand(2, 9);
        Carbon::setTestNow(Carbon::parse(sprintf('2026-03-%02dT00:00:00', $day), 'Europe/Budapest'));
        $preview = $this->planner->preview($subscription, $v2);
        $this->subscriptions->changeNow($subscription, $v2, ChangeReason::CustomerRequest);
        $applied = $this->planner->forRecordedChange($subscription);

        $amounts = fn ($result): array => array_map(fn ($l): int => $l->amount->amountMinor, $result->lines);

        // Worked out from the OVERRIDES, independently of the calculator: the credit is the old
        // override's seats and the charge the new one's, each cut to the 32 - $day days left, half up.
        $left = 32 - $day;
        $share = fn (int $whole): int => intdiv(2 * $whole * $left + 31, 62);
        $expected = [-$share($overrideOld * $quantity), $share($overrideNew * $quantity)];

        // Equality alone would pass if both sides priced the list price; the expected amounts cannot.
        expect($amounts($preview))->toBe($expected)
            ->and($amounts($applied))->toBe($expected);
    }
});

it('ütemezett váltás a periódushatáron az akkori országot rögzíti', function () {
    [$v1, $plan] = override_version($this, $this->eur, 3_000, ['DE' => 2_500]);
    [$v2] = override_version($this, $this->eur, 6_000, ['DE' => 5_000], $plan);

    $subscription = override_subscribe($this, located_customer('DE'), $v1);
    $this->subscriptions->scheduleChange($subscription, $v2);

    Carbon::setTestNow(Carbon::parse('2026-04-01T00:05:00', 'Europe/Budapest'));
    $this->subscriptions->applyDueSchedules();

    expect(override_pin($subscription))->toBe('DE');

    override_sweep('2026-04-01T00:05:00');
    override_sweep('2026-05-01T00:05:00');

    // March was sold at the old plan's DE price, April is the new plan's.
    expect((int) override_document($subscription, 0)->subtotal_minor)->toBe(2_500)
        ->and((int) override_document($subscription, 1)->subtotal_minor)->toBe(5_000);
});
