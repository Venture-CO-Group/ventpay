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

/**
 * An independent reference: the exact net, rounded half away from zero, worked
 * out in bcmath rather than by rearranging the implementation's own expression.
 */
function exact_net(int $gross, int $basisPoints): int
{
    $numerator = bcmul((string) $gross, (string) Percentage::SCALE, 0);
    $denominator = (string) (Percentage::SCALE + $basisPoints);

    $sign = bccomp($numerator, '0', 0) < 0 ? '-' : '';
    $absolute = ltrim($numerator, '-');

    $quotient = bcdiv($absolute, $denominator, 0);
    $remainder = bcsub($absolute, bcmul($quotient, $denominator, 0), 0);

    if (bccomp(bcmul($remainder, '2', 0), $denominator, 0) >= 0) {
        $quotient = bcadd($quotient, '1', 0);
    }

    return (int) ($sign.$quotient);
}

it('a nettó egy független egzakt referenciával egyezik', function (int $percent) {
    // Az „n + (g − n) == g" állítás minden n-re igaz, tehát semmit nem mond a
    // netOf-ról: egy csonkoló netOf mellett is zöld maradna, miközben 1000 HUF
    // bruttó közül 497-nek más lenne a nettója. Ezért itt egzakt referencia
    // van, nem a képlet átrendezése.
    $currency = new Currency('HUF', 0);
    $rate = Percentage::fromPercent($percent);
    $failures = [];

    foreach (range(-500, 500) as $gross) {
        $actual = Money::of($gross, $currency)->netOf($rate)->amountMinor;
        $expected = exact_net($gross, $rate->basisPoints);

        if ($actual !== $expected) {
            $failures[] = "gross {$gross} at {$percent}%: got {$actual}, exact {$expected}";
        }
    }

    expect($failures)->toBe([]);
})->with([27, 20, 5, 25, 0]);

it('a nettó holtversenynél nullától el kerekít', function () {
    // 3 HUF bruttó 20%-kal: az egzakt nettó 2,5 → 3, nem 2. A különbségként
    // számolt adó így holtversenynél nulla felé kerekül, és ez döntés, nem
    // véletlen — lásd docs/adr/0001-money-rounding.md.
    expect(Money::of(3, new Currency('HUF', 0))->netOf(Percentage::fromPercent(20))->amountMinor)->toBe(3)
        ->and(Money::of(-3, new Currency('HUF', 0))->netOf(Percentage::fromPercent(20))->amountMinor)->toBe(-3);
});

it('az adó a különbség, és a nettóval együtt bitre a bruttó', function (int $percent) {
    $currency = new Currency('HUF', 0);
    $rate = Percentage::fromPercent($percent);
    $failures = [];

    foreach (range(-2_000, 2_000) as $gross) {
        $money = Money::of($gross, $currency);
        $net = $money->netOf($rate);
        $tax = $money->taxOf($rate);

        if (! $net->plus($tax)->equals($money)) {
            $failures[] = "gross {$gross} at {$percent}%";
        }
    }

    expect($failures)->toBe([]);
})->with([27, 20, 5]);

it('a taxOf a bruttó és a nettó különbsége, nem a nettó százaléka', function () {
    // A nettó százaléka másik számot ad: 496 bruttón 27%-kal a nettó 391, annak
    // 27%-a 106, a különbség viszont 105 — egy minor unit a semmiből.
    $gross = Money::of(-496, new Currency('HUF', 0));
    $rate = Percentage::fromPercent(27);

    $net = $gross->netOf($rate);

    expect($gross->taxOf($rate)->amountMinor)->toBe($gross->minus($net)->amountMinor)
        ->and($gross->taxOf($rate)->amountMinor)->not->toBe($net->percentage($rate)->amountMinor);
});

it('a kettős kerekítés tilalma: a százalék eredménye már nem mozdul', function () {
    // Nem 100%-kal szorzunk (az identitás), hanem ugyanazt a kulcsot alkalmazzuk
    // újra egy már kerekített összegre, és az egzakt referenciával vetjük össze.
    $currency = new Currency('EUR', 2);
    $rate = Percentage::fromPercent(27);

    $once = Money::of(3_333, $currency)->percentage($rate);
    $twice = $once->percentage($rate);

    expect($once->amountMinor)->toBe(900)
        // 900 * 27% = 243, egzaktul; a kétszeres alkalmazás nem "kerekít újra",
        // hanem egy új, egyszer kerekített összeget ad.
        ->and($twice->amountMinor)->toBe(243);
});

it('a kulcsnak van felső korlátja, nem csordul túl', function () {
    expect(fn () => Percentage::ofBasisPoints(Percentage::MAX_BASIS_POINTS + 1))
        ->toThrow(InvalidArgumentException::class)
        ->and(fn () => Percentage::fromPercent(PHP_INT_MAX))->toThrow(InvalidArgumentException::class)
        ->and(Percentage::ofBasisPoints(Percentage::MAX_BASIS_POINTS)->basisPoints)
        ->toBe(Percentage::MAX_BASIS_POINTS);
});

it('a kulcsok összege sem lépheti túl a korlátot', function () {
    $high = Percentage::ofBasisPoints(Percentage::MAX_BASIS_POINTS);

    expect(fn () => $high->plus(Percentage::fromPercent(1)))->toThrow(InvalidArgumentException::class);
});

it('a nulla százalék felismerhető', function () {
    expect(Percentage::zero()->isZero())->toBeTrue()
        ->and(Percentage::fromPercent(27)->isZero())->toBeFalse();
});

it('a képernyőre formázott alak pontos, float nélkül', function (int $bp, string $expected) {
    expect(Percentage::ofBasisPoints($bp)->formatted())->toBe($expected);
})->with([
    [2_000, '20%'],
    [1_250, '12.5%'],
    [1, '0.01%'],
    [10, '0.1%'],
    [0, '0%'],
    [10_000, '100%'],
    [2_705, '27.05%'],
    [Percentage::MAX_BASIS_POINTS, '10000%'],
]);

it('a formázott alakból a bázispont bitre visszaáll — bármely értékre', function () {
    // Property: formatted() loses nothing. Parsed back with string arithmetic
    // (no float), it gives the same basis points, across the whole range.
    for ($i = 0; $i < 2_000; $i++) {
        $bp = random_int(0, Percentage::MAX_BASIS_POINTS);
        $text = Percentage::ofBasisPoints($bp)->formatted();

        expect($text)->toMatch('/^\d+(\.\d{1,2})?%$/')->not->toMatch('/\.\d*0%$/');

        [$whole, $fraction] = array_pad(explode('.', rtrim($text, '%')), 2, '');
        expect((int) $whole * 100 + (int) str_pad($fraction, 2, '0'))->toBe($bp, $text);
    }
});
