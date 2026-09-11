<?php

declare(strict_types=1);

use App\Modules\Catalog\Domain\Coupons\CouponApplier;
use App\Modules\Catalog\Domain\Coupons\CouponDuration;
use App\Modules\Catalog\Domain\Coupons\CouponNotApplicable;
use App\Modules\Catalog\Domain\Coupons\CouponTerms;
use App\Modules\Platform\Domain\Money\Currency;
use App\Modules\Platform\Domain\Money\Money;
use App\Modules\Platform\Domain\Money\Percentage;

beforeEach(function () {
    $this->applier = new CouponApplier;
    $this->huf = new Currency('HUF', 0);
    $this->eur = new Currency('EUR', 2);
});

function coupon_huf(int $minor): Money
{
    return Money::of($minor, new Currency('HUF', 0));
}

function percent_coupon(int $percent, CouponDuration $duration = CouponDuration::Once): CouponTerms
{
    return CouponTerms::percent('SAVE'.$percent, Percentage::fromPercent($percent), $duration);
}

it('a százalékos kupon a részösszegre számol', function () {
    $result = $this->applier->apply(coupon_huf(10_000), [percent_coupon(20)]);

    expect($result->discount->amountMinor)->toBe(2_000)
        ->and($result->total->amountMinor)->toBe(8_000);
});

it('az összegkupon a saját devizájában érvényes', function () {
    $coupon = CouponTerms::amount('MINUS1000', coupon_huf(1_000), CouponDuration::Once);

    expect($this->applier->apply(coupon_huf(10_000), [$coupon])->total->amountMinor)->toBe(9_000);
});

it('EUR kupon HUF előfizetésre nem alkalmazható', function () {
    // Az átváltás nem a kupon dolga: egy 10 EUR kedvezmény forintban attól
    // függne, mikor váltjuk át, és az összeg a bizonylaton fix.
    $coupon = CouponTerms::amount('EUR10', Money::of(1_000, $this->eur), CouponDuration::Once);

    expect(fn () => $this->applier->apply(coupon_huf(10_000), [$coupon]))
        ->toThrow(CouponNotApplicable::class);
});

it('a kedvezmény nem viszi negatívba az összeget', function () {
    $coupon = CouponTerms::amount('BIG', coupon_huf(50_000), CouponDuration::Once);

    $result = $this->applier->apply(coupon_huf(10_000), [$coupon]);

    expect($result->total->amountMinor)->toBe(0)
        // A kedvezmény annyi, amennyit ténylegesen levont — nem 50 000,
        // különben a jóváírás és a ledger nem záródna.
        ->and($result->discount->amountMinor)->toBe(10_000);
});

it('halmozás alapból tilos', function () {
    expect(fn () => $this->applier->apply(coupon_huf(10_000), [
        percent_coupon(20),
        CouponTerms::amount('MINUS1000', coupon_huf(1_000), CouponDuration::Once),
    ]))->toThrow(CouponNotApplicable::class);
});

it('halmozásnál a sorrend rögzített — előbb az összeg, aztán a százalék', function () {
    // A sorrend pénzben látszik: 10 000-ből előbb 1 000 levonás, majd 20%
    // a maradékra = 1 800. Fordítva 20% (2 000) + 1 000 = 3 000 lenne.
    $result = $this->applier->apply(coupon_huf(10_000), [
        percent_coupon(20)->stackable(),
        CouponTerms::amount('MINUS1000', coupon_huf(1_000), CouponDuration::Once)->stackable(),
    ]);

    expect($result->discount->amountMinor)->toBe(2_800)
        ->and($result->total->amountMinor)->toBe(7_200);
});

it('a megadott sorrend nem számít — a szabály dönt', function () {
    $amountFirst = $this->applier->apply(coupon_huf(10_000), [
        CouponTerms::amount('MINUS1000', coupon_huf(1_000), CouponDuration::Once)->stackable(),
        percent_coupon(20)->stackable(),
    ]);

    $percentFirst = $this->applier->apply(coupon_huf(10_000), [
        percent_coupon(20)->stackable(),
        CouponTerms::amount('MINUS1000', coupon_huf(1_000), CouponDuration::Once)->stackable(),
    ]);

    expect($amountFirst->discount->amountMinor)->toBe($percentFirst->discount->amountMinor);
});

it('egy nem halmozható kupon halmozhatók közé keveredve is tiltja a halmozást', function () {
    expect(fn () => $this->applier->apply(coupon_huf(10_000), [
        percent_coupon(20)->stackable(),
        CouponTerms::amount('SOLO', coupon_huf(1_000), CouponDuration::Once),
    ]))->toThrow(CouponNotApplicable::class);
});

it('a kedvezmény sorai külön állnak, nem egy nettó számban', function () {
    $result = $this->applier->apply(coupon_huf(10_000), [
        percent_coupon(20)->stackable(),
        CouponTerms::amount('MINUS1000', coupon_huf(1_000), CouponDuration::Once)->stackable(),
    ]);

    // Két alkalmazás, két sor: a bizonylaton látszania kell, melyik kupon
    // mennyit vitt.
    expect($result->lines)->toHaveCount(2)
        ->and($result->lines[0]->code)->toBe('MINUS1000')
        ->and($result->lines[0]->amount->amountMinor)->toBe(1_000)
        ->and($result->lines[1]->code)->toBe('SAVE20')
        ->and($result->lines[1]->amount->amountMinor)->toBe(1_800);
});

it('kupon nélkül a részösszeg változatlan', function () {
    $result = $this->applier->apply(coupon_huf(10_000), []);

    expect($result->total->amountMinor)->toBe(10_000)
        ->and($result->discount->isZero())->toBeTrue()
        ->and($result->lines)->toBe([]);
});

it('a százalékos kedvezmény kerekítése egyszer történik', function () {
    // 33% a 3333-ból: 1099,89 → 1100. Egy kerekítés, nem kettő.
    $result = $this->applier->apply(coupon_huf(3_333), [percent_coupon(33)]);

    expect($result->discount->amountMinor)->toBe(1_100)
        ->and($result->total->amountMinor)->toBe(2_233)
        ->and($result->discount->plus($result->total)->amountMinor)->toBe(3_333);
});

it('a százalékos kedvezmény összege független referenciával is stimmel', function () {
    // A „kedvezmény + maradék = részösszeg" állítás önmagában tautológia: a
    // kettő konstrukció szerint egymás komplementere, tehát akkor is teljesül,
    // ha a százalékszámítás teljesen rossz. Itt bcmath-tal, a kódtól
    // függetlenül számoljuk ki, mennyinek kell lennie — nullától elfelé
    // kerekítve, ahogy az ADR 0001 rögzíti.
    mt_srand(20260913);

    for ($i = 0; $i < 1_000; $i++) {
        $minor = mt_rand(0, 10_000_000);
        $percent = mt_rand(1, 100);

        $exact = bcdiv(bcmul((string) $minor, (string) $percent, 4), '100', 4);
        $expected = (int) bcadd($exact, bccomp($exact, '0', 4) >= 0 ? '0.5' : '-0.5', 0);

        $result = $this->applier->apply(coupon_huf($minor), [percent_coupon($percent)]);

        expect($result->discount->amountMinor)->toBe($expected)
            ->and($result->total->amountMinor)->toBe($minor - $expected);
    }
});

it('a kedvezmény monoton nő a százalékkal', function () {
    // Egy második, olcsó invariáns: 10% soha nem vihet többet, mint 20%
    // ugyanazon az összegen.
    mt_srand(20260914);

    for ($i = 0; $i < 200; $i++) {
        $subtotal = coupon_huf(mt_rand(1, 1_000_000));

        expect($this->applier->apply($subtotal, [percent_coupon(10)])->discount->amountMinor)
            ->toBeLessThanOrEqual($this->applier->apply($subtotal, [percent_coupon(20)])->discount->amountMinor);
    }
});

it('a nulla részösszegre a kedvezmény nulla', function () {
    $result = $this->applier->apply(coupon_huf(0), [percent_coupon(50)]);

    expect($result->discount->amountMinor)->toBe(0)->and($result->total->amountMinor)->toBe(0);
});

it('a kupon időtartama elkíséri az alkalmazást', function () {
    $once = percent_coupon(20, CouponDuration::Once);
    $repeating = CouponTerms::percent('REP3', Percentage::fromPercent(10), CouponDuration::Repeating, 3);
    $forever = percent_coupon(15, CouponDuration::Forever);

    expect($once->periodsRemainingAfterFirstUse())->toBe(0)
        ->and($repeating->periodsRemainingAfterFirstUse())->toBe(2)
        // A forever nem szám: nincs olyan periódus, ami után lejárna.
        ->and($forever->periodsRemainingAfterFirstUse())->toBeNull();
});

it('a repeating kupon periódusszám nélkül nincs értelmezve', function () {
    expect(fn () => CouponTerms::percent('REP', Percentage::fromPercent(10), CouponDuration::Repeating))
        ->toThrow(InvalidArgumentException::class);
});

it('a százalék nem lehet nulla vagy száz fölött', function () {
    expect(fn () => CouponTerms::percent('ZERO', Percentage::zero(), CouponDuration::Once))
        ->toThrow(InvalidArgumentException::class)
        ->and(fn () => CouponTerms::percent('OVER', Percentage::fromPercent(101), CouponDuration::Once))
        ->toThrow(InvalidArgumentException::class);
});

it('két százalékos kupon sorrendje nem a hívón múlik', function () {
    // Ezek valódi számok: 1002-ből 5% és 25% egymás után 288 vagy 289,
    // attól függően, melyik megy előbb. A sorok felosztása pedig akkor is
    // eltér, ha a végösszeg történetesen egyezik — és a jóváírás meg a vita
    // ezekből a sorokból megy.
    $five = CouponTerms::percent('AAA5', Percentage::fromPercent(5), CouponDuration::Once)->stackable();
    $twentyFive = CouponTerms::percent('BBB25', Percentage::fromPercent(25), CouponDuration::Once)->stackable();

    $oneWay = $this->applier->apply(coupon_huf(1_002), [$five, $twentyFive]);
    $otherWay = $this->applier->apply(coupon_huf(1_002), [$twentyFive, $five]);

    expect($oneWay->discount->amountMinor)->toBe($otherWay->discount->amountMinor)
        ->and(array_map(fn ($line) => [$line->code, $line->amount->amountMinor], $oneWay->lines))
        ->toBe(array_map(fn ($line) => [$line->code, $line->amount->amountMinor], $otherWay->lines));
});

it('a halmozott kedvezmény összege független referenciával is stimmel', function () {
    // A kétszeres kerekítés tudatos döntés (minden kedvezmény valós levonás
    // valós összegből), de eddig nem volt rá teszt: az egyetlen halmozott
    // példa pont osztható volt, tehát kerekítés nem is történt benne. Ez a
    // referencia kívülről, bcmath-tal követi a szekvenciális alkalmazást.
    mt_srand(20260915);

    $round = function (string $exact): int {
        return (int) bcadd($exact, bccomp($exact, '0', 4) >= 0 ? '0.5' : '-0.5', 0);
    };

    for ($i = 0; $i < 500; $i++) {
        $minor = mt_rand(1, 1_000_000);
        $amountOff = mt_rand(1, 1_000);
        $percent = mt_rand(1, 90);

        $afterAmount = max(0, $minor - $amountOff);
        $percentCut = $round(bcdiv(bcmul((string) $afterAmount, (string) $percent, 4), '100', 4));

        $result = $this->applier->apply(coupon_huf($minor), [
            CouponTerms::amount('AAA', coupon_huf($amountOff), CouponDuration::Once)->stackable(),
            CouponTerms::percent('BBB', Percentage::fromPercent($percent), CouponDuration::Once)->stackable(),
        ]);

        expect($result->total->amountMinor)->toBe($afterAmount - $percentCut)
            ->and($result->discount->amountMinor)->toBe(min($minor, $amountOff) + $percentCut);
    }
});

it('negatív részösszegre nem ad kedvezményt', function () {
    expect(fn () => $this->applier->apply(coupon_huf(-1_000), [percent_coupon(20)]))
        ->toThrow(InvalidArgumentException::class);
});
