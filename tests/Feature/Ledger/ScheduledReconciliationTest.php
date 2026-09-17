<?php

declare(strict_types=1);

use Illuminate\Console\Scheduling\Schedule;

/**
 * Az ütemezett bejegyzés — az egyetlen a készletben, amit teszt őriz.
 *
 * A napi rekonciliáció `->skip()`-el, amíg nincs éles fizetés: a Null driver nem
 * tud főkönyvet jelenteni, tehát a parancs hibával állna meg minden éjjel, és
 * egy örökké piros job azt tanítja az üzemeltetőnek, hogy ne nézze — pont azt a
 * jobot, aminek a pirosa a legtöbbet fogja érni.
 *
 * A predikátumban viszont EGY felkiáltójel a különbség aközött, hogy a
 * rekonciliáció a kapcsoló felbillentése után fut, és aközött, hogy **soha
 * többé nem fut**. Az utóbbit semmi nem venné észre: egy job, ami nem fut, nem
 * ír hibát. Ezért van rá teszt, holott a repóban egyetlen másik ütemezett
 * bejegyzésre sincs.
 */
function reconcile_event(): object
{
    foreach (app(Schedule::class)->events() as $event) {
        if (str_contains($event->command ?? '', 'ventpay:reconcile')) {
            return $event;
        }
    }

    throw new RuntimeException('A ventpay:reconcile nincs ütemezve.');
}

it('ÉLES fizetés nélkül nem fut', function () {
    config()->set('ventpay.live.payments', false);

    expect(reconcile_event()->filtersPass(app()))->toBeFalse();
});

it('ÉLES fizetés mellett FUT', function () {
    // Ez az irány a fontosabb. Egy eltűnő `!` a predikátumból azt jelentené,
    // hogy a rekonciliáció élesben soha nem indul el — és a hónap, ami nem
    // zárható, hónapokkal később derülne ki.
    config()->set('ventpay.live.payments', true);

    expect(reconcile_event()->filtersPass(app()))->toBeTrue();
});
