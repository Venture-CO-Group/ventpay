<?php

declare(strict_types=1);

use Illuminate\Console\Scheduling\Schedule;

/**
 * `ventpay:check-fiscal` szerepel az ütemtervben, és NEM `->skip()`-elt
 * (HUMAN-QUEUE #62 (a)(c)) — szemben a szomszédos `ventpay:reconcile`-lal,
 * amit a `ScheduledReconciliationTest` őriz.
 *
 * Egy stuck vagy eltérő fiskális dokumentum ennek a rendszernek a SAJÁT
 * tábláiról szól, nem arról, hogy van-e konfigurálva éles fizetési
 * szolgáltató — tehát ez a job soha nem néma, még nulla hitelesítő adattal
 * futó fejlesztői környezetben sem. Egy eltűnő ütemezési sor semmit nem
 * venne észre: egy job, ami nem fut, nem ír hibát, ugyanúgy, ahogy a
 * `ScheduledReconciliationTest` kommentje mondja a testvéréről.
 */
function check_fiscal_event(): object
{
    foreach (app(Schedule::class)->events() as $event) {
        if (str_contains($event->command ?? '', 'ventpay:check-fiscal')) {
            return $event;
        }
    }

    throw new RuntimeException('A ventpay:check-fiscal nincs ütemezve.');
}

it('naponta fut, kapcsolótól függetlenül', function () {
    config()->set('ventpay.live.payments', false);

    expect(check_fiscal_event()->expression)->toBe('10 5 * * *')
        ->and(check_fiscal_event()->filtersPass(app()))->toBeTrue();
});

it('ÉLES fizetés mellett is fut — ez a saját tábláiról szól, nem a fizetési szolgáltatóról', function () {
    config()->set('ventpay.live.payments', true);

    expect(check_fiscal_event()->filtersPass(app()))->toBeTrue();
});
