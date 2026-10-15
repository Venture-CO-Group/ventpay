<?php

declare(strict_types=1);

use App\Modules\Billing\Domain\Documents\SupplyDate;
use Illuminate\Support\Carbon;

/**
 * A teljesítés napja (#119 d, tulajdonosi döntés 2026-10-15): a periódus utolsó
 * napja és a kiállítás napja közül a KORÁBBI, a bérlő naptárában.
 */
it('utólag a periódus utolsó napja — a kiállítás későbbi', function () {
    expect(SupplyDate::of(
        Carbon::parse('2026-08-01T00:00:00+02:00'),
        'Europe/Budapest',
        Carbon::parse('2026-08-03T09:00:00+02:00'),
    ))->toBe('2026-07-31');
});

it('előre a kiállítás napja — a periódus vége egy hónappal később van', function () {
    expect(SupplyDate::of(
        Carbon::parse('2026-11-10T00:00:00+01:00'),
        'Europe/Budapest',
        Carbon::parse('2026-10-10T08:00:00+02:00'),
    ))->toBe('2026-10-10');
});

it('a nap a bérlőé, nem az UTC-é', function () {
    // UTC-ben még 9-e, Budapesten már 10-e.
    expect(SupplyDate::of(
        Carbon::parse('2026-11-09T23:00:00Z'),
        'Europe/Budapest',
        Carbon::parse('2026-10-09T22:30:00Z'),
    ))->toBe('2026-10-10');
});

it('bármely sorrendben a korábbi nap — soha nem a periódus vége után, és soha nem a kiállítás után', function () {
    mt_srand(20261015);

    for ($i = 0; $i < 500; $i++) {
        $end = Carbon::parse('2026-01-01T00:00:00Z')->addMinutes(mt_rand(0, 60 * 24 * 400));
        $raised = Carbon::parse('2026-01-01T00:00:00Z')->addMinutes(mt_rand(0, 60 * 24 * 400));
        $day = SupplyDate::of($end, 'Europe/Budapest', $raised);

        expect($day <= $end->copy()->subSecond()->setTimezone('Europe/Budapest')->toDateString())->toBeTrue()
            ->and($day <= $raised->copy()->setTimezone('Europe/Budapest')->toDateString())->toBeTrue();
    }
});
