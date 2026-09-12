<?php

declare(strict_types=1);

use App\Modules\Subscriptions\Domain\PeriodCalculator;
use Illuminate\Support\Carbon;

/**
 * A periódushatár a tenant időzónája szerint számolódik és UTC-ben tárolódik
 * (spec 17.3). A hónapvég szabálya rögzített: január 31-i kezdés → február
 * 28/29 → **vissza** március 31-re, nem „mindig a 28.".
 */
beforeEach(function () {
    $this->calculator = new PeriodCalculator;
});

function utc(string $moment): Carbon
{
    return Carbon::parse($moment, 'UTC');
}

it('a havi periódus a következő hónap ugyanazon napjáig tart', function () {
    $period = $this->calculator->next(utc('2026-03-15T00:00:00Z'), 'month', 1, 'UTC');

    expect($period->start->toIso8601String())->toBe('2026-03-15T00:00:00+00:00')
        ->and($period->end->toIso8601String())->toBe('2026-04-15T00:00:00+00:00');
});

it('a helyi falióra marad, az UTC-pillanat mozdul — ez a szabály iránya', function () {
    // UTC éjfél Budapesten 01:00 (CET). Egy hónappal később 01:00 CEST, ami
    // 23:00 UTC az előző napon. Az ügyfél helyi ideje szerint ugyanakkor
    // fordul a periódus; az UTC-pillanat az, ami az óraátállítással mozdul —
    // és nem fordítva, mert a számlázási nap a tenant naptárában él.
    $period = $this->calculator->next(utc('2026-03-15T00:00:00Z'), 'month', 1, 'Europe/Budapest');

    expect($period->end->toIso8601String())->toBe('2026-04-14T23:00:00+00:00')
        ->and(Carbon::parse($period->end)->setTimezone('Europe/Budapest')->toDateTimeString())
        ->toBe('2026-04-15 01:00:00');
});

it('január 31-i kezdésnél a február a hónap végéig tart', function () {
    $february = $this->calculator->next(utc('2026-01-31T00:00:00Z'), 'month', 1, 'UTC');

    expect($february->end->toDateString())->toBe('2026-02-28');
});

it('és utána visszatér a 31-re — nem ragad be 28-ra', function () {
    // Ez a szabály lényege. Aki februárban „lehorgonyoz" a 28-ra, annak az
    // ügyfele minden további hónapban három nappal korábban fizet, és a
    // különbség évek alatt egy teljes periódus.
    $anchor = utc('2026-01-31T00:00:00Z');

    $february = $this->calculator->next($anchor, 'month', 1, 'UTC');
    $march = $this->calculator->following($february, $anchor, 'month', 1, 'UTC');
    $april = $this->calculator->following($march, $anchor, 'month', 1, 'UTC');

    expect($february->end->toDateString())->toBe('2026-02-28')
        ->and($march->end->toDateString())->toBe('2026-03-31')
        ->and($april->end->toDateString())->toBe('2026-04-30');
});

it('szökőévben február 29-ig tart', function () {
    expect($this->calculator->next(utc('2028-01-31T00:00:00Z'), 'month', 1, 'UTC')->end->toDateString())
        ->toBe('2028-02-29');
});

it('a 30-i kezdés februárban szintén a hónap végére esik, majd visszatér', function () {
    $anchor = utc('2026-01-30T00:00:00Z');

    $february = $this->calculator->next($anchor, 'month', 1, 'UTC');
    $march = $this->calculator->following($february, $anchor, 'month', 1, 'UTC');

    expect($february->end->toDateString())->toBe('2026-02-28')
        ->and($march->end->toDateString())->toBe('2026-03-30');
});

it('a tenant időzónája szerint vált periódust, de UTC-ben tárol', function () {
    // Budapesten éjfélkor: nyáron ez 22:00 UTC az előző napon. Ha UTC-ben
    // számolnánk, a periódus egy nappal elcsúszna, és a havi számla egy napot
    // rossz hónapban tartalmazna.
    $period = $this->calculator->next(
        Carbon::parse('2026-06-15T00:00:00', 'Europe/Budapest')->utc(),
        'month',
        1,
        'Europe/Budapest',
    );

    expect($period->end->timezone->getName())->toBe('UTC')
        ->and(Carbon::parse($period->end)->setTimezone('Europe/Budapest')->toDateTimeString())
        ->toBe('2026-07-15 00:00:00');
});

it('a nyári időszámítás váltása nem mozdítja el a helyi órát', function () {
    // 2026. március 29-én Budapesten óraátállítás van. A periódus helyi
    // időben ugyanakkor kezdődik és végződik, akkor is, ha az UTC-eltolás
    // közben változik.
    $start = Carbon::parse('2026-03-15T00:00:00', 'Europe/Budapest')->utc();

    $period = $this->calculator->next($start, 'month', 1, 'Europe/Budapest');

    expect(Carbon::parse($period->end)->setTimezone('Europe/Budapest')->toTimeString())->toBe('00:00:00');
});

it('az éves periódus a következő év ugyanazon napjáig tart', function () {
    expect($this->calculator->next(utc('2026-02-28T00:00:00Z'), 'year', 1, 'UTC')->end->toDateString())
        ->toBe('2027-02-28');
});

it('február 29-i éves kezdés a következő évben február 28', function () {
    $anchor = utc('2028-02-29T00:00:00Z');

    $first = $this->calculator->next($anchor, 'year', 1, 'UTC');
    $second = $this->calculator->following($first, $anchor, 'year', 1, 'UTC');

    expect($first->end->toDateString())->toBe('2029-02-28')
        ->and($second->end->toDateString())->toBe('2030-02-28');

    // És a következő szökőévben tényleg visszatér 29-re — a horgony nem
    // veszett el a három közbeeső vágás alatt.
    $period = $first;

    foreach (range(1, 5) as $ignored) {
        $period = $this->calculator->following($period, $anchor, 'year', 1, 'UTC');
    }

    expect($period->end->toDateString())->toBe('2034-02-28')
        ->and($this->calculator->following(
            $this->calculator->following($first, $anchor, 'year', 1, 'UTC'),
            $anchor,
            'year',
            1,
            'UTC',
        )->end->toDateString())->toBe('2031-02-28');
});

it('a heti és napi periódus egyszerű hozzáadás', function () {
    expect($this->calculator->next(utc('2026-03-15T00:00:00Z'), 'week', 2, 'UTC')->end->toDateString())
        ->toBe('2026-03-29')
        ->and($this->calculator->next(utc('2026-03-15T00:00:00Z'), 'day', 10, 'UTC')->end->toDateString())
        ->toBe('2026-03-25');
});

it('a periódus vége szigorúan a kezdete után van — ezer véletlen dátumra', function () {
    // Property-based: bármilyen horgony, bármilyen intervallum, a periódus
    // sosem üres és sosem visszafelé megy.
    mt_srand(20260916);

    foreach (range(1, 1_000) as $ignored) {
        $anchor = utc('2020-01-01T00:00:00Z')->addDays(mt_rand(0, 4_000));
        $interval = ['day', 'week', 'month', 'year'][mt_rand(0, 3)];
        $count = mt_rand(1, 12);

        $period = $this->calculator->next($anchor, $interval, $count, 'Europe/Budapest');

        expect($period->end->greaterThan($period->start))->toBeTrue()
            ->and($period->start->toIso8601String())->toBe($anchor->toIso8601String());
    }
});

it('a perióduslánc visszatér a horgony napjára, és nem áll meg', function () {
    // A „következő kezdete == előző vége" állítás tautológia: a `following()`
    // konstrukció szerint az előző végéből képezi a kezdetet, tehát bármilyen
    // számítási hiba mellett igaz. Amit mérni kell: a lánc szigorúan monoton,
    // a helyi falóra nem csúszik el az óraátállításokon, és a nap visszatér a
    // horgonyra, amint a hónap elég hosszú.
    mt_srand(20260917);

    foreach (range(1, 200) as $ignored) {
        $anchor = utc('2020-01-01T00:00:00Z')->addDays(mt_rand(0, 4_000));
        $anchorLocal = Carbon::parse($anchor)->setTimezone('Europe/Budapest');
        $period = $this->calculator->next($anchor, 'month', 1, 'Europe/Budapest');

        foreach (range(1, 14) as $ignored2) {
            $following = $this->calculator->following($period, $anchor, 'month', 1, 'Europe/Budapest');
            $localEnd = Carbon::parse($following->end)->setTimezone('Europe/Budapest');

            // A helyi idő a horgonyé — kivéve azt az egy napot, amikor az
            // óraátállítás miatt nem is létezik; olyankor pontosan egy órával
            // később, soha nem korábban. A referencia az elvárt óra:perc
            // sztringje, nem egy ugyanazon a függvényen átvezetett Carbon,
            // ami ugyanúgy elcsúszna, és a hasonlítás mindig igaz lenne.
            $anchorTime = $anchorLocal->format('H:i');
            $shifted = $anchorLocal->copy()->addHour()->format('H:i');

            expect($following->end->greaterThan($following->start))->toBeTrue()
                ->and($localEnd->format('H:i'))->toBeIn([$anchorTime, $shifted])
                // A nap a horgonyé, vagy a hónap utolsó napja, ha rövidebb.
                ->and($localEnd->day)->toBe(min($anchorLocal->day, $localEnd->daysInMonth));

            $period = $following;
        }
    }
});

it('a nem létező helyi idő előre tolódik, nem vissza', function () {
    // 2026. március 29-én Budapesten 02:00 és 03:00 között nincs helyi idő.
    // Az a horgony kell, aminek a határa **aznap** van: január 29., 02:30 →
    // februárban 28-ra vág, a rákövetkező határ pedig épp március 29.
    $anchor = Carbon::parse('2026-01-29T02:30:00', 'Europe/Budapest')->utc();

    $february = $this->calculator->next($anchor, 'month', 1, 'Europe/Budapest');
    $march = $this->calculator->following($february, $anchor, 'month', 1, 'Europe/Budapest');

    $localMarch = Carbon::parse($march->end)->setTimezone('Europe/Budapest');

    expect($localMarch->toDateString())->toBe('2026-03-29')
        // Előre, egy órával: visszafelé a periódus rövidülne, és az előzőbe érne.
        ->and($localMarch->toTimeString())->toBe('03:30:00')
        ->and($localMarch->offsetHours)->toBe(2)
        ->and($march->end->greaterThan($february->end))->toBeTrue();
});

it('az őszi kétszer létező órát a korábbi előfordulásra oldja', function () {
    // 2026. október 25-én Budapesten a 02:30 kétszer van meg (CEST és CET).
    // A korábbi a helyes: a későbbi egy órával megtoldaná a periódust.
    $anchor = Carbon::parse('2026-09-25T02:30:00', 'Europe/Budapest')->utc();

    $period = $this->calculator->next($anchor, 'month', 1, 'Europe/Budapest');
    $localEnd = Carbon::parse($period->end)->setTimezone('Europe/Budapest');

    expect($localEnd->toDateString())->toBe('2026-10-25')
        ->and($localEnd->toTimeString())->toBe('02:30:00')
        ->and($localEnd->offsetHours)->toBe(2);
});

it('ismeretlen intervallumra hibázik', function () {
    expect(fn () => $this->calculator->next(utc('2026-03-15T00:00:00Z'), 'fortnight', 1, 'UTC'))
        ->toThrow(InvalidArgumentException::class);
});

it('ismeretlen időzónára hibázik, nem esik vissza UTC-re', function () {
    // A csendes visszaesés egy rossz időzónájú tenantnál minden periódust
    // elcsúsztatna, és senki nem venné észre.
    expect(fn () => $this->calculator->next(utc('2026-03-15T00:00:00Z'), 'month', 1, 'Mars/Olympus'))
        ->toThrow(InvalidArgumentException::class);
});

it('a preceding a following pontos inverze — ezer véletlen eset', function () {
    // Property: bármely periódusra, bármely horgonnyal, a „megelőző" periódus
    // előregördítve pontosan visszaadja az eredetit. A hónapvégi csonkolás
    // nem szimmetrikus, ezért ez nem magától értetődő — és a záruló periódus
    // őre épp erre épül.
    mt_srand(20260912);

    $calculator = new PeriodCalculator;

    for ($i = 0; $i < 1_000; $i++) {
        $interval = ['day', 'week', 'month', 'year'][mt_rand(0, 3)];
        $count = mt_rand(1, 3);
        $zone = ['Europe/Budapest', 'UTC', 'America/New_York'][mt_rand(0, 2)];

        $anchor = Carbon::parse('2025-01-01T00:00:00', $zone)
            ->addDays(mt_rand(0, 900))
            ->addHours(mt_rand(0, 23));

        // A lánc KÖZEPÉN, nem a horgonyon: a valós használat az, hogy az
        // előfizetés már néhány periódust gördült, és a hónapvégi csonkolás
        // épp ott nem szimmetrikus. A horgonyra igazított első periódusra
        // állítva a teszt gyengébb volt, mint amit őriz.
        $period = $calculator->next($anchor, $interval, $count, $zone);

        for ($step = mt_rand(0, 4); $step > 0; $step--) {
            $period = $calculator->following($period, $anchor, $interval, $count, $zone);
        }

        $previous = $calculator->preceding($period, $anchor, $interval, $count, $zone);
        $rolled = $calculator->following($previous, $anchor, $interval, $count, $zone);

        expect($rolled->start->toIso8601String())->toBe($period->start->toIso8601String())
            ->and($rolled->end->toIso8601String())->toBe($period->end->toIso8601String());
    }
});

it('a preceding a hónapvégi horgonyt is visszafelé tartja', function () {
    // Az inverz-property önmagában tautológia volt: a `following()` a
    // `period->end`-ből dolgozik, és soha nem nézi meg a `preceding()` által
    // számolt KEZDETET. A csonkolást a `retreat()`-ből kivéve az 1000 esetes
    // property zöld maradt, miközben a 31-i horgonynál a február–márciusi
    // ablak 28 nap helyett 31-re nőtt — és ezen az ablakon számol az M1.4
    // záruló periódusa.
    $anchor = Carbon::parse('2026-01-31T09:00:00', 'Europe/Budapest');

    $february = $this->calculator->next($anchor, 'month', 1, 'Europe/Budapest');

    // Január 31 → február 28.
    expect($february->end->setTimezone('Europe/Budapest')->toDateString())->toBe('2026-02-28');

    $march = $this->calculator->following($february, $anchor, 'month', 1, 'Europe/Budapest');
    $backToFebruary = $this->calculator->preceding($march, $anchor, 'month', 1, 'Europe/Budapest');

    // A megelőző ablak KEZDETE január 31, nem január 28.
    expect($backToFebruary->start->setTimezone('Europe/Budapest')->toDateString())->toBe('2026-01-31')
        ->and($backToFebruary->end->setTimezone('Europe/Budapest')->toDateString())->toBe('2026-02-28')
        ->and((int) $backToFebruary->start->diffInDays($backToFebruary->end))->toBe(28);
});

it('a following a preceding pontos inverze is — a másik irány', function () {
    // Az eddigi property `following(preceding(P)) == P`-t állított, ami a
    // `preceding()` kezdetét nem méri. Ez a `preceding(following(P)) == P`
    // irány, ami igen.
    mt_srand(20260913);

    $calculator = new PeriodCalculator;

    for ($i = 0; $i < 1_000; $i++) {
        $interval = ['day', 'week', 'month', 'year'][mt_rand(0, 3)];
        $count = mt_rand(1, 3);
        $zone = ['Europe/Budapest', 'UTC', 'America/New_York'][mt_rand(0, 2)];

        $anchor = Carbon::parse('2025-01-01T00:00:00', $zone)
            ->addDays(mt_rand(0, 900))
            ->addHours(mt_rand(0, 23));

        $period = $calculator->next($anchor, $interval, $count, $zone);

        for ($step = mt_rand(0, 4); $step > 0; $step--) {
            $period = $calculator->following($period, $anchor, $interval, $count, $zone);
        }

        $roundTrip = $calculator->preceding(
            $calculator->following($period, $anchor, $interval, $count, $zone),
            $anchor,
            $interval,
            $count,
            $zone,
        );

        expect($roundTrip->start->toIso8601String())->toBe($period->start->toIso8601String())
            ->and($roundTrip->end->toIso8601String())->toBe($period->end->toIso8601String());
    }
});
