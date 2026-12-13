<?php

declare(strict_types=1);

use App\Modules\Billing\Domain\Proration\ProrationCalculator;
use App\Modules\Billing\Domain\Proration\ProrationLineKind;
use App\Modules\Platform\Domain\Money\Currency;
use App\Modules\Platform\Domain\Money\Money;
use App\Modules\Subscriptions\Domain\Period;
use Illuminate\Support\Carbon;

/*
 * A quantity-only change (v1.33.0): the same unit price on both sides, the
 * seats moved. Property-based over a seeded generator — the same cases every
 * run, so a failure is a case to read, not a flake. Money stays integer minor
 * units throughout.
 */
beforeEach(function () {
    $this->calculator = new ProrationCalculator;
    $this->period = new Period(
        Carbon::parse('2026-03-01T00:00:00', 'Europe/Budapest')->utc(),
        Carbon::parse('2026-04-01T00:00:00', 'Europe/Budapest')->utc(),
    );
});

/**
 * @return iterable<array{0: Currency, 1: int, 2: int, 3: int, 4: int}> currency, unit, old, new, day offset
 */
function seat_change_cases(): iterable
{
    mt_srand(20261213);
    $currencies = [new Currency('HUF', 0), new Currency('EUR', 2), new Currency('USD', 2)];

    for ($i = 0; $i < 400; $i++) {
        $old = mt_rand(1, 500);
        $new = mt_rand(1, 500);

        yield [$currencies[$i % 3], mt_rand(1, 5_000_000), $old, $new, mt_rand(0, 30)];
    }
}

it('a két sor egész minor egység, a jóváírás a régi, a terhelés az új férőhelyszámra szól — nem lépik túl a teljes periódusdíjat', function () {
    foreach (seat_change_cases() as [$currency, $unit, $old, $new, $day]) {
        if ($old === $new) {
            continue;
        }

        $oldAmount = Money::of($unit, $currency)->times($old);
        $newAmount = Money::of($unit, $currency)->times($new);

        $result = $this->calculator->planChange(
            period: $this->period,
            changeAt: $this->period->start->copy()->addDays($day)->addHours(3),
            oldAmount: $oldAmount,
            newAmount: $newAmount,
            timezone: 'Europe/Budapest',
            oldQuantity: $old,
            newQuantity: $new,
        );

        expect($result->lines)->toHaveCount(2);

        [$credit, $debit] = $result->lines;

        expect($credit->kind)->toBe(ProrationLineKind::Credit)
            ->and($debit->kind)->toBe(ProrationLineKind::Debit)
            ->and($credit->quantity)->toBe($old)
            ->and($debit->quantity)->toBe($new)
            ->and($credit->amount->amountMinor)->toBeLessThanOrEqual(0)
            ->and($debit->amount->amountMinor)->toBeGreaterThanOrEqual(0)
            // Never more than the whole period's fee on either side.
            ->and(-$credit->amount->amountMinor)->toBeLessThanOrEqual($oldAmount->amountMinor)
            ->and($debit->amount->amountMinor)->toBeLessThanOrEqual($newAmount->amountMinor)
            // The net is the plain sum of the two lines: nothing invented.
            ->and($result->net()->amountMinor)->toBe($credit->amount->amountMinor + $debit->amount->amountMinor);
    }
});

it('több férőhely sosem ad negatív nettót, kevesebb sosem pozitívat', function () {
    foreach (seat_change_cases() as [$currency, $unit, $old, $new, $day]) {
        if ($old === $new) {
            continue;
        }

        $net = $this->calculator->planChange(
            period: $this->period,
            changeAt: $this->period->start->copy()->addDays($day)->addHours(3),
            oldAmount: Money::of($unit, $currency)->times($old),
            newAmount: Money::of($unit, $currency)->times($new),
            timezone: 'Europe/Budapest',
            oldQuantity: $old,
            newQuantity: $new,
        )->net()->amountMinor;

        $new > $old ? expect($net)->toBeGreaterThanOrEqual(0) : expect($net)->toBeLessThanOrEqual(0);
    }
});

it('a periódus legelején a nettó pontosan az egységár szorozva a különbséggel — kerekítés nélkül', function () {
    foreach (seat_change_cases() as [$currency, $unit, $old, $new]) {
        if ($old === $new) {
            continue;
        }

        $net = $this->calculator->planChange(
            period: $this->period,
            changeAt: $this->period->start,
            oldAmount: Money::of($unit, $currency)->times($old),
            newAmount: Money::of($unit, $currency)->times($new),
            timezone: 'Europe/Budapest',
            oldQuantity: $old,
            newQuantity: $new,
        )->net()->amountMinor;

        expect($net)->toBe($unit * ($new - $old));
    }
});

it('a periódus legvégén nincs mit arányosítani', function () {
    $currency = new Currency('HUF', 0);

    $result = $this->calculator->planChange(
        period: $this->period,
        changeAt: $this->period->end,
        oldAmount: Money::of(2_000, $currency)->times(3),
        newAmount: Money::of(2_000, $currency)->times(5),
        timezone: 'Europe/Budapest',
        oldQuantity: 3,
        newQuantity: 5,
    );

    expect($result->lines)->toBe([]);
});
