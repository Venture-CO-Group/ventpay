<?php

declare(strict_types=1);

use App\Modules\Catalog\Domain\Pricing\PriceDefinition;
use App\Modules\Catalog\Domain\Pricing\PricingModel;
use App\Modules\Catalog\Domain\Pricing\QuantityRefused;
use App\Modules\Catalog\Domain\Pricing\SeatQuantity;
use App\Modules\Catalog\Domain\Pricing\Tier;
use App\Modules\Platform\Domain\Money\Currency;
use App\Modules\Platform\Domain\Money\Money;

/*
 * The quantity a subscription may carry is a question about its price: a flat
 * fee has no seats, a per-unit price has as many as asked for, a tiered price
 * has as many as its tiers can price.
 */
function seat_huf(int $minor): Money
{
    return Money::of($minor, new Currency('HUF', 0));
}

it('a per-unit és a package ár bármely pozitív mennyiséget elfogad', function (int $quantity) {
    SeatQuantity::assertAllowed(PriceDefinition::perUnit(seat_huf(2_000)), $quantity);
    SeatQuantity::assertAllowed(PriceDefinition::package(seat_huf(5_000), 10), $quantity);

    expect(true)->toBeTrue();
})->with([1, 2, 10, 99_999]);

it('a flat ár csak egyet fogad — az egy marad', function () {
    $flat = PriceDefinition::flat(seat_huf(5_990));

    SeatQuantity::assertAllowed($flat, 1);

    expect(fn () => SeatQuantity::assertAllowed($flat, 2))
        ->toThrow(QuantityRefused::class)
        ->and((function () use ($flat) {
            try {
                SeatQuantity::assertAllowed($flat, 2);
            } catch (QuantityRefused $e) {
                return [$e->problemType(), $e->problemParameters()];
            }
        })())->toBe(['quantity-not-applicable', ['pricing_model' => 'flat', 'quantity' => 2]]);
});

it('a mért ár sem hordoz férőhelyet', function () {
    $metered = PriceDefinition::metered(seat_huf(26), 'api_calls');

    expect(fn () => SeatQuantity::assertAllowed($metered, 3))->toThrow(QuantityRefused::class);
});

it('a sávos ár addig fogad mennyiséget, amíg a sávjai árazni tudják', function () {
    $capped = PriceDefinition::tiered(PricingModel::TieredGraduated, new Currency('HUF', 0), [
        new Tier(upTo: 10, unitAmountMinor: 100),
        new Tier(upTo: 100, unitAmountMinor: 80),
    ]);

    SeatQuantity::assertAllowed($capped, 100);

    try {
        SeatQuantity::assertAllowed($capped, 101);
        $this->fail('a sávok fölötti mennyiséget el kell utasítani');
    } catch (QuantityRefused $e) {
        expect($e->problemType())->toBe('quantity-above-price-tiers');
    }

    $open = PriceDefinition::tiered(PricingModel::TieredVolume, new Currency('HUF', 0), [
        new Tier(upTo: 10, unitAmountMinor: 100),
        new Tier(upTo: null, unitAmountMinor: 50),
    ]);

    SeatQuantity::assertAllowed($open, 50_000);
});

it('a nulla és a negatív mennyiség soha nem fér be', function (int $quantity) {
    expect(fn () => SeatQuantity::assertAllowed(PriceDefinition::perUnit(seat_huf(2_000)), $quantity))
        ->toThrow(QuantityRefused::class);
})->with([0, -1, -100]);
