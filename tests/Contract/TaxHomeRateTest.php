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
    $home = (string) config('ventpay.tax.home_country');

    /** @var object{rate_bps: int}|null $homeRate */
    $homeRate = DB::connection('pgsql_owner')->table('tax_rates')
        ->where('country', $home)
        ->where('kind', 'standard')
        ->whereNull('valid_to')
        ->first();

    if ($homeRate === null) {
        // A tábla szándékosan üres, amíg a kulcsokat ember be nem tölti (#45).
        // Üresen az állítás triviálisan igaz — de a teszt akkor is itt van,
        // hogy a betöltés napján megszólaljon.
        expect(DB::connection('pgsql_owner')->table('tax_rates')->count())->toBe(0);

        return;
    }

    $higher = DB::connection('pgsql_owner')->table('tax_rates')
        ->where('kind', 'standard')
        ->whereNull('valid_to')
        ->where('rate_bps', '>', $homeRate->rate_bps)
        ->pluck('country')
        ->all();

    expect($higher)->toBe([], implode(', ', $higher)
        .' kulcsa magasabb a honos országénál — a belföldi rövidítés „a biztos irány" érve megdőlt.');
});
