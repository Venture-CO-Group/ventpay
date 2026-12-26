<?php

declare(strict_types=1);

use App\Modules\Catalog\Domain\Contracts\Catalogue;
use App\Modules\Catalog\Domain\Contracts\PriceResolver;
use App\Modules\Catalog\Domain\Pricing\PriceDefinition;
use App\Modules\Catalog\Domain\Pricing\PricingModel;
use App\Modules\Customers\Domain\Contracts\Customers;
use App\Modules\Fx\Domain\Contracts\Fx;
use App\Modules\Ledger\Domain\Contracts\Ledger;
use App\Modules\Platform\Domain\Contracts\Currencies;
use App\Modules\Platform\Domain\Contracts\TenantContext;
use App\Modules\Platform\Domain\Money\Currency;
use App\Modules\Platform\Domain\Money\Money;
use App\Modules\Platform\Domain\Tenancy\Mode;
use App\Modules\Platform\Infrastructure\Eloquent\Tenant;
use App\Modules\Reporting\Domain\Contracts\RevenueReport;
use App\Modules\Reporting\Domain\UnreportableCharge;
use App\Modules\Reporting\Infrastructure\ChargePrices;
use App\Modules\Reporting\Infrastructure\CompositeRevenueReport;
use App\Modules\Subscriptions\Domain\Contracts\SubscriptionReportQuery;
use App\Modules\Subscriptions\Domain\Contracts\Subscriptions;
use App\Modules\Subscriptions\Domain\SubscriptionState;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Tests\Concerns\RefreshesSchema;

uses(RefreshesSchema::class);

/**
 * Specifikáció 20.1: MRR, ARR, churn.
 *
 * A futási ütem az a szám, amit a tulajdonos naponta megnéz, és amire
 * döntéseket hoz. Ezért a legfontosabb tulajdonsága nem a pontossága, hanem
 * hogy MEG VAN MONDVA, miből áll: melyik állapot számít bevételnek, melyik
 * periódus hogyan lesz havivá, és milyen árfolyamon lett forint.
 */
beforeEach(function () {
    Queue::fake();
    Carbon::setTestNow(Carbon::parse('2026-05-04T10:00:00+02:00'));

    $this->context = app(TenantContext::class);
    $this->tenant = Tenant::create(['slug' => 'alpha', 'name' => 'Alpha', 'timezone' => 'Europe/Budapest']);
    $this->context->bind($this->tenant->id, Mode::Test);

    $this->huf = new Currency('HUF', 0);
    $this->catalogue = app(Catalogue::class);
    $this->subscriptions = app(Subscriptions::class);
    $this->customer = app(Customers::class)->create('Teszt Kft.')->id;
    $this->report = app(RevenueReport::class);
});

afterEach(fn () => Carbon::setTestNow());

function reporting_plan(string $key, Money $amount, string $interval = 'month', int $count = 1): string
{
    $plan = test()->catalogue->createPlan('ventstudio', $key, ucfirst($key));
    $version = test()->catalogue->draftVersion($plan->id);
    test()->catalogue->addPrice($version->id, $amount->currency, $interval, PricingModel::Flat, $amount, intervalCount: $count);
    test()->catalogue->publish($version->id);

    return $version->id;
}

function reporting_subscribe(
    string $versionId,
    SubscriptionState $state,
    string $currency = 'HUF',
    string $interval = 'month',
    int $count = 1,
): string {
    $subscription = test()->subscriptions->create(
        customerId: test()->customer,
        planVersionId: $versionId,
        currency: $currency,
        interval: $interval,
        intervalCount: $count,
    );

    if ($state !== SubscriptionState::Incomplete) {
        test()->subscriptions->transition($subscription->id, SubscriptionState::Active, 'teszt');
    }

    if ($state !== SubscriptionState::Active && $state !== SubscriptionState::Incomplete) {
        test()->subscriptions->transition($subscription->id, $state, 'teszt');
    }

    return $subscription->id;
}

it('az AKTÍV előfizetés havi díja a futási ütem', function () {
    $version = reporting_plan('pro', Money::of(11_900, $this->huf));
    reporting_subscribe($version, SubscriptionState::Active);

    $snapshot = $this->report->asOf(Carbon::now());

    expect($snapshot->monthlyIn('HUF')->amountMinor)->toBe(11_900)
        ->and($snapshot->annualIn('HUF')->amountMinor)->toBe(142_800);
});

it('a PRÓBAIDŐS előfizetés NEM bevétel', function () {
    // A futási ütem hazudásának legelterjedtebb módja. A próbaidő azért
    // próbaidő, mert nem számláz — és ugyanaz a szabály zárja ki innen, ami a
    // számlázási futásból: `hasDocumentForPeriod()`. Nem egy második döntés.
    $version = reporting_plan('pro', Money::of(11_900, $this->huf));

    $subscription = $this->subscriptions->create(
        customerId: $this->customer,
        planVersionId: $version,
        currency: 'HUF',
        trialDays: 14,
    );

    expect($this->subscriptions->find($subscription->id)->state)->toBe(SubscriptionState::Trialing);

    $snapshot = $this->report->asOf(Carbon::now());

    expect($snapshot->monthlyIn('HUF')->isZero())->toBeTrue()
        ->and($snapshot->trialing)->toBe(1);
});

it('a LEMONDOTT előfizetés kiesik az ütemből', function () {
    $version = reporting_plan('pro', Money::of(11_900, $this->huf));
    $id = reporting_subscribe($version, SubscriptionState::Active);

    expect($this->report->asOf(Carbon::now())->monthlyIn('HUF')->amountMinor)->toBe(11_900);

    $this->subscriptions->cancel($id, immediately: true, reason: 'a vevő kérte');

    expect($this->report->asOf(Carbon::now())->monthlyIn('HUF')->isZero())->toBeTrue();
});

it('a FIZETÉSSEL KÉSŐ előfizetés benne van, de KÜLÖN is meg van mondva', function () {
    // A past_due még a miénk: a dunning dolgozik rajta, és a periódusra van
    // bizonylata. De egy futási ütem, ami nem mondja meg, mennyi belőle
    // veszélyben van, optimista számot mutat döntéshez.
    $version = reporting_plan('pro', Money::of(10_000, $this->huf));
    $id = reporting_subscribe($version, SubscriptionState::Active);
    $this->subscriptions->transition($id, SubscriptionState::PastDue, 'sikertelen fizetés');

    $snapshot = $this->report->asOf(Carbon::now());

    expect($snapshot->monthlyIn('HUF')->amountMinor)->toBe(10_000)
        ->and($snapshot->atRiskIn('HUF')->amountMinor)->toBe(10_000);
});

it('az IDŐSZAK VÉGÉN lemondó előfizetés még fizet, de már távozik', function () {
    $version = reporting_plan('pro', Money::of(10_000, $this->huf));
    $id = reporting_subscribe($version, SubscriptionState::Active);

    $this->subscriptions->cancel($id, immediately: false, reason: 'nem újít');

    $snapshot = $this->report->asOf(Carbon::now());

    expect($snapshot->monthlyIn('HUF')->amountMinor)->toBe(10_000)
        ->and($snapshot->endingIn('HUF')->amountMinor)->toBe(10_000);
});

it('az ÉVES előfizetés tizenkettede számít, és a maradék nem vész el', function () {
    $version = reporting_plan('eves', Money::of(100_000, $this->huf), 'year');

    foreach (range(1, 3) as $i) {
        reporting_subscribe($version, SubscriptionState::Active, interval: 'year');
    }

    // 3 × 100 000 / 12 = 25 000 pontosan. Előfizetésenként kerekítve 24 999.
    expect($this->report->asOf(Carbon::now())->monthlyIn('HUF')->amountMinor)->toBe(25_000);
});

it('a MENNYISÉG szorozza a díjat', function () {
    $version = reporting_plan('seat', Money::of(2_000, $this->huf));
    $id = reporting_subscribe($version, SubscriptionState::Active);

    DB::table('subscription_items')->where('subscription_id', $id)->update(['quantity' => 7]);

    expect($this->report->asOf(Carbon::now())->monthlyIn('HUF')->amountMinor)->toBe(14_000);
});

it('a HASZNÁLATALAPÚ ár NEM megy bele az ütembe, de meg van számolva', function () {
    // Egy mért ár havi összege a hónap végéig nem ismert. Nullaként beszámítva
    // az ütem csendben alábecsül; kitalált számmal még rosszabb.
    $plan = $this->catalogue->createPlan('ventstudio', 'metered', 'Metered');
    $version = $this->catalogue->draftVersion($plan->id);
    $this->catalogue->addPrice(
        $version->id,
        $this->huf,
        'month',
        PricingModel::Metered,
        definition: PriceDefinition::metered(Money::of(5, $this->huf), 'api_calls'),
    );
    $this->catalogue->publish($version->id);

    reporting_subscribe($version->id, SubscriptionState::Active);

    $snapshot = $this->report->asOf(Carbon::now());

    expect($snapshot->monthlyIn('HUF')->isZero())->toBeTrue()
        ->and($snapshot->usageBased)->toBe(1);
});

it('a devizás ütem forintra jön, és MEGMONDJA, milyen árfolyamon', function () {
    // Egy forintban közölt szám, ami nem mondja meg az árfolyamot, egy hónap
    // múlva megmagyarázhatatlan: a bevétel nem változott, a szám mégis.
    config()->set('ventpay.fx.provider', 'mnb');
    config()->set('ventpay.live.fx', true);

    $eur = new Currency('EUR', 2);
    $version = reporting_plan('eu', Money::of(2_500, $eur), 'month');
    reporting_subscribe($version, SubscriptionState::Active, 'EUR');

    DB::table('fx_rates')->insert([
        'id' => (string) Str::uuid(),
        'currency' => 'EUR',
        'unit' => 1,
        'rate' => '400.00000000',
        'quote_date' => '2026-05-04',
        'source' => 'mnb',
        'fetched_at' => Carbon::now(),
        'created_at' => Carbon::now(),
        'updated_at' => Carbon::now(),
    ]);

    $snapshot = app(RevenueReport::class)->asOf(Carbon::now());

    expect($snapshot->monthlyIn('EUR')->amountMinor)->toBe(2_500)
        // 25,00 EUR × 400 = 10 000 HUF
        ->and($snapshot->monthlyInHuf()->amountMinor)->toBe(10_000)
        ->and($snapshot->fxRateIds)->not->toBeEmpty()
        ->and($snapshot->fxQuoteDate)->toBe('2026-05-04');
});

it('a VÁLTHATATLAN deviza nem tűnik el csendben a forintos összegből', function () {
    // Jegyzés nélkül a devizás ütem nem hozható forintra. Kihagyva a HUF-os
    // szám csendben kisebb lenne a valóságnál, és senki nem tudná meg — ezért
    // a riport megnevezi, mi maradt ki.
    $eur = new Currency('EUR', 2);
    $version = reporting_plan('eu', Money::of(2_500, $eur), 'month');
    reporting_subscribe($version, SubscriptionState::Active, 'EUR');

    $snapshot = $this->report->asOf(Carbon::now());

    expect($snapshot->monthlyIn('EUR')->amountMinor)->toBe(2_500)
        ->and($snapshot->monthlyInHuf()->isZero())->toBeTrue()
        ->and($snapshot->unconvertible)->toBe(['EUR']);
});

it('MÁSIK bérlő előfizetése nem számít bele', function () {
    $version = reporting_plan('pro', Money::of(10_000, $this->huf));
    reporting_subscribe($version, SubscriptionState::Active);

    $beta = Tenant::create(['slug' => 'beta', 'name' => 'Beta', 'timezone' => 'UTC']);

    expect(app(TenantContext::class)->runFor($beta->id, fn (): int => $this->report->asOf(Carbon::now())->monthlyIn('HUF')->amountMinor, Mode::Test))
        ->toBe(0);
});

it('a riportban nem szereplő deviza NULLA, a saját kitevőjével', function () {
    // Egy nulla is hordoz kitevőt: a `0` forintban és a `0.00` euróban ugyanaz
    // a mennyiség és más sztring, az olvasó pedig azt formázza, amit kap.
    $version = reporting_plan('pro', Money::of(10_000, $this->huf));
    reporting_subscribe($version, SubscriptionState::Active);

    $snapshot = $this->report->asOf(Carbon::now());

    expect($snapshot->monthlyIn('EUR')->isZero())->toBeTrue()
        ->and($snapshot->monthlyIn('EUR')->currency->exponent)->toBe(2)
        ->and($snapshot->annualIn('EUR')->isZero())->toBeTrue()
        ->and($snapshot->atRiskIn('HUF')->currency->exponent)->toBe(0);
});

it('a FEL NEM OLDHATÓ ár nem tűnik el csendben az ütemből', function () {
    // Ugyanaz a szabály, mint a válthatatlan devizánál: ami kimarad, azt
    // MEGNEVEZZÜK. Egy elejtett terhelés az ütemet csendben kisebbé teszi, és
    // a kisebb szám az, amire valaki tervez.
    //
    // A séma ezt ma nem engedi előállni — idegen kulcs köti a tételt az árhoz,
    // és publikált verzió ára nem írható át. Az ág ezért VÉDEKEZŐ, és varraton
    // át mérjük: az adat elrontása helyett a katalógus ad vissza üreset.
    $version = reporting_plan('pro', Money::of(10_000, $this->huf));
    reporting_subscribe($version, SubscriptionState::Active);

    $catalogue = Mockery::mock(Catalogue::class);
    $catalogue->shouldReceive('pricesByIds')->andReturn([]);

    $report = new CompositeRevenueReport(
        app(SubscriptionReportQuery::class),
        new ChargePrices($catalogue, app(PriceResolver::class), app(Currencies::class)),
        app(Currencies::class),
        app(Fx::class),
        app(Ledger::class),
    );

    $snapshot = $report->asOf(Carbon::now());

    expect($snapshot->monthlyIn('HUF')->isZero())->toBeTrue()
        ->and($snapshot->unpriced)->toBe(1)
        ->and($snapshot->usageBased)->toBe(0);
});

it('a saját TÁBLÁNKBÓL jövő hibás periódus nem a hívó hibája', function () {
    // Egy ismeretlen `billing_interval` a mi adatunk, nem a kérésé. 400
    // „invalid-request"-ként a hívó a saját paramétereit keresné, amikkel
    // semmi baj.
    $version = reporting_plan('pro', Money::of(10_000, $this->huf));
    $id = reporting_subscribe($version, SubscriptionState::Active);

    DB::table('subscriptions')->where('id', $id)->update(['billing_interval' => 'biweek']);

    expect(fn () => $this->report->asOf(Carbon::now()))->toThrow(UnreportableCharge::class);
});

it('a NULLA periódus-szorzó a MÁSIK oszlopot nevezi meg', function () {
    // Hibás `interval_count`-ot „rossz periódus"-ként jelenteni azt jelentené,
    // hogy az olvasó a `month` értékű oszlopot bámulja, amivel semmi baj.
    $version = reporting_plan('pro', Money::of(10_000, $this->huf));
    $id = reporting_subscribe($version, SubscriptionState::Active);

    DB::table('subscriptions')->where('id', $id)->update(['interval_count' => 0]);

    expect(fn () => $this->report->asOf(Carbon::now()))
        ->toThrow(UnreportableCharge::class, 'repeats its billing interval 0 times');
});

it('EZER terhelésen is végigmegy, pufferenként', function () {
    // A terhelések folyamként érkeznek, és pufferenként oldódnak fel árra. Ez
    // a teszt azt méri, hogy a puffer határa nem veszít el és nem duplikál
    // tételt — ötszázas pufferből ezer terhelés kettőnél többet érint.
    $version = reporting_plan('pro', Money::of(100, $this->huf));

    reporting_subscribe($version, SubscriptionState::Active);

    foreach (range(1, 1_099) as $i) {
        $extra = $this->subscriptions->create(
            customerId: $this->customer,
            planVersionId: $version,
            currency: 'HUF',
        );

        $this->subscriptions->transition($extra->id, SubscriptionState::Active, 'teszt');
    }

    expect($this->report->asOf(Carbon::now())->monthlyIn('HUF')->amountMinor)->toBe(110_000);
})->group('slow');
