<?php

declare(strict_types=1);

use App\Modules\Payments\Domain\MerchantPayment\PlatformFeeExceedsCharge;
use App\Modules\Payments\Domain\MerchantPayment\PlatformFeeRefund;
use App\Modules\Payments\Domain\MerchantPayment\PlatformFeeSchedule;
use App\Modules\Platform\Domain\Money\Currency;
use App\Modules\Platform\Domain\Money\CurrencyMismatch;
use App\Modules\Platform\Domain\Money\Money;

/**
 * ADR 0012 2.: a platformdíj = `fixed` + az összeg `percent_bps`-e, EGY
 * kerekítéssel, lefelé, és szigorúan kisebb a terhelésnél. A díj-visszatérítés
 * a még vissza nem térített díjat largest remainder módszerrel osztja a mostani
 * visszatérítés és a még vissza nem térített összeg között — így a részek
 * összege teljes visszatérítésnél bitre a díj, és egy már rögzített rész soha
 * nem változik.
 *
 * `.claude/rules/money.md`: pénzt számoló kódra property-based teszt
 * kötelező. Fix maggal, hogy a bukás reprodukálható legyen. Az állítások a
 * kerekítés DEFINÍCIÓJA pontos egész aritmetikával, nem egy második
 * implementáció.
 */
function fee_huf(): Currency
{
    return new Currency('HUF', 0);
}

function fee_eur(): Currency
{
    return new Currency('EUR', 2);
}

it('a díj nélküli beállítás 0-t ad, és a díj ilyenkor nem kerül a szolgáltatóhoz', function () {
    $schedule = PlatformFeeSchedule::none(fee_huf());

    expect($schedule->feeFor(Money::of(17_500, fee_huf()))->isZero())->toBeTrue()
        ->and($schedule->isNone())->toBeTrue();
});

it('példák: fix + százalék, egy kerekítés lefelé', function (int $bps, int $fixed, int $amount, int $fee) {
    $schedule = PlatformFeeSchedule::of($bps, Money::of($fixed, fee_eur()));

    expect($schedule->feeFor(Money::of($amount, fee_eur()))->amountMinor)->toBe($fee);
})->with([
    'csak százalék, kerek' => [250, 0, 10_000, 250],
    'csak százalék, lefelé' => [250, 0, 10_039, 250],
    'fix + százalék' => [150, 25, 2_000, 55],
    'csak fix' => [0, 30, 1_000, 30],
    'a lefelé kerekítés nem fél-felfelé' => [5_000, 0, 3, 1],
]);

it('a díj szigorúan kisebb a terhelésnél — egyenlő vagy nagyobb díj hiba, nem csonkítás', function (int $bps, int $fixed, int $amount) {
    expect(fn () => PlatformFeeSchedule::of($bps, Money::of($fixed, fee_huf()))->feeFor(Money::of($amount, fee_huf())))
        ->toThrow(PlatformFeeExceedsCharge::class);
})->with([
    'a fix eléri az összeget' => [0, 500, 500],
    'a fix meghaladja' => [0, 501, 500],
    'fix + százalék együtt éri el' => [5_000, 250, 500],
]);

it('rossz beállítás hangosan elszáll: negatív díj, 100% vagy több, más pénznemű összeg', function () {
    expect(fn () => PlatformFeeSchedule::of(-1, Money::zero(fee_huf())))->toThrow(InvalidArgumentException::class)
        ->and(fn () => PlatformFeeSchedule::of(10_000, Money::zero(fee_huf())))->toThrow(InvalidArgumentException::class)
        ->and(fn () => PlatformFeeSchedule::of(0, Money::of(-1, fee_huf())))->toThrow(InvalidArgumentException::class)
        ->and(fn () => PlatformFeeSchedule::of(100, Money::zero(fee_huf()))->feeFor(Money::of(1_000, fee_eur())))
        ->toThrow(CurrencyMismatch::class)
        ->and(fn () => PlatformFeeSchedule::none(fee_huf())->feeFor(Money::zero(fee_huf())))->toThrow(InvalidArgumentException::class);
});

it('property: a díj a pontos érték lefelé kerekítése, egyetlen kerekítéssel, és kisebb az összegnél', function () {
    mt_srand(20261211);

    foreach (range(1, 2_000) as $case) {
        $amount = mt_rand(1, 1_000_000_000);
        $bps = mt_rand(0, 9_999);
        $fixed = mt_rand(0, 5) === 0 ? 0 : mt_rand(0, 10_000);

        $schedule = PlatformFeeSchedule::of($bps, Money::of($fixed, fee_huf()));

        // A pontos százalékos rész: amount·bps / 10000. A válasz r akkor és
        // csak akkor a lefelé kerekítése, ha 0 ≤ amount·bps − r·10000 < 10000.
        $exactNumerator = bcmul((string) $amount, (string) $bps);

        try {
            $fee = $schedule->feeFor(Money::of($amount, fee_huf()))->amountMinor;
        } catch (PlatformFeeExceedsCharge) {
            $floor = bcdiv($exactNumerator, '10000', 0);
            expect(bccomp(bcadd($floor, (string) $fixed), (string) $amount))->toBeGreaterThanOrEqual(0, "eset {$case}: indokolatlan elutasítás");

            continue;
        }

        $percentPart = $fee - $fixed;
        $residue = bcsub($exactNumerator, bcmul((string) $percentPart, '10000'));

        expect(bccomp($residue, '0'))->toBeGreaterThanOrEqual(0, "eset {$case}: felfelé kerekített")
            ->and(bccomp($residue, '10000'))->toBeLessThan(0, "eset {$case}: egynél több egységgel lefelé (köztes kerekítés)")
            ->and($fee)->toBeLessThan($amount, "eset {$case}: a díj nem kisebb a terhelésnél")
            ->and($fee)->toBeGreaterThanOrEqual(0);
    }
});

it('nagy összegnél sincs túlcsordulás és float', function () {
    $fee = PlatformFeeSchedule::of(9_999, Money::zero(fee_huf()))->feeFor(Money::of(PHP_INT_MAX, fee_huf()));

    expect($fee->amountMinor)->toBeInt()
        ->and($fee->amountMinor)->toBe((int) bcdiv(bcmul((string) PHP_INT_MAX, '9999'), '10000', 0));
});

it('a díj-visszatérítés példái: arányos, és az utolsó rész kiegészít a teljes díjra', function () {
    $fee = Money::of(100, fee_huf());
    $amount = Money::of(30_000, fee_huf());

    $first = PlatformFeeRefund::share($fee, $amount, Money::zero(fee_huf()), Money::zero(fee_huf()), Money::of(10_000, fee_huf()));
    $second = PlatformFeeRefund::share($fee, $amount, Money::of(10_000, fee_huf()), $first, Money::of(10_000, fee_huf()));
    $third = PlatformFeeRefund::share($fee, $amount, Money::of(20_000, fee_huf()), $first->plus($second), Money::of(10_000, fee_huf()));

    expect([$first->amountMinor, $second->amountMinor, $third->amountMinor])->toBe([33, 34, 33])
        ->and($first->plus($second)->plus($third)->amountMinor)->toBe(100);
});

it('a díj-visszatérítés elutasítja a lehetetlent: a terhelésnél többet, a díjnál többet, a nem pozitív visszatérítést', function () {
    $fee = Money::of(100, fee_huf());
    $amount = Money::of(1_000, fee_huf());

    expect(fn () => PlatformFeeRefund::share($fee, $amount, Money::of(900, fee_huf()), Money::zero(fee_huf()), Money::of(101, fee_huf())))
        ->toThrow(InvalidArgumentException::class)
        ->and(fn () => PlatformFeeRefund::share($fee, $amount, Money::zero(fee_huf()), Money::of(101, fee_huf()), Money::of(1, fee_huf())))
        ->toThrow(InvalidArgumentException::class)
        ->and(fn () => PlatformFeeRefund::share($fee, $amount, Money::zero(fee_huf()), Money::zero(fee_huf()), Money::zero(fee_huf())))
        ->toThrow(InvalidArgumentException::class)
        ->and(fn () => PlatformFeeRefund::share($fee, $amount, Money::zero(fee_huf()), Money::zero(fee_huf()), Money::of(1, fee_eur())))
        ->toThrow(CurrencyMismatch::class);
});

it('property: részleges visszatérítések sorozatán a díjrészek összege soha nem lépi túl a díjat, teljes visszatérítésnél BITRE a díj', function () {
    mt_srand(20261212);

    foreach (range(1, 1_000) as $case) {
        $amountMinor = mt_rand(2, 5_000_000);
        $feeMinor = mt_rand(0, $amountMinor - 1);
        $fee = Money::of($feeMinor, fee_huf());
        $amount = Money::of($amountMinor, fee_huf());

        $refunded = Money::zero(fee_huf());
        $feeRefunded = Money::zero(fee_huf());
        $fullyRefund = mt_rand(0, 1) === 1;
        $steps = mt_rand(1, 8);

        for ($step = 1; $step <= $steps; $step++) {
            $left = $amountMinor - $refunded->amountMinor;

            if ($left === 0) {
                break;
            }

            $refund = ($step === $steps && $fullyRefund) ? $left : mt_rand(1, $left);

            $part = PlatformFeeRefund::share($fee, $amount, $refunded, $feeRefunded, Money::of($refund, fee_huf()));

            // A rész a visszatérítéssel arányos díj ± 1 egység: a largest
            // remainder egyetlen kerekítése, nem halmozódó csúszás. Pontosan:
            // |part·L − remainingFee·refund| < L, ahol L a még vissza nem
            // térített összeg (a maradék díjat osztjuk a maradék összeg szerint).
            $remainingFee = $feeMinor - $feeRefunded->amountMinor;
            $deviation = bcsub(bcmul((string) $part->amountMinor, (string) $left), bcmul((string) $remainingFee, (string) $refund));

            expect($part->amountMinor)->toBeGreaterThanOrEqual(0, "eset {$case}/{$step}: negatív rész")
                ->and(bccomp(ltrim($deviation, '-'), (string) $left))->toBeLessThan(0, "eset {$case}/{$step}: nem arányos");

            $refunded = $refunded->plus(Money::of($refund, fee_huf()));
            $feeRefunded = $feeRefunded->plus($part);

            expect($feeRefunded->amountMinor)->toBeLessThanOrEqual($feeMinor, "eset {$case}/{$step}: a díjnál több ment vissza");
        }

        if ($refunded->amountMinor === $amountMinor) {
            expect($feeRefunded->amountMinor)->toBe($feeMinor, "eset {$case}: teljes visszatérítésnél nem bitre a díj");
        }
    }
});

it('property: ugyanaz a bemenet mindig ugyanazt a részt adja (determinisztikus)', function () {
    mt_srand(7);

    foreach (range(1, 200) as $case) {
        $amount = mt_rand(2, 1_000_000);
        $fee = mt_rand(0, $amount - 1);
        $refund = mt_rand(1, $amount);
        $args = [Money::of($fee, fee_huf()), Money::of($amount, fee_huf()), Money::zero(fee_huf()), Money::zero(fee_huf()), Money::of($refund, fee_huf())];

        expect(PlatformFeeRefund::share(...$args)->amountMinor)->toBe(PlatformFeeRefund::share(...$args)->amountMinor);
    }
});

it('property: ha részleges visszatérítések visszajönnek (failed), a díjrészük kiesik, és a végén a teljes visszatérítés díjrészei mégis BITRE a díjat adják', function () {
    mt_srand(20261213);

    foreach (range(1, 500) as $case) {
        $amountMinor = mt_rand(2, 2_000_000);
        $feeMinor = mt_rand(0, $amountMinor - 1);
        $fee = Money::of($feeMinor, fee_huf());
        $amount = Money::of($amountMinor, fee_huf());

        /** @var list<array{int, int}> $counting [amount, fee share] of the refunds that count */
        $counting = [];

        for ($step = 0; $step < 12; $step++) {
            $refunded = array_sum(array_column($counting, 0));
            $feeRefunded = array_sum(array_column($counting, 1));
            $left = $amountMinor - $refunded;

            if ($left === 0) {
                break;
            }

            $refund = $step === 11 ? $left : mt_rand(1, $left);
            $part = PlatformFeeRefund::share($fee, $amount, Money::of($refunded, fee_huf()), Money::of($feeRefunded, fee_huf()), Money::of($refund, fee_huf()))->amountMinor;
            $counting[] = [$refund, $part];

            // Egy korábbi visszatérítés visszajön: a sorban marad, de nem számít.
            if (count($counting) > 1 && mt_rand(0, 3) === 0) {
                array_splice($counting, mt_rand(0, count($counting) - 1), 1);
            }

            expect(array_sum(array_column($counting, 1)))->toBeLessThanOrEqual($feeMinor, "eset {$case}/{$step}");
        }

        // A maradék visszatérítése: a díjrészek összege bitre a díj.
        $refunded = array_sum(array_column($counting, 0));
        $feeRefunded = array_sum(array_column($counting, 1));

        if ($refunded < $amountMinor) {
            $feeRefunded += PlatformFeeRefund::share($fee, $amount, Money::of($refunded, fee_huf()), Money::of($feeRefunded, fee_huf()), Money::of($amountMinor - $refunded, fee_huf()))->amountMinor;
        }

        expect($feeRefunded)->toBe($feeMinor, "eset {$case}: teljes visszatérítés után nem bitre a díj");
    }
});
