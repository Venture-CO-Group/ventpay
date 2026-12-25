<?php

declare(strict_types=1);

use App\Modules\Catalog\Domain\PriceRef;
use App\Modules\Catalog\Domain\Pricing\PriceCalculator;
use App\Modules\Catalog\Domain\Pricing\PriceDefinition;
use App\Modules\Catalog\Domain\Pricing\PricingModel;
use App\Modules\Catalog\Domain\Pricing\Tier;
use App\Modules\Platform\Domain\Money\Currency;
use App\Modules\Platform\Domain\Money\Money;

/**
 * M7.3: a country override replaces the AMOUNT of a fixed-unit price and
 * nothing else — the model, the package size and the currency are the base
 * price's, so the one calculator prices both the same way.
 */
beforeEach(function () {
    $this->huf = new Currency('HUF', 0);
    $this->eur = new Currency('EUR', 2);
});

it('az összeget cseréli, a modellt és a csomagméretet megtartja', function () {
    $flat = PriceDefinition::flat(Money::of(11_900, $this->huf))->withAmount(Money::of(9_900, $this->huf));
    $unit = PriceDefinition::perUnit(Money::of(500, $this->eur))->withAmount(Money::of(450, $this->eur));
    $package = PriceDefinition::package(Money::of(5_000, $this->eur), 1000)->withAmount(Money::of(4_500, $this->eur));

    expect($flat->model)->toBe(PricingModel::Flat)->and($flat->amount?->amountMinor)->toBe(9_900)
        ->and($unit->model)->toBe(PricingModel::PerUnit)->and($unit->amount?->amountMinor)->toBe(450)
        ->and($package->model)->toBe(PricingModel::Package)->and($package->packageSize)->toBe(1000)
        ->and($package->amount?->amountMinor)->toBe(4_500);
});

it('más pénznemű összeget nem fogad el', function () {
    PriceDefinition::flat(Money::of(11_900, $this->huf))->withAmount(Money::of(9_900, $this->eur));
})->throws(InvalidArgumentException::class);

it('sávos és mért árra nincs felülírás', function () {
    $tiered = PriceDefinition::tiered(PricingModel::TieredVolume, $this->eur, [new Tier(null, 100, 0)]);
    $metered = PriceDefinition::metered(Money::of(1, $this->eur), 'api_calls');

    expect(fn () => $tiered->withAmount(Money::of(1, $this->eur)))->toThrow(InvalidArgumentException::class)
        ->and(fn () => $metered->withAmount(Money::of(1, $this->eur)))->toThrow(InvalidArgumentException::class);
});

it('property: a felülírt definíciót az EGY kalkulátor árazza — a total az új összeg × a mennyiség (flat: egyszer)', function () {
    mt_srand(20261225);
    $calculator = new PriceCalculator;

    foreach ([$this->huf, $this->eur] as $currency) {
        for ($i = 0; $i < 300; $i++) {
            $base = mt_rand(0, 5_000_000);
            $override = mt_rand(0, 5_000_000);
            $quantity = mt_rand(0, 500);

            $perUnit = PriceDefinition::perUnit(Money::of($base, $currency))->withAmount(Money::of($override, $currency));
            $flat = PriceDefinition::flat(Money::of($base, $currency))->withAmount(Money::of($override, $currency));

            expect($calculator->total($perUnit, $quantity)->amountMinor)->toBe($override * $quantity)
                ->and($calculator->total($flat, $quantity)->amountMinor)->toBe($override)
                ->and($calculator->total($perUnit, $quantity)->currency->code)->toBe($currency->code);
        }
    }
});

it('a withAmount minden mezőt megtart, az összeg kivételével — egy későbbi új mező (tax_behavior) sem nullázódhat', function () {
    $assertKeepsEverything = function (object $original, object $changed, array $amountProperties, int $atLeast): void {
        $reflection = new ReflectionClass($original);
        $checked = 0;

        foreach ($reflection->getProperties() as $property) {
            if (in_array($property->getName(), $amountProperties, true)) {
                continue;
            }

            expect($property->getValue($changed))->toEqual($property->getValue($original), $reflection->getShortName().'::$'.$property->getName());
            $checked++;
        }

        expect($checked)->toBeGreaterThanOrEqual($atLeast);
    };

    $package = PriceDefinition::package(Money::of(5_000, $this->eur), 1000);
    $assertKeepsEverything($package, $package->withAmount(Money::of(4_500, $this->eur)), ['amount'], 5);

    $ref = new PriceRef('p1', 'v1', 'EUR', 'month', 3, $package, Money::of(5_000, $this->eur));
    $assertKeepsEverything($ref, $ref->withAmount(Money::of(4_500, $this->eur)), ['amount', 'definition'], 5);
});
