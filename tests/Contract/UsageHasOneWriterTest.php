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
        if (str_contains((string) $file->getContents(), "table('{$table}')")) {
            $files[] = $file->getFilename();
        }
    }

    sort($files);

    return $files;
}

it('a FOGYASZTÁST egyetlen osztály írja', function () {
    // A prune a tulajdonosi kapcsolaton a referenciát ÜRÍTI, nem ír sort; ő a
    // megőrzés, nem egy második beszúrási út.
    expect(files_touching('usage_records'))
        ->toBe(['DatabaseUsageRecords.php', 'VentpayPruneKernelCommand.php']);
});

it('az IDENTITÁST is egyetlen osztály írja', function () {
    // Egyetlen. A `verify-deployment` nyers SQL-lel OLVAS — megszámolja, hány
    // identitás áll már nem konfigurált kulcson, mert a kulcs nyugdíjazása az
    // egyetlen romboló lépés a forgatásban —, tehát a query builder-en át
    // senki más nem nyúl hozzá.
    expect(files_touching('usage_reference_digests'))->toBe(['DatabaseUsageRecords.php']);
});
