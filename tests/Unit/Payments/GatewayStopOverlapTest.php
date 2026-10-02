<?php

declare(strict_types=1);

use App\Modules\Payments\Domain\GatewayStopOverlap;
use App\Modules\Payments\Domain\StopInterval;
use Illuminate\Support\Carbon;

/**
 * `.claude/rules/testing.md`: property-based test, mandatory for time/money
 * calculation code (HUMAN-QUEUE #95 e).
 *
 * `GatewayStopOverlap::stoppedSecondsBetween()` is the ONE shared piece of
 * arithmetic behind both (b) the resumed gateway's extended first-charge
 * window and (e) the dunning ladder's excluded stopped time: how much of
 * `[from, to]` falls inside any stop interval, merging overlapping intervals
 * so they are not double-counted, clamping an open (`resumedAt === null`)
 * interval to `to`.
 */
it('tetszőleges sorrendű, nyitott és átfedő leállási intervallumokon ugyanazt adja, mint egy perc-pontos brute-force oracle', function () {
    mt_srand(20261001);

    $base = Carbon::parse('2026-01-01T00:00:00Z');
    $horizon = 2_000; // minutes

    foreach (range(1, 300) as $case) {
        $mask = array_fill(0, $horizon, false);
        $intervals = [];

        // NOT `range(1, mt_rand(0, 5))` (PR #101 review, NIT): `range(1, 0)`
        // is `[1, 0]` in PHP — two elements, counting DOWN — not an empty
        // list, so a drawn `0` silently ran the body twice instead of zero
        // times, and the "no intervals at all" case this test claims to
        // cover never actually happened.
        $intervalCount = mt_rand(0, 5);

        for ($i = 0; $i < $intervalCount; $i++) {
            $start = mt_rand(0, $horizon - 1);
            $open = mt_rand(0, 4) === 0;
            $end = $open ? null : mt_rand($start, $horizon - 1);

            $intervals[] = new StopInterval(
                $base->copy()->addMinutes($start),
                $end === null ? null : $base->copy()->addMinutes($end),
            );

            for ($m = $start; $m < ($end ?? $horizon); $m++) {
                $mask[$m] = true;
            }
        }

        // "Intervals in any order" — the function must not depend on the
        // caller having sorted them.
        shuffle($intervals);

        $fromMinute = mt_rand(0, $horizon - 1);
        $toMinute = mt_rand($fromMinute, $horizon - 1);

        $expectedMinutes = 0;

        for ($m = $fromMinute; $m < $toMinute; $m++) {
            if ($mask[$m]) {
                $expectedMinutes++;
            }
        }

        $actual = GatewayStopOverlap::stoppedSecondsBetween(
            $base->copy()->addMinutes($fromMinute),
            $base->copy()->addMinutes($toMinute),
            $intervals,
        );

        expect($actual)->toBe($expectedMinutes * 60, "case {$case}");
    }
});

it('nincs intervallum esetén nulla', function () {
    $from = Carbon::parse('2026-01-01T00:00:00Z');
    $to = Carbon::parse('2026-01-02T00:00:00Z');

    expect(GatewayStopOverlap::stoppedSecondsBetween($from, $to, []))->toBe(0);
});

it('fordított ablakon (to <= from) nulla, nem negatív', function () {
    $from = Carbon::parse('2026-01-02T00:00:00Z');
    $to = Carbon::parse('2026-01-01T00:00:00Z');
    $intervals = [new StopInterval(Carbon::parse('2026-01-01T00:00:00Z'), Carbon::parse('2026-01-03T00:00:00Z'))];

    expect(GatewayStopOverlap::stoppedSecondsBetween($from, $to, $intervals))->toBe(0);
});

it('egy teljesen kívül eső intervallum nem számít', function () {
    $from = Carbon::parse('2026-02-01T00:00:00Z');
    $to = Carbon::parse('2026-02-02T00:00:00Z');
    $intervals = [new StopInterval(Carbon::parse('2026-01-01T00:00:00Z'), Carbon::parse('2026-01-02T00:00:00Z'))];

    expect(GatewayStopOverlap::stoppedSecondsBetween($from, $to, $intervals))->toBe(0);
});

it('egy teljesen belül eső intervallum a teljes hosszával számít', function () {
    $from = Carbon::parse('2026-01-01T00:00:00Z');
    $to = Carbon::parse('2026-01-10T00:00:00Z');
    $intervals = [new StopInterval(Carbon::parse('2026-01-03T00:00:00Z'), Carbon::parse('2026-01-05T00:00:00Z'))];

    expect(GatewayStopOverlap::stoppedSecondsBetween($from, $to, $intervals))->toBe(2 * 86_400);
});

it('a nyitott intervallum az ablak végéhez simul, nem tovább', function () {
    $from = Carbon::parse('2026-01-01T00:00:00Z');
    $to = Carbon::parse('2026-01-05T00:00:00Z');
    $intervals = [new StopInterval(Carbon::parse('2026-01-03T00:00:00Z'), null)];

    expect(GatewayStopOverlap::stoppedSecondsBetween($from, $to, $intervals))->toBe(2 * 86_400);
});

it('átfedő intervallumok nem duplázódnak', function () {
    $from = Carbon::parse('2026-01-01T00:00:00Z');
    $to = Carbon::parse('2026-01-10T00:00:00Z');
    $intervals = [
        new StopInterval(Carbon::parse('2026-01-03T00:00:00Z'), Carbon::parse('2026-01-06T00:00:00Z')),
        new StopInterval(Carbon::parse('2026-01-05T00:00:00Z'), Carbon::parse('2026-01-07T00:00:00Z')),
    ];

    // 03→07, nem 03→06 + 05→07 (ami 5 nap volna).
    expect(GatewayStopOverlap::stoppedSecondsBetween($from, $to, $intervals))->toBe(4 * 86_400);
});
