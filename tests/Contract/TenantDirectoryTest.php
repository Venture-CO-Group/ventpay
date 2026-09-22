<?php

declare(strict_types=1);

use Symfony\Component\Finder\Finder;

/**
 * Minden bérlő felsorolása ütemezett munka joga, nem a kérés útjáé.
 *
 * A `tenants` táblán szándékosan nincs RLS — egy policy nem tudna mihez
 * hasonlítani, mielőtt bérlő kötve van —, tehát az egyetlen határ maga a
 * kontraktus. Ha a `TenantDirectory` bekerül egy kérés útján élő osztályba,
 * az az osztály onnantól a KÖTÖTT bérlőtől függetlenül listázhatja minden
 * bérlő azonosítóját, rövidnevét és időzónáját.
 */
it('a bérlő-listát csak konzol-kód használja', function () {
    $offenders = [];

    foreach ([base_path('app/Modules'), base_path('app/Http'), base_path('app/Support')] as $path) {
        if (! is_dir($path)) {
            continue;
        }

        foreach ((new Finder)->files()->in($path)->name('*.php') as $file) {
            $contents = $file->getContents();

            // A Platform saját megvalósítása és kontraktusa nem sértés: ő
            // szolgáltatja, nem fogyasztja.
            if (str_contains($file->getPathname(), 'Platform/Domain/Contracts/TenantDirectory.php')
                || str_contains($file->getPathname(), 'Platform/Infrastructure/Tenancy/DatabaseTenants.php')
                || str_contains($file->getPathname(), 'Platform/Providers/PlatformServiceProvider.php')) {
                continue;
            }

            // AZ EGYETLEN KÉRÉS-ÚTI KIVÉTEL, néven nevezve — tulajdonosi
            // döntés, 2026-09-21: az admin felület mindkét nézetet megkapja,
            // bérlőit és platform-szintűt is.
            //
            // Egy több-bérlős admin felület nem tud működni anélkül, hogy egy
            // adminisztrátor bérlőt VÁLASSZON, a választáshoz pedig lista
            // kell. A platform-szintű ÖSSZESÍTÉS ettől külön áll: az `owner`
            // szerepkörhöz kötött saját útvonal, és nem kerüli meg a row
            // level securityt — bérlőnként köt és utólag ad össze.
            //
            // Azért EGY osztály, és azért ez: ha a felsorolás szétszóródik a
            // kontrollerekbe, ez a teszt vagy elveszti az értelmét, vagy
            // minden új képernyőnél újra kell tárgyalni.
            if (str_contains($file->getPathname(), 'Admin/Application/AdminScope.php')) {
                continue;
            }

            // A KÓDBAN, nem a kommentben. Az első alak a puszta előfordulást
            // nézte, és elhasalt egy olyan docblockon, ami azt magyarázza,
            // MIÉRT van ez a határ — egy őr, ami a róla szóló mondatot is
            // szabálysértésnek veszi, nem őr, hanem zaj.
            //
            // A `token_get_all` a nyelvvel olvas, nem mintával: a kommentek
            // és a docblockok kiesnek, a `use`, a típus és a konténer-hívás
            // bent marad.
            $code = '';

            foreach (token_get_all($contents) as $token) {
                if (is_array($token) && in_array($token[0], [T_COMMENT, T_DOC_COMMENT], true)) {
                    continue;
                }

                $code .= is_array($token) ? $token[1] : $token;
            }

            if (str_contains($code, 'TenantDirectory')) {
                $offenders[] = $file->getRelativePathname();
            }
        }
    }

    expect($offenders)->toBe([]);
});

it('van mit őriznie ennek a tesztnek', function () {
    // A konzolban VAN hívója — enélkül az előbbi állítás vákuumban igaz.
    $callers = [];

    foreach ((new Finder)->files()->in(base_path('app/Console'))->name('*.php') as $file) {
        if (str_contains($file->getContents(), 'TenantDirectory')) {
            $callers[] = $file->getRelativePathname();
        }
    }

    expect($callers)->not->toBe([]);
});
