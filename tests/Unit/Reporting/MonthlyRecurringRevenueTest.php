<?php

declare(strict_types=1);

use App\Modules\Platform\Domain\Money\AmountOutOfRange;
use App\Modules\Platform\Domain\Money\Currency;
use App\Modules\Platform\Domain\Money\Money;
use App\Modules\Reporting\Domain\MonthlyRecurringRevenue;

/**
 * Az MRR normalizálása — ahol a pénz elveszik, ha nem figyelünk.
 *
 * Egy havi futási ütem előfizetésekből áll, amiknek MÁS a periódusuk: éves,
 * negyedéves, heti. Mindegyiket havira kell hozni, és az osztás maradékot hagy.
 * Ha előfizetésenként kerekítünk, az összeg hazudik — ezer éves előfizetés
 * ezer kerekítési hibát ad —, és a hiba iránya nem is véletlen: mindig ugyanarra
 * dől. Ezért a normalizálás VÉGIG PONTOS, és egy kerekítés van a végén,
 * devizánként.
 */
it('a havi előfizetés önmagát adja', function () {
    $mrr = new MonthlyRecurringRevenue;
    $mrr->add(Money::of(10_000, new Currency('HUF', 0)), 'month', 1);

    expect($mrr->total(new Currency('HUF', 0))->amountMinor)->toBe(10_000);
});

it('az éves előfizetés tizenkettede', function () {
    $mrr = new MonthlyRecurringRevenue;
    $mrr->add(Money::of(120_000, new Currency('HUF', 0)), 'year', 1);

    expect($mrr->total(new Currency('HUF', 0))->amountMinor)->toBe(10_000);
});

it('az OSZTHATATLAN éves díj egyetlen kerekítést kap', function () {
    // 100 000 / 12 = 8333,33… Egyetlen előfizetésnél a végeredmény 8333, és
    // ez az EGY kerekítés az összeg életében. A maradék nem tűnik el csendben:
    // a következő teszt megmutatja, hogy több előfizetésnél összeadódik.
    $mrr = new MonthlyRecurringRevenue;
    $mrr->add(Money::of(100_000, new Currency('HUF', 0)), 'year', 1);

    expect($mrr->total(new Currency('HUF', 0))->amountMinor)->toBe(8_333);
});

it('HÁROM éves előfizetés maradéka ÖSSZEADÓDIK, nem vész el', function () {
    // 100 000 / 12 = 8333,333… Háromszor: 25 000 pontosan. Előfizetésenként
    // kerekítve 3 × 8333 = 24 999 lenne — egy forint, ami minden hónapban
    // eltűnik, és egy év alatt tizenkettő.
    $mrr = new MonthlyRecurringRevenue;

    foreach (range(1, 3) as $i) {
        $mrr->add(Money::of(100_000, new Currency('HUF', 0)), 'year', 1);
    }

    expect($mrr->total(new Currency('HUF', 0))->amountMinor)->toBe(25_000);
});

it('a SORREND nem számít', function () {
    $forward = new MonthlyRecurringRevenue;
    $backward = new MonthlyRecurringRevenue;

    $charges = [
        [Money::of(100_000, new Currency('HUF', 0)), 'year', 1],
        [Money::of(7_000, new Currency('HUF', 0)), 'month', 1],
        [Money::of(30_000, new Currency('HUF', 0)), 'month', 3],
        [Money::of(2_000, new Currency('HUF', 0)), 'week', 1],
        [Money::of(500, new Currency('HUF', 0)), 'day', 1],
    ];

    foreach ($charges as [$money, $interval, $count]) {
        $forward->add($money, $interval, $count);
    }

    foreach (array_reverse($charges) as [$money, $interval, $count]) {
        $backward->add($money, $interval, $count);
    }

    expect($forward->total(new Currency('HUF', 0))->amountMinor)
        ->toBe($backward->total(new Currency('HUF', 0))->amountMinor);
});

it('a devizák KÜLÖN gyűlnek', function () {
    $mrr = new MonthlyRecurringRevenue;
    $mrr->add(Money::of(10_000, new Currency('HUF', 0)), 'month', 1);
    $mrr->add(Money::of(2_500, new Currency('EUR', 2)), 'month', 1);

    expect($mrr->total(new Currency('HUF', 0))->amountMinor)->toBe(10_000)
        ->and($mrr->total(new Currency('EUR', 2))->amountMinor)->toBe(2_500)
        ->and($mrr->currencies())->toBe(['EUR', 'HUF']);
});

it('a nem érintett deviza NULLA, nem hiba', function () {
    $mrr = new MonthlyRecurringRevenue;

    expect($mrr->total(new Currency('HUF', 0))->isZero())->toBeTrue();
});

it('a heti és a napi periódus dokumentált szorzóval megy', function () {
    // Heti × 52 / 12, napi × 365 / 12. Konvenció, nem természeti törvény —
    // ezért van kimondva, és ezért van tesztelve: aki 4,345-tel szorzott,
    // annak más szám jön ki, és a kettő között nem lehet dönteni utólag.
    $weekly = new MonthlyRecurringRevenue;
    $weekly->add(Money::of(1_200, new Currency('HUF', 0)), 'week', 1);

    // 1200 × 52 / 12 = 5200
    expect($weekly->total(new Currency('HUF', 0))->amountMinor)->toBe(5_200);

    $daily = new MonthlyRecurringRevenue;
    $daily->add(Money::of(120, new Currency('HUF', 0)), 'day', 1);

    // 120 × 365 / 12 = 3650
    expect($daily->total(new Currency('HUF', 0))->amountMinor)->toBe(3_650);
});

it('ISMERETLEN periódust nem talál ki', function () {
    $mrr = new MonthlyRecurringRevenue;

    expect(fn () => $mrr->add(Money::of(100, new Currency('HUF', 0)), 'fortnight', 1))
        ->toThrow(InvalidArgumentException::class);
});

it('a NULLA vagy negatív periódus-szorzó sem megy át', function () {
    $mrr = new MonthlyRecurringRevenue;

    expect(fn () => $mrr->add(Money::of(100, new Currency('HUF', 0)), 'month', 0))
        ->toThrow(InvalidArgumentException::class);
});

it('az ÉVES ütem a havi tizenkétszerese, kerekítés nélkül', function () {
    $mrr = new MonthlyRecurringRevenue;
    $mrr->add(Money::of(100_000, new Currency('HUF', 0)), 'year', 1);

    // 100 000 / 12 × 12 = 100 000 pontosan, nem 8333 × 12 = 99 996.
    expect($mrr->annual(new Currency('HUF', 0))->amountMinor)->toBe(100_000);
});

it('a TÚLCSORDULÁS hangos hiba, nem telített szám', function () {
    // A `(int)` cast PHP-ban TELÍTŐDIK `PHP_INT_MAX`-ra, nem dob. Ezer
    // előfizetés a validáció által engedett maximális áron 9 223 372 036 854 775 807-et
    // adott vissza ARR-ként a helyes 12 000 000 000 000 000 000 helyett — némán.
    // Egy szám, ami nem az ARR, és nem szól érte, rosszabb egy hibánál.
    $mrr = new MonthlyRecurringRevenue;

    foreach (range(1, 1_000) as $i) {
        $mrr->add(Money::of(1_000_000_000_000_000, new Currency('HUF', 0)), 'month', 1);
    }

    expect($mrr->total(new Currency('HUF', 0))->amountMinor)->toBe(1_000_000_000_000_000_000);

    expect(fn () => $mrr->annual(new Currency('HUF', 0)))->toThrow(AmountOutOfRange::class);
});

it('SOKFÉLE periódus mellett sem csordul túl a közös nevező', function () {
    // A nevezők 12 × periódus-szorzó, a szorzó 365-ig mehet, és a legkisebb
    // közös többszörösük negyven körüli különböző érték után elhagyja a 64
    // bites tartományt. PHP-egészként a szorzás floattá válna, a `: int`
    // visszatérés pedig `TypeError`-t dobna — 500 minden bevételi riportra,
    // ameddig az adat úgy áll.
    $mrr = new MonthlyRecurringRevenue;

    foreach (range(1, 60) as $count) {
        $mrr->add(Money::of(1_200, new Currency('HUF', 0)), 'month', $count);
    }

    expect($mrr->total(new Currency('HUF', 0))->amountMinor)->toBeGreaterThan(0);
});

it('a DÖNTETLEN a nullától elfelé kerekül, mindkét előjelre', function () {
    // 1 / 2 = 0,5 — pontos felezőpont. Fél felfelé: 1, nem 0. A negatívnak
    // szimmetrikusan −1, különben egy tétel és a sztornója nem üti ki egymást.
    $positive = new MonthlyRecurringRevenue;
    $positive->add(Money::of(1, new Currency('HUF', 0)), 'month', 2);

    expect($positive->total(new Currency('HUF', 0))->amountMinor)->toBe(1);

    $negative = new MonthlyRecurringRevenue;
    $negative->add(Money::of(-1, new Currency('HUF', 0)), 'month', 2);

    expect($negative->total(new Currency('HUF', 0))->amountMinor)->toBe(-1);
});
