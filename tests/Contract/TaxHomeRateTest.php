<?php

declare(strict_types=1);

use Illuminate\Support\Facades\DB;
use Tests\Concerns\RefreshesSchema;

uses(RefreshesSchema::class);

/**
 * A belföldi rövidítés feltevése, kimondva és ellenőrizve.
 *
 * A motor a belföldi üzleti vevőnél nem kérdez VIES-t, és a belföldi adószámot
 * önmagában elfogadja az ország megállapítására. Az érvelés az, hogy ez a
 * BIZTOS irány: aki kitalál egy belföldi adószámot, több adót fizet, nem
 * kevesebbet.
 *
 * Ez viszont nem a kódból következik, hanem abból, hogy a honos ország kulcsa a
 * legmagasabb a betöltöttek közül. A `home_country` env-ből jön, és egy második
 * telephely üzleti döntés — a nap, amikor a feltevés megdől, legyen CI-hiba, ne
 * csendes adókiesés.
 */
it('a honos ország kulcsa nem alacsonyabb egyetlen betöltött kulcsnál sem', function () {
    // MINDEN kulcsnemre és MINDEN érvényességi ablakra, nem csak a ma nyitott
    // standardra: egy visszamenőleges teljesítésre lezárt ablakok döntenek, és
    // a rövidítés azokra ugyanúgy áll.
    //
    // A tábla ma szándékosan üres (#45), tehát az állítás üresen igaz. A teszt
    // akkor is itt van, hogy a betöltés napján megszólaljon — és a
    // `LoadsTaxRates` trait `tearDown`-ja garantálja, hogy amit itt lát, az
    // tényleg a betöltés és nem az előző tesztfájl maradéka.
    $home = (string) config('ventpay.tax.home_country');
    $rates = DB::connection('pgsql_owner')->table('tax_rates')->get();

    $violations = [];

    foreach ($rates->groupBy('kind') as $kind => $ofKind) {
        $homeBest = $ofKind->where('country', $home)->max('rate_bps');

        if ($homeBest === null) {
            continue;
        }

        foreach ($ofKind->where('rate_bps', '>', $homeBest) as $higher) {
            $violations[] = "{$higher->country} {$kind} {$higher->rate_bps} > {$home} {$homeBest}";
        }
    }

    expect($violations)->toBe([], implode('; ', $violations)
        .' — a belföldi rövidítés „a biztos irány" érve megdőlt: egy kitalált belföldi '
        .'adószám ettől kezdve KEVESEBB adót eredményez, nem többet.');
});

it('a kulcstábla üres, és ez szándékos', function () {
    // A #45 emberi kapu: a kulcsok betöltése ember dolga, forrásmegjelöléssel.
    // Ha ez a teszt egyszer megbukik, az azt jelenti, hogy valaki kulcsokat
    // tett a repóba — és akkor a fenti teszt lesz az, ami számít.
    expect(DB::connection('pgsql_owner')->table('tax_rates')->count())->toBe(0);
});
