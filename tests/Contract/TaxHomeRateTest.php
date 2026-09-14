<?php

declare(strict_types=1);

use Illuminate\Support\Facades\DB;
use Tests\Concerns\LoadsTaxRates;
use Tests\Concerns\RefreshesSchema;

uses(RefreshesSchema::class, LoadsTaxRates::class);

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
    // MINDEN kulcsnemre és MINDEN érvényességi ablakra — átfedésenként, mert
    // egy visszamenőleges teljesítésre lezárt ablakok döntenek.
    //
    // A tábla ma szándékosan üres (#45), tehát az állítás üresen igaz. A teszt
    // akkor is itt van, hogy a betöltés napján megszólaljon — és a
    // `LoadsTaxRates` trait `tearDown`-ja garantálja, hogy amit itt lát, az
    // tényleg a betöltés és nem az előző tesztfájl maradéka.
    $home = (string) config('ventpay.tax.home_country');
    $rates = DB::connection('pgsql_owner')->table('tax_rates')->get();

    $violations = [];

    // Ablakonként, nem a honos ország MAXIMUMÁHOZ mérve. A maximum összemossa
    // az időt: HU 27% 2026-06-30-ig, HU 25% utána, DE 26% ugyanattól a naptól —
    // a maximum (27) mindenkinél nagyobb, tehát a teszt zöld, holott
    // 2026-07-01-től a kitalált magyar adószám KEVESEBB adót fizet. Épp az az
    // eset, amiért ez az őr létezik.
    foreach ($rates as $other) {
        if ($other->country === $home) {
            continue;
        }

        foreach ($rates as $ours) {
            if ($ours->country !== $home || $ours->kind !== $other->kind) {
                continue;
            }

            $overlap = ($ours->valid_to === null || $ours->valid_to >= $other->valid_from)
                && ($other->valid_to === null || $other->valid_to >= $ours->valid_from);

            if ($overlap && $other->rate_bps > $ours->rate_bps) {
                $violations[] = "{$other->country} {$other->kind} {$other->rate_bps} > {$home} "
                    ."{$ours->rate_bps} ({$ours->valid_from}…)";
            }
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

it('az őr ÁTFEDÉSENKÉNT mér, nem a honos maximumhoz', function () {
    // A kényszer miatt nem lehet két átfedő HU sor, tehát a lezárás–nyitás pár
    // a valódi alak: 27% júniusig, 25% júliustól. A német 26% júliustól KISEBB,
    // mint a régi magyar maximum — a maximumhoz mérve ez átmenne.
    $this->loadTaxRate('HU', 'standard', 2_700, '2020-01-01', '2026-06-30');
    $this->loadTaxRate('HU', 'standard', 2_500, '2026-07-01');
    $this->loadTaxRate('DE', 'standard', 2_600, '2026-07-01');

    $home = (string) config('ventpay.tax.home_country');
    $rates = DB::connection('pgsql_owner')->table('tax_rates')->get();

    $found = false;

    foreach ($rates as $other) {
        if ($other->country === $home) {
            continue;
        }

        foreach ($rates as $ours) {
            if ($ours->country !== $home || $ours->kind !== $other->kind) {
                continue;
            }

            $overlap = ($ours->valid_to === null || $ours->valid_to >= $other->valid_from)
                && ($other->valid_to === null || $other->valid_to >= $ours->valid_from);

            if ($overlap && $other->rate_bps > $ours->rate_bps) {
                $found = true;
            }
        }
    }

    expect($found)->toBeTrue('a 2026-07-01-től átfedő DE 26% > HU 25% eltérést az őrnek meg kell találnia');
});
