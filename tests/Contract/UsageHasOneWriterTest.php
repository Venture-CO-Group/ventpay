<?php

declare(strict_types=1);

use Symfony\Component\Finder\Finder;

/**
 * Egy fogyasztás-sornak VAN identitása — és ezt ma egyetlen tranzakció tartja.
 *
 * A packet az egyediséget a nyers referenciáról egy külön identitás-táblába
 * vitte, mert a referencia kitakarható és két kulcs két digestet ad. Ennek
 * viszont ára van: a `usage_records`-on nincs többé SEMMILYEN
 * adatbázis-kényszer, ami megkövetelné, hogy a sorhoz tartozzon identitás.
 * Mérve, az alkalmazás szerepén, aminek `insert` joga van: két sor ugyanarra a
 * referenciára, egy identitással, kétszáz kiszámlázandó egység egyetlen
 * batch-re.
 *
 * Élő kódút ezt ma nem járja be, mert egyetlen író van. Ez a teszt mondja ki,
 * hogy egy van — mert a garancia fajtája így visszalépett „az index dönt"-ről
 * „az alkalmazás vigyáz"-ra, és a packet öt körön át tanult leckéje épp az,
 * hogy az utóbbi nem tart.
 *
 * Amit ez NEM ad: adatbázis-szintű kényszert. A kézenfekvő halasztott
 * constraint trigger maga is a FORCE-olt RLS alá esne, tehát egy bérlő nélküli
 * tulajdonosi beszúrásnál hamisan bukna — ezért nem az van itt. A helyes
 * megoldás ennél többet kíván, és a review is nyitva hagyta.
 */

/**
 * @return list<string>
 */
function files_touching(string $table): array
{
    $files = [];

    foreach (Finder::create()->files()->in(base_path('app'))->name('*.php') as $file) {
        // A NÉV, nem a `table('…')` alak. Mérve: egy második írót, ami a
        // táblanevet konstansban tartja és `DB::table(self::IDENTITIES)`-t hív,
        // a szűkebb keresés nem látott — a teszt zöld maradt, pedig pont ez
        // ellen szól. Relatív útvonal, nem fájlnév: két modul azonos nevű
        // fájljai egybeesnének.
        if (str_contains((string) $file->getContents(), $table)) {
            $files[] = 'app/'.$file->getRelativePathname();
        }
    }

    sort($files);

    return $files;
}

it('az ŐR maga is megszólal — szintetikus párra is', function () {
    // Enélkül ez a teszt a repó mai állapotát méri, nem az őrt: ha a keresés
    // semmit nem találna, mindkét lista üres lenne, és az `toBe` egy üres
    // elvárás mellett csendben átmenne.
    expect(files_touching('usage_reference_digests'))->not->toBeEmpty()
        ->and(files_touching('nincs_ilyen_tabla_sehol'))->toBe([]);
});

it('a FOGYASZTÁST egyetlen osztály írja', function () {
    // A prune a tulajdonosi kapcsolaton a referenciát ÜRÍTI, nem ír sort; ő a
    // megőrzés, nem egy második beszúrási út. A kérésre-törlés (M6.6a) ugyanezt
    // teszi egy vevő számlázott soraival, ugyanazzal a `[retention]` jelzővel.
    expect(files_touching('usage_records'))->toBe([
        'app/Console/Commands/VentpayForgetCustomerCommand.php',
        'app/Console/Commands/VentpayPruneKernelCommand.php',
        'app/Modules/Metering/Infrastructure/DatabaseUsageRecords.php',
    ]);
});

it('az IDENTITÁST is egyetlen osztály írja', function () {
    // A `verify-deployment` csak OLVAS — megszámolja, hány identitás áll már
    // nem konfigurált kulcson, mert a kulcs nyugdíjazása az egyetlen romboló
    // lépés a forgatásban.
    expect(files_touching('usage_reference_digests'))->toBe([
        'app/Console/Commands/VentpayVerifyDeploymentCommand.php',
        'app/Modules/Metering/Infrastructure/DatabaseUsageRecords.php',
    ]);
});
