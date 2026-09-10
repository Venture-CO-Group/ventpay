<?php

declare(strict_types=1);

use App\Modules\Platform\Domain\Money\Allocator;
use App\Modules\Platform\Domain\Money\Currency;
use App\Modules\Platform\Domain\Money\Money;

/**
 * A seeded generator, so a failing case is reproducible from the output rather
 * than from luck.
 */
function money_cases(int $count, int $seed = 20260910): Generator
{
    mt_srand($seed);

    for ($i = 0; $i < $count; $i++) {
        $minor = mt_rand(-5_000_000, 5_000_000);
        $parts = mt_rand(2, 9);
        $ratios = [];

        for ($p = 0; $p < $parts; $p++) {
            $ratios[] = mt_rand(0, 100);
        }

        // An all-zero ratio set has no meaning; give it something to divide.
        if (array_sum($ratios) === 0) {
            $ratios[0] = 1;
        }

        yield [$minor, $ratios];
    }
}

it('a részek összege bitre egyenlő az egésszel — bármely összeg, bármely arány', function () {
    $currency = new Currency('EUR', 2);
    $failures = [];

    foreach (money_cases(1_500) as [$minor, $ratios]) {
        $parts = Money::of($minor, $currency)->allocate($ratios);

        $sum = array_sum(array_map(fn (Money $part): int => $part->amountMinor, $parts));

        if ($sum !== $minor) {
            $failures[] = "amount {$minor} ratios ".implode(',', $ratios)." summed to {$sum}";
        }
    }

    expect($failures)->toBe([]);
});

it('a részek száma megegyezik az arányok számával', function () {
    $currency = new Currency('HUF', 0);
    $failures = [];

    foreach (money_cases(500, seed: 7) as [$minor, $ratios]) {
        $parts = Money::of($minor, $currency)->allocate($ratios);

        if (count($parts) !== count($ratios)) {
            $failures[] = 'ratios '.count($ratios).' gave '.count($parts).' parts';
        }
    }

    expect($failures)->toBe([]);
});

it('egyenlő felosztás: a maradék az elsőkhöz kerül, determinisztikusan', function () {
    // 100 forint három részre: 34 + 33 + 33, nem 33 + 33 + 33 és egy elveszett.
    $parts = array_map(
        fn (Money $m): int => $m->amountMinor,
        Money::of(100, new Currency('HUF', 0))->allocateEvenly(3)
    );

    expect($parts)->toBe([34, 33, 33]);
});

it('largest remainder: a maradék a legnagyobb törtrészű részhez kerül', function () {
    // 10 egység a 3:6:1 arányra: 3, 6, 1 pontosan kijön.
    expect(array_map(
        fn (Money $m): int => $m->amountMinor,
        Money::of(10, new Currency('HUF', 0))->allocate([3, 6, 1])
    ))->toBe([3, 6, 1]);

    // 5 egység a 3:3 arányra: 2.5 és 2.5 — az első kapja a maradékot.
    expect(array_map(
        fn (Money $m): int => $m->amountMinor,
        Money::of(5, new Currency('HUF', 0))->allocate([3, 3])
    ))->toBe([3, 2]);

    // 100 egység a 1:1:1 arányra a klasszikus eset.
    expect(array_map(
        fn (Money $m): int => $m->amountMinor,
        Money::of(100, new Currency('HUF', 0))->allocate([1, 1, 1])
    ))->toBe([34, 33, 33]);
});

it('a nagyobb törtrész előbb kap, nem a sorrend', function () {
    // 7 egység 1:5 arányra: pontos érték 1.1666 és 5.8333 → 1 és 6, mert a
    // második törtrésze nagyobb. Sorrend-alapú kiosztás 2 és 5 lenne.
    expect(array_map(
        fn (Money $m): int => $m->amountMinor,
        Money::of(7, new Currency('HUF', 0))->allocate([1, 5])
    ))->toBe([1, 6]);
});

it('negatív összeg felosztása is megtartja az összeget', function () {
    $parts = Money::of(-100, new Currency('HUF', 0))->allocate([1, 1, 1]);
    $minors = array_map(fn (Money $m): int => $m->amountMinor, $parts);

    expect(array_sum($minors))->toBe(-100)
        // Jóváírásnál a kerekítés az ügyfél irányába tükrözött, de az összeg szent.
        ->and($minors)->toBe([-34, -33, -33]);
});

it('nulla összeg felosztása nullákat ad', function () {
    expect(array_map(
        fn (Money $m): int => $m->amountMinor,
        Money::of(0, new Currency('EUR', 2))->allocate([2, 3, 5])
    ))->toBe([0, 0, 0]);
});

it('nulla arányú rész nullát kap', function () {
    expect(array_map(
        fn (Money $m): int => $m->amountMinor,
        Money::of(100, new Currency('HUF', 0))->allocate([1, 0, 1])
    ))->toBe([50, 0, 50]);
});

it('a felosztás megtartja a devizát', function () {
    $parts = Money::of(100, new Currency('HUF', 0))->allocate([1, 1]);

    foreach ($parts as $part) {
        expect($part->currency->code)->toBe('HUF');
    }
});

it('üres aránylista kivétel', function () {
    expect(fn () => Money::of(100, new Currency('HUF', 0))->allocate([]))
        ->toThrow(InvalidArgumentException::class);
});

it('negatív arány kivétel', function () {
    expect(fn () => Money::of(100, new Currency('HUF', 0))->allocate([1, -1]))
        ->toThrow(InvalidArgumentException::class);
});

it('csupa nulla arány kivétel', function () {
    // Nulla összegre osztani nem definiált; a hívó hibája, nem néma nulla.
    expect(fn () => Money::of(100, new Currency('HUF', 0))->allocate([0, 0]))
        ->toThrow(InvalidArgumentException::class);
});

it('kettőnél kevesebb részre egyenlően osztani kivétel', function (int $parts) {
    expect(fn () => Money::of(100, new Currency('HUF', 0))->allocateEvenly($parts))
        ->toThrow(InvalidArgumentException::class);
})->with([0, -1]);

it('egy részre osztva az egészet adja', function () {
    expect(Money::of(100, new Currency('HUF', 0))->allocateEvenly(1)[0]->amountMinor)->toBe(100);
});

it('a túlcsorduló arány hangos hiba, nem TypeError', function () {
    // Metering-allokáció bájtszám szerint: 100 000,00 EUR két vevő között,
    // 1 TB kontra 0,5 TB. Nyers egész-aritmetikával az összeg × arány floattá
    // csordul, és az intdiv TypeError-ral hal meg a számlázási úton.
    $parts = Money::of(10_000_000, new Currency('EUR', 2))
        ->allocate([1_000_000_000_000, 500_000_000_000]);

    expect(array_map(fn (Money $m): int => $m->amountMinor, $parts))
        ->toBe([6_666_667, 3_333_333])
        ->and(array_sum(array_map(fn (Money $m): int => $m->amountMinor, $parts)))
        ->toBe(10_000_000);
});

it('nagy összeg és nagy arány együtt is megtartja az összeget', function () {
    $failures = [];

    mt_srand(20260911);

    for ($i = 0; $i < 500; $i++) {
        // Az összeg × arány szándékosan a 64 bites határ közelébe ér.
        $minor = mt_rand(-1_000_000_000, 1_000_000_000);
        $ratios = [mt_rand(1, 1_000_000_000), mt_rand(1, 1_000_000_000), mt_rand(0, 1_000_000_000)];

        $sum = array_sum(array_map(
            fn (Money $m): int => $m->amountMinor,
            Money::of($minor, new Currency('HUF', 0))->allocate($ratios)
        ));

        if ($sum !== $minor) {
            $failures[] = "amount {$minor} ratios ".implode(',', $ratios)." summed to {$sum}";
        }
    }

    expect($failures)->toBe([]);
});

it('a legkisebb egész összeget is fel tudja osztani', function () {
    // abs(PHP_INT_MIN) float, tehát a nyers abszolútérték itt hasal el.
    $parts = Money::of(PHP_INT_MIN, new Currency('HUF', 0))->allocate([1, 1]);
    $minors = array_map(fn (Money $m): int => $m->amountMinor, $parts);

    expect($minors[0] + $minors[1])->toBe(PHP_INT_MIN);
});

it('az Allocator önmagában is őrzi az invariánsait', function () {
    // Publikus Domain-osztály: a „részek összege az egész" nem függhet attól,
    // hogy ki hívta.
    expect(fn () => Allocator::largestRemainder(100, []))->toThrow(InvalidArgumentException::class)
        ->and(fn () => Allocator::largestRemainder(100, [3, -1]))->toThrow(InvalidArgumentException::class)
        ->and(fn () => Allocator::largestRemainder(100, [0, 0]))->toThrow(InvalidArgumentException::class);
});

it('nem egész arányt sem fogad el', function () {
    // @phpstan-ignore argument.type (a futásidejű kaput mérjük)
    expect(fn () => Allocator::largestRemainder(100, [1.5, 1.5]))
        ->toThrow(InvalidArgumentException::class);
});
