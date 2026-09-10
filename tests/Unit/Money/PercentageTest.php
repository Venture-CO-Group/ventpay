<?php

declare(strict_types=1);

use App\Modules\Platform\Domain\Money\Currency;
use App\Modules\Platform\Domain\Money\Money;
use App\Modules\Platform\Domain\Money\Percentage;

it('a százalék bázispontban él, nem floatban', function () {
    expect(Percentage::ofBasisPoints(2_700)->basisPoints)->toBe(2_700)
        ->and(Percentage::fromPercent(27)->basisPoints)->toBe(2_700)
        ->and(Percentage::fromPercent(5)->basisPoints)->toBe(500)
        ->and(Percentage::zero()->basisPoints)->toBe(0);
});

it('float százalékot nem fogad el', function () {
    expect(fn () => Percentage::fromPercent(27.5))->toThrow(TypeError::class)
        ->and(fn () => Percentage::ofBasisPoints(2_750.0))->toThrow(TypeError::class);
});

it('a nem egész százalék bázispontként adható meg', function () {
    // 27,5% = 2750 bázispont. A tizedes százalékot nem floattal fejezzük ki.
    expect(Percentage::ofBasisPoints(2_750)->basisPoints)->toBe(2_750);
});

it('a spec példái bitre kijönnek', function () {
    $vat = Percentage::fromPercent(27);

    // 27% a 100,00 EUR-ra pontosan 27,00.
    expect(Money::of(10_000, new Currency('EUR', 2))->percentage($vat)->amountMinor)->toBe(2_700);

    // 27% a 33,33-ra pontosan 9,00 (899,91 minor → half_up).
    expect(Money::of(3_333, new Currency('EUR', 2))->percentage($vat)->amountMinor)->toBe(900);
});

it('half_up: a pontos fél felfelé kerekít, nullától el', function () {
    $half = Percentage::fromPercent(50);

    // 5 minor fele 2,5 → 3.
    expect(Money::of(5, new Currency('HUF', 0))->percentage($half)->amountMinor)->toBe(3)
        // -5 minor fele -2,5 → -3: a half_up nullától távolodik, tehát az
        // előjel megfordítása nem változtatja meg a nagyságot.
        ->and(Money::of(-5, new Currency('HUF', 0))->percentage($half)->amountMinor)->toBe(-3);
});

it('a fél alatt lefelé, a fél felett felfelé kerekít', function (int $minor, int $expected) {
    expect(Money::of($minor, new Currency('HUF', 0))->percentage(Percentage::fromPercent(50))->amountMinor)
        ->toBe($expected);
})->with([
    '4 → 2' => [4, 2],
    '5 → 3' => [5, 3],
    '6 → 3' => [6, 3],
    '7 → 4' => [7, 4],
    '9 → 5' => [9, 5],
]);

it('nulla százalék nulla, száz százalék az egész', function () {
    $money = Money::of(12_345, new Currency('EUR', 2));

    expect($money->percentage(Percentage::zero())->amountMinor)->toBe(0)
        ->and($money->percentage(Percentage::fromPercent(100))->amountMinor)->toBe(12_345);
});

it('a kerekítés az összeg életében egyszer történik', function () {
    // Ugyanazt az összeget kétszer kerekítve ugyanaz marad: a százalék
    // eredménye már kerek, tehát a második hívás nem mozdít.
    $once = Money::of(3_333, new Currency('EUR', 2))->percentage(Percentage::fromPercent(27));
    $twice = $once->percentage(Percentage::fromPercent(100));

    expect($twice->amountMinor)->toBe($once->amountMinor);
});

it('nagy összegen sem csúszik el, nem fut túl az egész típuson', function () {
    // 92 billió minor unit, 27% — a szorzat túllépné a 64 bites egészt, ha
    // naivan multiplikálnánk.
    $money = Money::of(9_200_000_000_000_000, new Currency('HUF', 0));

    expect($money->percentage(Percentage::fromPercent(27))->amountMinor)
        ->toBe(2_484_000_000_000_000);
});

it('negatív százalékot nem fogad el', function () {
    expect(fn () => Percentage::ofBasisPoints(-100))->toThrow(InvalidArgumentException::class);
});

it('a százalék megtartja a devizát', function () {
    expect(Money::of(10_000, new Currency('HUF', 0))->percentage(Percentage::fromPercent(27))->currency->code)
        ->toBe('HUF');
});

it('százalékokat összegez és von ki, bázispontban', function () {
    expect(Percentage::fromPercent(20)->plus(Percentage::fromPercent(7))->basisPoints)->toBe(2_700)
        ->and(Percentage::fromPercent(27)->minus(Percentage::fromPercent(7))->basisPoints)->toBe(2_000)
        ->and(fn () => Percentage::fromPercent(7)->minus(Percentage::fromPercent(20)))
        ->toThrow(InvalidArgumentException::class);
});

it('a bruttóból nettót számol vissza kerekítési hiba nélkül', function () {
    // 127,00 EUR bruttó 27% ÁFA-val: nettó 100,00 és ÁFA 27,00, és a kettő
    // összege bitre a bruttó.
    $gross = Money::of(12_700, new Currency('EUR', 2));
    $net = $gross->netOf(Percentage::fromPercent(27));
    $vat = $gross->minus($net);

    expect($net->amountMinor)->toBe(10_000)
        ->and($vat->amountMinor)->toBe(2_700)
        ->and($net->plus($vat)->equals($gross))->toBeTrue();
});

it('a bruttóból visszaszámolt nettó és adó összege mindig a bruttó', function () {
    $currency = new Currency('EUR', 2);
    $vat = Percentage::fromPercent(27);
    $failures = [];

    mt_srand(19910101);

    for ($i = 0; $i < 1_000; $i++) {
        $gross = Money::of(mt_rand(-2_000_000, 2_000_000), $currency);
        $net = $gross->netOf($vat);

        if (! $net->plus($gross->minus($net))->equals($gross)) {
            $failures[] = $gross->amountMinor;
        }
    }

    expect($failures)->toBe([]);
});

it('a nulla százalék felismerhető', function () {
    expect(Percentage::zero()->isZero())->toBeTrue()
        ->and(Percentage::fromPercent(27)->isZero())->toBeFalse();
});
