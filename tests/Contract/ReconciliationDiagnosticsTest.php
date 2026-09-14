<?php

declare(strict_types=1);

use Symfony\Component\Finder\Finder;

/**
 * A platform-szintű jelzések nem a bérlő eredményén utaznak — és nem is
 * kerülhetnek a bérlő elé.
 *
 * A `ReconciliationDiagnostics` tartalma a HUMAN-QUEUE #32 miatt tartósan MÁS
 * bérlők régi hivatkozása lesz, nem gazdátlan pénz. Egy admin végpont, ami a
 * `run()` kimenetét adja vissza, egy kézmozdulatnyira van attól, hogy ezt
 * megjelenítse — és az a packet első review-jának blokkolója, visszatérve egy
 * másik ajtón. A típusok szétválasztása konvenció; ez az őr a határ.
 */
it('a diagnosztikát csak konzol-kód olvassa', function () {
    $offenders = [];

    $allowed = [
        // A Ledger szolgáltatja: a kontraktus, a két érték-objektum és a
        // megvalósítás.
        'Ledger/Domain/Contracts/Reconciliation.php',
        'Ledger/Domain/Reconciliation/ReconciliationDiagnostics.php',
        'Ledger/Domain/Reconciliation/ReconciliationOutcome.php',
        'Ledger/Infrastructure/DatabaseReconciliation.php',
    ];

    // A `TenantDirectoryTest` három könyvtárát járjuk be. A saját
    // docblockunk fenyegetésként egy admin VÉGPONTOT nevez meg, az pedig
    // `app/Http` alá kerül — az őr eddig pont azt a helyet nem nézte, amiért
    // megszületett.
    $directories = array_values(array_filter(
        [base_path('app/Modules'), base_path('app/Http'), base_path('app/Support')],
        is_dir(...),
    ));

    foreach ((new Finder)->files()->in($directories)->name('*.php') as $file) {
        $path = $file->getRelativePathname();

        foreach ($allowed as $exception) {
            if (str_contains($path, $exception)) {
                continue 2;
            }
        }

        $contents = $file->getContents();

        if (str_contains($contents, 'ReconciliationDiagnostics') || str_contains($contents, '->diagnostics')) {
            $offenders[] = $path;
        }
    }

    expect($offenders)->toBe([]);
});

it('van mit őriznie ennek a tesztnek', function () {
    // A konzolban VAN olvasója — enélkül az előbbi állítás vákuumban igaz.
    $readers = [];

    foreach ((new Finder)->files()->in(base_path('app/Console'))->name('*.php') as $file) {
        if (str_contains($file->getContents(), '->diagnostics')) {
            $readers[] = $file->getRelativePathname();
        }
    }

    expect($readers)->not->toBe([]);
});
