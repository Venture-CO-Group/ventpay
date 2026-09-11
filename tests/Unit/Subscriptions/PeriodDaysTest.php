<?php

declare(strict_types=1);

use App\Modules\Subscriptions\Domain\Period;
use Illuminate\Support\Carbon;

/**
 * A napok száma arányosítási szorzó lesz (M1.3), tehát pénz. Az óraátállításon
 * átívelő periódus 23 vagy 25 órás napot tartalmaz, és az eltelt órák
 * osztásából naptári nap nem lesz.
 */
it('a naptári napokat számolja, nem az eltelt órákat', function () {
    // 2026 márciusa Budapesten 31 naptári nap, de csak 30 nap és 23 óra.
    $period = new Period(
        Carbon::parse('2026-03-01T00:00:00', 'Europe/Budapest')->utc(),
        Carbon::parse('2026-04-01T00:00:00', 'Europe/Budapest')->utc(),
    );

    expect($period->days('Europe/Budapest'))->toBe(31);
});

it('az őszi átállításnál sem számol többet', function () {
    // 2026 októbere 31 naptári nap, de 31 nap és egy óra.
    $period = new Period(
        Carbon::parse('2026-10-01T00:00:00', 'Europe/Budapest')->utc(),
        Carbon::parse('2026-11-01T00:00:00', 'Europe/Budapest')->utc(),
    );

    expect($period->days('Europe/Budapest'))->toBe(31);
});

it('a hónap közepén induló periódus is naptári napokban mérődik', function () {
    $period = new Period(
        Carbon::parse('2026-03-29T03:30:00', 'Europe/Budapest')->utc(),
        Carbon::parse('2026-04-29T03:30:00', 'Europe/Budapest')->utc(),
    );

    expect($period->days('Europe/Budapest'))->toBe(31);
});

it('a februári periódus 28 vagy 29 nap', function () {
    expect((new Period(
        Carbon::parse('2026-02-01T00:00:00Z'),
        Carbon::parse('2026-03-01T00:00:00Z'),
    ))->days('UTC'))->toBe(28)
        ->and((new Period(
            Carbon::parse('2028-02-01T00:00:00Z'),
            Carbon::parse('2028-03-01T00:00:00Z'),
        ))->days('UTC'))->toBe(29);
});

it('a periódus tartalmazza a kezdetét, a végét nem', function () {
    // Fél-nyílt: enélkül a szomszédos periódusok vagy átfednek, vagy hagynak
    // egy másodpercet, amit senki nem számláz.
    $period = new Period(Carbon::parse('2026-03-01T00:00:00Z'), Carbon::parse('2026-04-01T00:00:00Z'));

    expect($period->contains(Carbon::parse('2026-03-01T00:00:00Z')))->toBeTrue()
        ->and($period->contains(Carbon::parse('2026-03-31T23:59:59Z')))->toBeTrue()
        ->and($period->contains(Carbon::parse('2026-04-01T00:00:00Z')))->toBeFalse();
});
