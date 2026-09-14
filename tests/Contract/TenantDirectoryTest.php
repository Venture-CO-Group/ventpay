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

            if (str_contains($contents, 'TenantDirectory')) {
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
