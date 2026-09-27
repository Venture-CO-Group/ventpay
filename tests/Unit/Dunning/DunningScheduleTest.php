<?php

declare(strict_types=1);

use App\Modules\Dunning\Domain\DunningSchedule;
use Illuminate\Support\Carbon;

/**
 * Specifikáció 15.1: az ütemterv KONFIGURÁCIÓ, és a próbálkozások munkanapi
 * ablakban futnak, a bérlő helyi ideje szerint.
 *
 * A hétvége nem esztétika: a hétvégi újrapróbálás mérhetően rosszabbul
 * teljesít, és egy hétvégén elégetett kísérlet egy elvesztett ügyfél. A bérlő
 * időzónája pedig azért számít, mert péntek este 23:00 Budapesten még péntek,
 * UTC-ben viszont már szombat — és a kísérlet így két nappal csúszna.
 */
beforeEach(function () {
    config()->set('ventpay.dunning.schedule_days', [1, 3, 5, 7]);
    config()->set('ventpay.dunning.business_hours_only', true);
});

it('az ütemterv a KONFIGURÁCIÓBÓL jön, nem a kódból', function () {
    config()->set('ventpay.dunning.schedule_days', [2, 9]);

    $schedule = new DunningSchedule;
    $start = Carbon::parse('2026-05-04T10:00:00+02:00'); // hétfő

    expect($schedule->attemptAt(1, $start, 'Europe/Budapest')?->toDateString())->toBe('2026-05-06')
        ->and($schedule->attemptAt(2, $start, 'Europe/Budapest')?->toDateString())->toBe('2026-05-13')
        ->and($schedule->attemptAt(3, $start, 'Europe/Budapest'))->toBeNull();
});

it('a kísérletek a megadott napokon vannak, az elsőtől számolva', function () {
    $schedule = new DunningSchedule;
    $start = Carbon::parse('2026-05-04T10:00:00+02:00'); // hétfő

    expect($schedule->attemptAt(1, $start, 'Europe/Budapest')?->toDateString())->toBe('2026-05-05')
        ->and($schedule->attemptAt(2, $start, 'Europe/Budapest')?->toDateString())->toBe('2026-05-07')
        // +5 nap = szombat → hétfőre csúszik
        ->and($schedule->attemptAt(3, $start, 'Europe/Budapest')?->toDateString())->toBe('2026-05-11')
        // +7 nap = hétfő, de a harmadik kísérlet már oda csúszott: a negyedik
        // nem előzheti meg, és nem is eshet vele egy napra
        ->and($schedule->attemptAt(4, $start, 'Europe/Budapest')?->toDateString())->toBe('2026-05-12');
});

it('az ütemterv VÉGE után nincs több kísérlet', function () {
    $schedule = new DunningSchedule;

    expect($schedule->attemptAt(5, Carbon::parse('2026-05-04T10:00:00+02:00'), 'Europe/Budapest'))
        ->toBeNull();
});

it('a HÉTVÉGÉRE eső kísérlet a következő munkanapra kerül', function () {
    $schedule = new DunningSchedule;
    // Csütörtök: +1 nap péntek (marad), +3 nap vasárnap → hétfő.
    $start = Carbon::parse('2026-05-07T10:00:00+02:00');

    expect($schedule->attemptAt(1, $start, 'Europe/Budapest')?->toDateString())->toBe('2026-05-08')
        ->and($schedule->attemptAt(2, $start, 'Europe/Budapest')?->toDateString())->toBe('2026-05-11');
});

it('a munkanapi ablak kikapcsolható — akkor a hétvége is jó', function () {
    config()->set('ventpay.dunning.business_hours_only', false);

    $schedule = new DunningSchedule;
    $start = Carbon::parse('2026-05-07T10:00:00+02:00');

    expect($schedule->attemptAt(2, $start, 'Europe/Budapest')?->toDateString())->toBe('2026-05-10');
});

it('a BÉRLŐ napja dönt, nem az UTC-é', function () {
    // Péntek 23:00 Budapesten — UTC-ben már szombat 21:00. A +1 napos kísérlet
    // a bérlő szerint szombat (→ hétfőre csúszik); UTC szerint vasárnap lenne,
    // és egy nappal később indulna.
    $schedule = new DunningSchedule;
    $start = Carbon::parse('2026-05-08T23:00:00+02:00');

    expect($schedule->attemptAt(1, $start, 'Europe/Budapest')?->toDateString())->toBe('2026-05-11');
});

it('a bérlő zónája a DÁTUMOT is eltolja, nem csak a hétvégét', function () {
    // Az előző teszt nem elég: ott az UTC-s és a budapesti számítás
    // véletlenül ugyanoda ért — a hétvégi tolás és a szigorú sorrend a két
    // értelmezést a legtöbb bemeneten egymásra viszi. Hétfő hajnali 00:30
    // Budapesten már hétfő, UTC szerint még vasárnap 22:30: az első kísérlet
    // a bérlő szerint kedd, UTC szerint hétfő.
    config()->set('ventpay.dunning.schedule_days', [1]);

    $schedule = new DunningSchedule;
    $start = Carbon::parse('2026-05-04T00:30:00+02:00');

    expect($schedule->attemptAt(1, $start, 'Europe/Budapest')?->toDateString())->toBe('2026-05-05');
});

it('a kísérlet a bérlő MUNKAIDEJÉBEN van, nem éjfélkor', function () {
    // Egy hajnali 3-as próbálkozás a kártyabirtokos számára láthatatlan, és a
    // kísérlet utáni értesítés is akkor érkezne.
    $schedule = new DunningSchedule;
    $at = $schedule->attemptAt(1, Carbon::parse('2026-05-04T23:40:00+02:00'), 'Europe/Budapest');

    expect($at)->not->toBeNull()
        ->and($at->setTimezone('Europe/Budapest')->hour)->toBeGreaterThanOrEqual(9)
        ->and($at->setTimezone('Europe/Budapest')->hour)->toBeLessThan(18);
});

it('nulla vagy negatív kísérletszámra nem ad időpontot', function () {
    $schedule = new DunningSchedule;

    expect($schedule->attemptAt(0, Carbon::now(), 'Europe/Budapest'))->toBeNull();
});

it('az ÜRES ütemterv nem jelent végtelen türelmet', function () {
    // Kikapcsolt dunning: nulla kísérlet. A bizonylat így azonnal a
    // kimerülés útjára kerül, nem marad örökre nyitva.
    config()->set('ventpay.dunning.schedule_days', []);

    expect((new DunningSchedule)->attemptAt(1, Carbon::now(), 'Europe/Budapest'))->toBeNull();
});

it('notBefore: a jövőbeli fokhoz nem nyúl', function () {
    $at = Carbon::parse('2026-05-26T10:00:00+02:00');

    expect((new DunningSchedule)->notBefore($at, Carbon::parse('2026-05-25T12:00:00+02:00'), 'Europe/Budapest')->equalTo($at))->toBeTrue();
});

it('notBefore: a múltbeli fok a következő kísérleti órára kerül, munkanapra tolva', function (string $now, string $expected) {
    $moved = (new DunningSchedule)->notBefore(Carbon::parse('2026-01-01T10:00:00+01:00'), Carbon::parse($now), 'Europe/Budapest');

    expect($moved->copy()->setTimezone('Europe/Budapest')->format('Y-m-d H:i'))->toBe($expected);
})->with([
    'hétfő reggel, óra előtt → aznap' => ['2026-05-25T07:00:00+02:00', '2026-05-25 10:00'],
    'pontosan az órában → holnap' => ['2026-05-25T10:00:00+02:00', '2026-05-26 10:00'],
    'péntek késő este (UTC-ben még péntek) → hétfő' => ['2026-05-29T21:30:00Z', '2026-06-01 10:00'],
    'márciusi óraátállítás hétvégéje → hétfő 10:00 helyi' => ['2026-03-28T12:00:00+01:00', '2026-03-30 10:00'],
    'októberi óraátállítás hétvégéje → hétfő 10:00 helyi' => ['2026-10-24T12:00:00+02:00', '2026-10-26 10:00'],
]);

it('a 0. nap a folyamat napja, a kísérleti órában (c-3d0 (c))', function () {
    config()->set('ventpay.dunning.schedule_days', [0, 2]);

    $at = (new DunningSchedule)->attemptAt(1, Carbon::parse('2026-05-04T08:00:00', 'Europe/Budapest'), 'Europe/Budapest');

    expect($at?->toDateTimeString())->toBe('2026-05-04 10:00:00');
});

it('a rossz ütemterv konfigurációs hiba, nem csendes ütemterv', function (array $days) {
    config()->set('ventpay.dunning.schedule_days', $days);

    expect(fn () => (new DunningSchedule)->length())->toThrow(RuntimeException::class, 'strictly increasing');
})->with([
    'negatív' => [[-1, 2]],
    'csökkenő' => [[3, 1]],
    'ismételt' => [[1, 1, 3]],
    'nem egész' => [['1', 3]],
]);
