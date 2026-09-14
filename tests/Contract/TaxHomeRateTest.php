<?php

declare(strict_types=1);

use App\Modules\Tax\Domain\HomeRateAssumption;
use Illuminate\Support\Facades\DB;
use Tests\Concerns\LoadsTaxRates;
use Tests\Concerns\RefreshesSchema;

uses(RefreshesSchema::class, LoadsTaxRates::class);

/**
 * A belföldi rövidítés feltevése, ellenőrizhetően.
 *
 * A motor a belföldi üzleti vevőnél nem kérdez VIES-t, és a belföldi adószámot
 * önmagában elfogadja az ország megállapítására. Az érvelés az, hogy ez a
 * BIZTOS irány: aki kitalál egy belföldi adószámot, TÖBB adót fizet.
 *
 * Ez nem a kódból következik, hanem abból, hogy a honos kulcs vezet minden
 * átfedő időszakban — és a honos ország env-ből jön.
 *
 * Az előző változat ezt egy tesztbe írt hurokkal „őrizte", ami SOHA nem futott
 * le: a kulcstábla szándékosan üres, és a trait ki is üríti. Egy másik teszt
 * pedig ugyanazt a hurkot ÚJRA leírta, ahelyett hogy meghívta volna — vagyis az
 * algoritmust bizonyította papíron, nem az őrt a fájlban. Két docblock mutatott
 * erre a tesztre mint a feltevés ellenőrzésének helyére. Nem ellenőrizte sehol.
 *
 * A feltevés mostantól hívható kód (`HomeRateAssumption`), amit ez a fájl
 * fixtúrákkal mér, és a `ventpay:check-tax-rates` parancs a VALÓDI kulcsokon —
 * mert a kulcsokat ember tölti egy éles adatbázisba (#45), és amit a CI lát, az
 * per definíció üres.
 */
it('megtalálja, ha egy másik tagállam kulcsa ÁTFEDŐ időszakban magasabb', function () {
    // A valódi alak: a kényszer miatt nem lehet két átfedő HU sor, tehát a
    // kulcsváltás lezárás–nyitás párként áll. A német 26% júliustól KISEBB,
    // mint a régi magyar 27% — a maximumhoz mérve ez átmenne.
    $this->loadTaxRate('HU', 'standard', 2_700, '2020-01-01', '2026-06-30');
    $this->loadTaxRate('HU', 'standard', 2_500, '2026-07-01');
    $this->loadTaxRate('DE', 'standard', 2_600, '2026-07-01');

    expect(HomeRateAssumption::violations($this->ownedTaxRates()->get(), 'HU'))
        ->toHaveCount(1)
        ->and(HomeRateAssumption::violations($this->ownedTaxRates()->get(), 'HU')[0])
        ->toContain('DE standard 2600 > HU 2500');
});

it('a nem átfedő magasabb kulcs viszont nem jogsértés', function () {
    // A német 26% csak júniusig élt, a magyar 25% júliustól — nincs olyan nap,
    // amikor mindkettő áll, tehát nincs mihez képest kevesebbet fizetni.
    $this->loadTaxRate('HU', 'standard', 2_700, '2020-01-01', '2026-06-30');
    $this->loadTaxRate('HU', 'standard', 2_500, '2026-07-01');
    $this->loadTaxRate('DE', 'standard', 2_600, '2020-01-01', '2026-06-30');

    expect(HomeRateAssumption::violations($this->ownedTaxRates()->get(), 'HU'))->toBe([]);
});

it('kulcsnemenként külön mér', function () {
    // Egy kedvezményes külföldi kulcs nem mérhető a honos STANDARD kulcshoz.
    $this->loadTaxRate('HU', 'standard', 2_700);
    $this->loadTaxRate('HU', 'reduced', 500);
    $this->loadTaxRate('DE', 'reduced', 700);

    expect(HomeRateAssumption::violations($this->ownedTaxRates()->get(), 'HU'))
        ->toHaveCount(1)
        ->and(HomeRateAssumption::violations($this->ownedTaxRates()->get(), 'HU')[0])
        ->toContain('DE reduced 700 > HU 500');
});

it('a parancs ÜRES kulcstáblára NEM mond rendben', function () {
    // Ez volt a régi teszt csendje: üres táblán zöld. Üres tábla azt jelenti,
    // hogy devizás számla egyáltalán nem állítható ki — ez nem siker.
    $this->artisan('ventpay:check-tax-rates')->assertFailed();
});

it('a parancs megszólal a valódi kulcsokra', function () {
    $this->loadTaxRate('HU', 'standard', 2_500, '2026-07-01');
    $this->loadTaxRate('DE', 'standard', 2_600, '2026-07-01');

    $this->artisan('ventpay:check-tax-rates')
        ->expectsOutputToContain('DE standard 2600 > HU 2500')
        ->assertFailed();
});

it('és rendben lévő kulcsokra sikerrel zár', function () {
    $this->loadTaxRate('HU', 'standard', 2_700);
    $this->loadTaxRate('DE', 'standard', 1_900);

    $this->artisan('ventpay:check-tax-rates')->assertSuccessful();

    expect(DB::connection('pgsql_owner')->table('tax_rates')->count())->toBe(2);
});
