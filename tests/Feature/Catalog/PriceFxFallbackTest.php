<?php

declare(strict_types=1);

use App\Modules\Catalog\Domain\Contracts\Catalogue;
use App\Modules\Catalog\Domain\Contracts\PriceResolver;
use App\Modules\Catalog\Domain\FxPricePin;
use App\Modules\Catalog\Domain\PriceNotAvailable;
use App\Modules\Catalog\Domain\PriceSource;
use App\Modules\Catalog\Domain\Pricing\PriceDefinition;
use App\Modules\Catalog\Domain\Pricing\PricingModel;
use App\Modules\Catalog\Domain\Pricing\Tier;
use App\Modules\Platform\Domain\Contracts\TenantContext;
use App\Modules\Platform\Domain\Contracts\TenantSettings;
use App\Modules\Platform\Domain\Money\Currency;
use App\Modules\Platform\Domain\Money\Money;
use App\Modules\Platform\Domain\Tenancy\Mode;
use App\Modules\Platform\Infrastructure\Eloquent\Tenant;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Concerns\RefreshesSchema;

uses(RefreshesSchema::class);

/**
 * HUMAN-QUEUE #178 (e), owner decision 2026-12-26: the price resolution's third
 * step — an MNB-derived price, switchable PER TENANT (`fx_fallback_enabled`,
 * default off), taken only when there is no price in the requested currency.
 */
beforeEach(function () {
    config()->set('ventpay.fx.provider', 'mnb');
    config()->set('ventpay.live.fx', true);

    $this->context = app(TenantContext::class);
    $this->tenant = Tenant::create(['slug' => 'alpha', 'name' => 'Alpha Kft.', 'timezone' => 'Europe/Budapest', 'default_currency' => 'HUF']);
    $this->context->bind($this->tenant->id, Mode::Test);

    Carbon::setTestNow(Carbon::parse('2026-03-16T09:00:00Z'));

    $this->catalogue = app(Catalogue::class);
    $this->resolver = app(PriceResolver::class);
    $this->settings = app(TenantSettings::class);

    $this->huf = new Currency('HUF', 0);
    $this->eur = new Currency('EUR', 2);
});

afterEach(fn () => Carbon::setTestNow());

function fxfb_rate(string $currency, string $rate, string $date = '2026-03-16'): string
{
    $id = (string) Str::uuid();

    DB::table('fx_rates')->insert([
        'id' => $id, 'currency' => $currency, 'unit' => 1, 'rate' => $rate, 'quote_date' => $date,
        'source' => 'mnb', 'fetched_at' => now(), 'created_at' => now(), 'updated_at' => now(),
    ]);

    return $id;
}

/** A published version with only a HUF (base currency) price. */
function fxfb_version(object $test, PricingModel $model = PricingModel::Flat, int $amount = 11_900): array
{
    $plan = $test->catalogue->createPlan('ventstudio', 'p'.Str::lower(Str::random(6)), 'Pro');
    $draft = $test->catalogue->draftVersion($plan->id);
    $price = $test->catalogue->addPrice($draft->id, $test->huf, 'month', $model, Money::of($amount, $test->huf));
    $test->catalogue->publish($draft->id);

    return [$draft->id, $price];
}

it('a beállítás alapból kikapcsolt, bérlőnként állítható és bérlő-szigorú', function () {
    $other = Tenant::create(['slug' => 'beta', 'name' => 'Beta', 'timezone' => 'UTC']);

    expect($this->settings->fxFallbackEnabled())->toBeFalse();

    $this->settings->setFxFallbackEnabled(true);
    expect($this->settings->fxFallbackEnabled())->toBeTrue();

    $otherSees = $this->context->runFor($other->id, fn () => app(TenantSettings::class)->fxFallbackEnabled(), Mode::Test);
    expect($otherSees)->toBeFalse();

    $this->settings->setFxFallbackEnabled(false);
    expect($this->settings->fxFallbackEnabled())->toBeFalse();
});

it('kikapcsolt bérlőn árfolyam mellett is PriceNotAvailable', function () {
    [$version] = fxfb_version($this);
    fxfb_rate('EUR', '400.00');

    expect(fn () => $this->resolver->resolve($version, 'EUR', 'month'))->toThrow(PriceNotAvailable::class);
});

it('bekapcsolva és árfolyammal: FxDerived, egyszer kerekítve, az árfolyam hivatkozásával', function () {
    [$version, $base] = fxfb_version($this, PricingModel::Flat, 11_900);
    $rateId = fxfb_rate('EUR', '400.00');
    $this->settings->setFxFallbackEnabled(true);

    $resolved = $this->resolver->resolve($version, 'EUR', 'month');

    expect($resolved->source)->toBe(PriceSource::FxDerived)
        // 11 900 Ft / 400 = 29.75 EUR
        ->and($resolved->price->amount?->amountMinor)->toBe(2_975)
        ->and($resolved->price->amount?->currency->code)->toBe('EUR')
        ->and($resolved->price->currency)->toBe('EUR')
        ->and($resolved->price->definition->amount?->currency->code)->toBe('EUR')
        ->and($resolved->price->definition->model)->toBe(PricingModel::Flat)
        // The item points at the base price: no EUR price row exists.
        ->and($resolved->price->id)->toBe($base->id)
        ->and($resolved->fxPin)->toBeInstanceOf(FxPricePin::class)
        ->and($resolved->fxPin->amountMinor)->toBe(2_975)
        ->and($resolved->fxPin->rateIds)->toBe([$rateId])
        ->and($resolved->fxPin->quoteDate)->toBe('2026-03-16')
        ->and($resolved->overrideId)->toBeNull();
});

it('a kerekítés fél felfelé, a nullától elfelé — pontosan egyszer', function () {
    [$version] = fxfb_version($this, PricingModel::PerUnit, 1_010);
    fxfb_rate('EUR', '400.00');
    $this->settings->setFxFallbackEnabled(true);

    // 1 010 / 400 = 2.525 EUR = 252.5 minor: the tie goes up.
    expect($this->resolver->resolve($version, 'EUR', 'month')->price->amount?->amountMinor)->toBe(253);
});

it('a megadott devizában explicit ár van: nem származtat, a deviza ára érvényes', function () {
    [$version] = fxfb_version($this);
    fxfb_rate('EUR', '400.00');
    $this->settings->setFxFallbackEnabled(true);

    $plan = $this->catalogue->createPlan('ventstudio', 'q'.Str::lower(Str::random(6)), 'Q');
    $draft = $this->catalogue->draftVersion($plan->id);
    $this->catalogue->addPrice($draft->id, $this->huf, 'month', PricingModel::Flat, Money::of(11_900, $this->huf));
    $eur = $this->catalogue->addPrice($draft->id, $this->eur, 'month', PricingModel::Flat, Money::of(3_000, $this->eur));
    $this->catalogue->publish($draft->id);

    $resolved = $this->resolver->resolve($draft->id, 'EUR', 'month');

    expect($resolved->source)->toBe(PriceSource::Currency)
        ->and($resolved->price->id)->toBe($eur->id)
        ->and($resolved->price->amount?->amountMinor)->toBe(3_000)
        ->and($resolved->fxPin)->toBeNull();
});

it('az ország-felülírás a származtatott árra nem vonatkozik', function () {
    [$version] = fxfb_version($this);
    fxfb_rate('EUR', '400.00');
    $this->settings->setFxFallbackEnabled(true);

    $resolved = $this->resolver->resolve($version, 'EUR', 'month', 1, 'DE');

    expect($resolved->source)->toBe(PriceSource::FxDerived)->and($resolved->country)->toBeNull();
});

it('bekapcsolva, de árfolyam nélkül: PriceNotAvailable — nem talál ki árfolyamot', function () {
    [$version] = fxfb_version($this);
    $this->settings->setFxFallbackEnabled(true);

    expect(fn () => $this->resolver->resolve($version, 'EUR', 'month'))->toThrow(PriceNotAvailable::class);

    // Older than the staleness threshold is "no rate" too.
    fxfb_rate('EUR', '400.00', '2026-03-01');

    expect(fn () => $this->resolver->resolve($version, 'EUR', 'month'))->toThrow(PriceNotAvailable::class);
});

it('a null driver és FX_LIVE=false mellett nincs árfolyam, tehát nincs ár', function () {
    config()->set('ventpay.fx.provider', 'null');
    config()->set('ventpay.live.fx', false);

    [$version] = fxfb_version($this);
    $this->settings->setFxFallbackEnabled(true);

    expect(fn () => $this->resolver->resolve($version, 'EUR', 'month'))->toThrow(PriceNotAvailable::class);
});

it('sávos és mért árból nem származtat', function () {
    fxfb_rate('EUR', '400.00');
    $this->settings->setFxFallbackEnabled(true);

    $plan = $this->catalogue->createPlan('ventstudio', 't'.Str::lower(Str::random(6)), 'T');
    $draft = $this->catalogue->draftVersion($plan->id);
    $this->catalogue->addPrice($draft->id, $this->huf, 'month', PricingModel::TieredGraduated, definition: PriceDefinition::tiered(
        PricingModel::TieredGraduated, $this->huf, [new Tier(10, 1_000), new Tier(null, 800)],
    ));
    $this->catalogue->publish($draft->id);

    $meterPlan = $this->catalogue->createPlan('ventstudio', 'm'.Str::lower(Str::random(6)), 'M');
    $meterDraft = $this->catalogue->draftVersion($meterPlan->id);
    $this->catalogue->addPrice($meterDraft->id, $this->huf, 'month', PricingModel::Metered, definition: PriceDefinition::metered(Money::of(5, $this->huf), 'api_calls'));
    $this->catalogue->publish($meterDraft->id);

    expect(fn () => $this->resolver->resolve($draft->id, 'EUR', 'month'))->toThrow(PriceNotAvailable::class)
        ->and(fn () => $this->resolver->resolve($meterDraft->id, 'EUR', 'month'))->toThrow(PriceNotAvailable::class);
});

it('csomag-ár (package) is származtatható, a csomagmérettel', function () {
    $plan = $this->catalogue->createPlan('ventstudio', 'k'.Str::lower(Str::random(6)), 'K');
    $draft = $this->catalogue->draftVersion($plan->id);
    $this->catalogue->addPrice($draft->id, $this->huf, 'month', PricingModel::Package, definition: PriceDefinition::package(Money::of(4_000, $this->huf), 10));
    $this->catalogue->publish($draft->id);
    fxfb_rate('EUR', '400.00');
    $this->settings->setFxFallbackEnabled(true);

    $resolved = $this->resolver->resolve($draft->id, 'EUR', 'month');

    expect($resolved->price->amount?->amountMinor)->toBe(1_000)
        ->and($resolved->price->definition->packageSize)->toBe(10);
});

it('az alapdeviza maga sosem származtatott: nincs ár → PriceNotAvailable', function () {
    $plan = $this->catalogue->createPlan('ventstudio', 'z'.Str::lower(Str::random(6)), 'Z');
    $draft = $this->catalogue->draftVersion($plan->id);
    $this->catalogue->addPrice($draft->id, $this->eur, 'month', PricingModel::Flat, Money::of(3_000, $this->eur));
    $this->catalogue->publish($draft->id);
    $this->settings->setFxFallbackEnabled(true);

    // Only a EUR price exists; HUF is the tenant's base currency, so there is no base price to convert from.
    expect(fn () => $this->resolver->resolve($draft->id, 'HUF', 'month'))->toThrow(PriceNotAvailable::class)
        ->and(fn () => $this->resolver->resolve($draft->id, 'USD', 'month'))->toThrow(PriceNotAvailable::class);
});

it('a rögzített ár újrafeloldáskor nem változik, ha az árfolyam mozdul — és nem is kér árfolyamot', function () {
    [$version] = fxfb_version($this);
    $first = fxfb_rate('EUR', '400.00');
    $this->settings->setFxFallbackEnabled(true);

    $pin = $this->resolver->resolve($version, 'EUR', 'month')->fxPin;

    // The rate moves, a month passes, and the tenant even switches the fallback off.
    fxfb_rate('EUR', '500.00', '2026-03-20');
    Carbon::setTestNow(Carbon::parse('2026-04-20T09:00:00Z'));
    $this->settings->setFxFallbackEnabled(false);

    $again = $this->resolver->resolve($version, 'EUR', 'month', 1, null, $pin);

    expect($again->source)->toBe(PriceSource::FxDerived)
        ->and($again->price->amount?->amountMinor)->toBe(2_975)
        ->and($again->fxPin?->rateIds)->toBe([$first]);

    // A fresh resolution (no pin) would not have succeeded at all: disabled.
    expect(fn () => $this->resolver->resolve($version, 'EUR', 'month'))->toThrow(PriceNotAvailable::class);
});

it('új feloldás (nem rögzített) a mai árfolyamon számol', function () {
    [$version] = fxfb_version($this);
    fxfb_rate('EUR', '400.00');
    $this->settings->setFxFallbackEnabled(true);
    $before = $this->resolver->resolve($version, 'EUR', 'month')->price->amount?->amountMinor;

    $newer = fxfb_rate('EUR', '500.00', '2026-03-17');
    Carbon::setTestNow(Carbon::parse('2026-03-17T09:00:00Z'));
    $after = $this->resolver->resolve($version, 'EUR', 'month');

    expect($before)->toBe(2_975)
        ->and($after->price->amount?->amountMinor)->toBe(2_380)
        ->and($after->fxPin?->rateIds)->toBe([$newer]);
});

it('property: a származtatott összeg a pontos hányados fél-felfelé kerekítése — HUF→EUR és EUR→HUF irányban is', function () {
    mt_srand(178);
    $this->settings->setFxFallbackEnabled(true);

    $day = Carbon::parse('2026-01-01');

    for ($i = 0; $i < 60; $i++) {
        $date = $day->copy()->addDays($i)->toDateString();
        Carbon::setTestNow(Carbon::parse($date.'T09:00:00Z'));

        $rate = mt_rand(1, 9_999).'.'.str_pad((string) mt_rand(0, 9_999), 4, '0', STR_PAD_LEFT);
        $rate = $i % 7 === 0 ? '400.0000' : $rate;
        fxfb_rate('EUR', $rate, $date);

        // Direction one: the tenant sells in HUF (exponent 0) and quotes EUR (exponent 2).
        $hufAmount = mt_rand(1, 5_000_000);
        $plan = $this->catalogue->createPlan('ventstudio', 'h'.$i.Str::lower(Str::random(4)), 'H');
        $draft = $this->catalogue->draftVersion($plan->id);
        $this->catalogue->addPrice($draft->id, $this->huf, 'month', PricingModel::Flat, Money::of($hufAmount, $this->huf));
        $this->catalogue->publish($draft->id);

        $expected = fxfb_half_up(bcdiv(bcmul((string) $hufAmount, '100', 40), $rate, 40));
        $got = $this->resolver->resolve($draft->id, 'EUR', 'month')->price->amount?->amountMinor;

        expect($got)->toBe((int) $expected, "HUF {$hufAmount} @ {$rate} on {$date}");

        // Direction two: a EUR-based tenant quoting HUF.
        $eurTenant = Tenant::create(['slug' => 'eur'.$i, 'name' => 'E', 'timezone' => 'UTC', 'default_currency' => 'EUR']);
        $this->context->runFor($eurTenant->id, function () use ($i, $rate, $date): void {
            app(TenantSettings::class)->setFxFallbackEnabled(true);
            $eurAmount = mt_rand(1, 900_000);
            $catalogue = app(Catalogue::class);
            $plan = $catalogue->createPlan('ventstudio', 'e'.$i.Str::lower(Str::random(4)), 'E');
            $draft = $catalogue->draftVersion($plan->id);
            $catalogue->addPrice($draft->id, new Currency('EUR', 2), 'month', PricingModel::Flat, Money::of($eurAmount, new Currency('EUR', 2)));
            $catalogue->publish($draft->id);

            $expected = fxfb_half_up(bcmul(bcdiv((string) $eurAmount, '100', 40), $rate, 40));
            $got = app(PriceResolver::class)->resolve($draft->id, 'HUF', 'month')->price->amount?->amountMinor;

            expect($got)->toBe((int) $expected, "EUR {$eurAmount} @ {$rate} on {$date}");
        }, Mode::Test);
    }
});

/** Half-up (away from zero for the positive amounts here) on an exact decimal string. */
function fxfb_half_up(string $exact): string
{
    return bcadd(bcadd($exact, '0.5', 40), '0', 0);
}

it('a származtatott ár nem nulla: ami nullára kerekedne, azt nem adja el', function () {
    [$version] = fxfb_version($this, PricingModel::Flat, 1);
    fxfb_rate('EUR', '9999.0000');
    $this->settings->setFxFallbackEnabled(true);

    // 1 Ft at 9999 Ft/EUR is 0.0001 EUR = 0.01 minor: rounds to 0.
    expect(fn () => $this->resolver->resolve($version, 'EUR', 'month'))->toThrow(PriceNotAvailable::class);
});

it('kereszt-deviza: EUR alapdeviza → USD két árfolyammal; a pin két hivatkozást és a RÉGEBBI jegyzés napját viszi', function () {
    $eurTenant = Tenant::create(['slug' => 'eurbase', 'name' => 'E', 'timezone' => 'UTC', 'default_currency' => 'EUR']);

    $this->context->runFor($eurTenant->id, function (): void {
        app(TenantSettings::class)->setFxFallbackEnabled(true);
        $catalogue = app(Catalogue::class);
        $plan = $catalogue->createPlan('ventstudio', 'x'.Str::lower(Str::random(6)), 'X');
        $draft = $catalogue->draftVersion($plan->id);
        $eur = new Currency('EUR', 2);
        $catalogue->addPrice($draft->id, $eur, 'month', PricingModel::Flat, Money::of(1_000, $eur));
        $catalogue->publish($draft->id);

        $older = fxfb_rate('USD', '360.00', '2026-03-13');
        $newer = fxfb_rate('EUR', '400.00', '2026-03-16');

        $resolved = app(PriceResolver::class)->resolve($draft->id, 'USD', 'month');

        // 10.00 EUR = 4 000 Ft = 11.1111 USD
        expect($resolved->price->amount?->amountMinor)->toBe(1_111)
            ->and($resolved->fxPin->currency)->toBe('USD')
            ->and($resolved->fxPin->baseCurrency)->toBe('EUR')
            ->and($resolved->fxPin->rateIds)->toHaveCount(2)
            ->and($resolved->fxPin->rateIds)->toContain($older, $newer)
            ->and($resolved->fxPin->quoteDate)->toBe('2026-03-13');
    }, Mode::Test);
});

it('a feloldás napja megadható: a határ napjának árfolyama, nem a késői futásé', function () {
    [$version] = fxfb_version($this);
    $boundary = fxfb_rate('EUR', '400.00', '2026-03-10');
    fxfb_rate('EUR', '500.00', '2026-03-16');
    $this->settings->setFxFallbackEnabled(true);

    $resolved = $this->resolver->resolve($version, 'EUR', 'month', 1, null, null, '2026-03-10');

    expect($resolved->price->amount?->amountMinor)->toBe(2_975)
        ->and($resolved->fxPin->rateIds)->toBe([$boundary])
        ->and($resolved->fxPin->quoteDate)->toBe('2026-03-10');
});

it('a pin devizája és alapdevizája kötelező: eltérő kért deviza hiba, az alapdeviza a pinből jön, nem a bérlő mai beállításából', function () {
    [$version, $base] = fxfb_version($this);
    fxfb_rate('EUR', '400.00');
    fxfb_rate('USD', '360.00');
    $this->settings->setFxFallbackEnabled(true);

    $pin = $this->resolver->resolve($version, 'EUR', 'month')->fxPin;

    expect($pin->currency)->toBe('EUR')->and($pin->baseCurrency)->toBe('HUF')
        // A pin is not a licence to price another currency with it.
        ->and(fn () => $this->resolver->resolve($version, 'USD', 'month', 1, null, $pin))->toThrow(InvalidArgumentException::class)
        // Nor can a pin be built against its own base.
        ->and(fn () => new FxPricePin(100, ['r'], '2026-03-16', 'HUF', 'HUF'))->toThrow(InvalidArgumentException::class);

    // The tenant's base currency changes afterwards (owner connection: the
    // runtime role cannot update tenants). The pinned phase keeps its own base.
    DB::connection('pgsql_owner')->table('tenants')->where('id', $this->tenant->id)->update(['default_currency' => 'USD']);

    $again = $this->resolver->resolve($version, 'EUR', 'month', 1, null, $pin);

    expect($again->price->id)->toBe($base->id)
        ->and($again->price->amount?->amountMinor)->toBe(2_975);
});

it('null driver: a tárban maradt (más forrású) jegyzések sem adnak árat — nincs forrás, nincs származtatott ár', function () {
    config()->set('ventpay.fx.provider', 'null');
    config()->set('ventpay.live.fx', false);
    [$version] = fxfb_version($this);
    $this->settings->setFxFallbackEnabled(true);

    fxfb_rate('EUR', '400.00');
    DB::table('fx_rates')->insert([
        'id' => (string) Str::uuid(), 'currency' => 'EUR', 'unit' => 1, 'rate' => '400.00', 'quote_date' => '2026-03-16',
        'source' => 'null', 'fetched_at' => now(), 'created_at' => now(), 'updated_at' => now(),
    ]);

    expect(fn () => $this->resolver->resolve($version, 'EUR', 'month'))->toThrow(PriceNotAvailable::class);
});
