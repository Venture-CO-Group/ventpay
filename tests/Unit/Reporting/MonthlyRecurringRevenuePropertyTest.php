<?php

declare(strict_types=1);

use App\Modules\Platform\Domain\Money\Currency;
use App\Modules\Platform\Domain\Money\Money;
use App\Modules\Reporting\Domain\MonthlyRecurringRevenue;

/**
 * `.claude/rules/money.md`: pénzt számoló kódra property-based teszt kötelező.
 * Egy futási ütem pénzt számol, és osztással teszi.
 *
 * A kézzel írt példák azt mérik, amire gondoltunk; ez azt, amire nem. Fix
 * maggal, hogy egy bukás reprodukálható legyen.
 *
 * A központi állítás nem egy második implementáció — az ugyanazt a hibát
 * követné el —, hanem magának a „fél felfelé" kerekítésnek a DEFINÍCIÓJA,
 * pontos egész aritmetikával: ha a válasz r, a pontos összeg N/D, akkor
 * |N − r·D| · 2 ≤ D, és döntetlennél r a nullától elfelé van. Ez egyszerre
 * zárja ki a KÖZTES kerekítést (az egynél nagyobb eltérést adna) és a rossz
 * irányt.
 */

/**
 * A pontos havi összeg N/D alakban, a megvalósítástól FÜGGETLENÜL felépítve:
 * itt a nevező a szorzatuk, nem a legkisebb közös többszörösük.
 *
 * @param  list<array{int, string, int}>  $charges
 * @return array{string, string}
 */
function exact_monthly(array $charges): array
{
    $perMonth = ['day' => [365, 12], 'week' => [52, 12], 'month' => [1, 1], 'year' => [1, 12]];

    $numerator = '0';
    $denominator = '1';

    foreach ($charges as [$amount, $interval, $count]) {
        [$n, $d] = $perMonth[$interval];
        $d *= $count;

        // N/D + a·n/d = (N·d + a·n·D) / (D·d)
        $numerator = bcadd(
            bcmul($numerator, (string) $d),
            bcmul(bcmul((string) $amount, (string) $n), $denominator),
        );
        $denominator = bcmul($denominator, (string) $d);
    }

    return [$numerator, $denominator];
}

it('a végösszeg a PONTOS összeg fél-felfelé kerekítése, köztes kerekítés nélkül', function () {
    mt_srand(20260917);

    $intervals = ['day', 'week', 'month', 'year'];

    foreach (range(1, 200) as $case) {
        $charges = [];
        $mrr = new MonthlyRecurringRevenue;

        foreach (range(1, mt_rand(1, 12)) as $i) {
            $amount = mt_rand(-500_000, 500_000);
            $interval = $intervals[mt_rand(0, 3)];
            $count = mt_rand(1, 12);

            $charges[] = [$amount, $interval, $count];
            $mrr->add(Money::of($amount, new Currency('HUF', 0)), $interval, $count);
        }

        [$numerator, $denominator] = exact_monthly($charges);

        $rounded = (string) $mrr->total(new Currency('HUF', 0))->amountMinor;

        // |N − r·D| · 2 ≤ D. Bármelyik köztes kerekítés ennél messzebb vinné.
        $error = bcsub($numerator, bcmul($rounded, $denominator));
        $magnitude = bccomp($error, '0') < 0 ? bcmul($error, '-1') : $error;

        expect(bccomp(bcmul($magnitude, '2'), $denominator))->toBeLessThanOrEqual(
            0,
            "eset {$case}: a kerekített {$rounded} messzebb van a pontos {$numerator}/{$denominator} összegtől, mint fél egység",
        );

        // Döntetlennél a nullától ELFELÉ. Enélkül a fenti állítás a nulla felé
        // kerekítést is átengedné a pontos felezőponton — és a korábbi alak
        // pontosan ezt tette: a `bcdiv(…, 0)` a nulla felé CSONKOL, tehát a
        // rossz jelöltet állította elő, az összehasonlítás pedig `>=` volt,
        // amin a rossz jelölt is átment. Mutációval mérve: a „döntetlen a
        // nulla felé" változat kétszáz esetből nullán bukott el.
        if (bccomp(bcmul($magnitude, '2'), $denominator) === 0) {
            // A csonkolás nem `floor` negatívra, ezért a nulla felé eső
            // szomszédot explicit képezzük, és SZIGORÚ relációval zárjuk ki.
            $towardZero = bcdiv($numerator, $denominator, 0);

            $awayFromZero = bccomp($numerator, '0') >= 0
                ? bccomp($rounded, $towardZero) > 0
                : bccomp($rounded, $towardZero) < 0;

            expect($awayFromZero)->toBeTrue("eset {$case}: a döntetlen a nulla FELÉ kerekült");
        }
    }
});

it('az ÉVES ütem ugyanannak a pontos összegnek a tizenkétszerese', function () {
    mt_srand(20260918);

    $intervals = ['day', 'week', 'month', 'year'];

    foreach (range(1, 200) as $case) {
        $charges = [];
        $mrr = new MonthlyRecurringRevenue;

        foreach (range(1, mt_rand(1, 8)) as $i) {
            $amount = mt_rand(0, 1_000_000);
            $interval = $intervals[mt_rand(0, 3)];
            $count = mt_rand(1, 12);

            $charges[] = [$amount, $interval, $count];
            $mrr->add(Money::of($amount, new Currency('HUF', 0)), $interval, $count);
        }

        [$numerator, $denominator] = exact_monthly($charges);

        $annual = (string) $mrr->annual(new Currency('HUF', 0))->amountMinor;
        $exact = bcmul($numerator, '12');

        $error = bcsub($exact, bcmul($annual, $denominator));
        $magnitude = bccomp($error, '0') < 0 ? bcmul($error, '-1') : $error;

        // Az évest a PONTOS összegből számoljuk, nem a kerekített haviból:
        // a 12 × kerekített út tizenkétszeres hibát vinne be.
        expect(bccomp(bcmul($magnitude, '2'), $denominator))->toBeLessThanOrEqual(
            0,
            "eset {$case}: az éves ütem a kerekített haviból jött",
        );
    }
});

it('a SORREND a véletlen eseteken sem számít', function () {
    mt_srand(20260919);

    $intervals = ['day', 'week', 'month', 'year'];

    foreach (range(1, 100) as $case) {
        $charges = [];

        foreach (range(1, mt_rand(2, 10)) as $i) {
            $charges[] = [mt_rand(-100_000, 100_000), $intervals[mt_rand(0, 3)], mt_rand(1, 12)];
        }

        $forward = new MonthlyRecurringRevenue;
        $shuffled = new MonthlyRecurringRevenue;

        foreach ($charges as [$amount, $interval, $count]) {
            $forward->add(Money::of($amount, new Currency('HUF', 0)), $interval, $count);
        }

        $order = $charges;
        shuffle($order);

        foreach ($order as [$amount, $interval, $count]) {
            $shuffled->add(Money::of($amount, new Currency('HUF', 0)), $interval, $count);
        }

        expect($shuffled->total(new Currency('HUF', 0))->amountMinor)
            ->toBe($forward->total(new Currency('HUF', 0))->amountMinor, "eset {$case}");
    }
});

it('a DÖNTETLEN irányát determinisztikus esetek is rögzítik', function () {
    // A véletlen sorozat háromszor talál döntetlent kétszáz esetből; ha egy
    // mag eltolódik, akár nullaszor. Az irány nem függhet a szerencsén —
    // különösen, mert a `Rounding::MODE` az EGÉSZ rendszerre `half_up`-ot ír
    // elő, és a sztornó szimmetriája ezen áll.
    foreach ([[1, 1], [3, 2], [-1, -1], [-3, -2]] as [$amount, $expected]) {
        $mrr = new MonthlyRecurringRevenue;
        $mrr->add(Money::of($amount, new Currency('HUF', 0)), 'month', 2);

        expect($mrr->total(new Currency('HUF', 0))->amountMinor)->toBe($expected);
    }
});

it('a tétel és a SZTORNÓJA kiüti egymást — KÜLÖN kerekítve is', function () {
    // Egy akkumulátorban a +1 és a −1 ugyanabba a nevező-kosárba kerül, és már
    // a kerekítés ELŐTT kioltja egymást: az a teszt minden kerekítési mód
    // mellett zöld lenne, és semmit nem mondana az irányról. Külön kerekítve
    // viszont a szimmetria valódi állítás: +1 és −1, összegük nulla. Csonkolás
    // mellett 0 és 0 — szintén nulla, de a DETERMINISZTIKUS döntetlen-tesztek
    // ott már elbuktak volna; itt az a kérdés, hogy a két irány TÜKÖRKÉPE
    // egymásnak.
    $credit = new MonthlyRecurringRevenue;
    $credit->add(Money::of(1, new Currency('HUF', 0)), 'month', 2);

    $reversal = new MonthlyRecurringRevenue;
    $reversal->add(Money::of(-1, new Currency('HUF', 0)), 'month', 2);

    $left = $credit->total(new Currency('HUF', 0))->amountMinor;
    $right = $reversal->total(new Currency('HUF', 0))->amountMinor;

    expect($left)->toBe(1)
        ->and($right)->toBe(-1)
        ->and($left + $right)->toBe(0);
});
