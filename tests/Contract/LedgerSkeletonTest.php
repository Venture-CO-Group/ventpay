<?php

declare(strict_types=1);

use App\Modules\Ledger\Domain\Contracts\Ledger;
use Symfony\Component\Finder\Finder;

it('a leképzés még nincs implementálva — az M4 dolga', function () {
    // A packet szándékosan csontváz: esemény → tétel leképzés aranyminta-
    // fixture nélkül csendben rossz könyvelést ír, és az M4 hozza a fixture-öket.
    $offenders = [];
    $finder = (new Finder)->files()->in(base_path('app/Modules/Ledger'))->name('*.php');

    foreach ($finder as $file) {
        $contents = $file->getContents();

        foreach ([
            'LedgerMapper',
            'subscription.created',
            'payment.succeeded',
            'billing_document.finalized',
        ] as $needle) {
            if (str_contains($contents, $needle)) {
                $offenders[] = $file->getRelativePathname().' → '.$needle;
            }
        }
    }

    expect($offenders)->toBe([]);
});

it('a ledgerbe egyetlen belépési pont vezet', function () {
    // Aki közvetlenül a journal táblákba ír, kikerüli a kiegyenlítettség
    // ellenőrzését, az auditsort és az egy-devizás szabályt.
    $offenders = [];
    $finder = (new Finder)->files()->in(base_path('app/Modules'))->name('*.php');

    foreach ($finder as $file) {
        if (str_contains($file->getPathname(), 'Ledger/Infrastructure/LedgerPoster.php')) {
            continue;
        }

        $contents = $file->getContents();

        foreach (["table('journal_entries')", "table('journal_lines')"] as $needle) {
            if (str_contains($contents, $needle)) {
                $offenders[] = $file->getRelativePathname().' → '.$needle;
            }
        }
    }

    expect($offenders)->toBe([]);
});

it('az owner-only snapshotot az alkalmazáskód nem olvassa', function () {
    // A `ledger_balances_snapshot` minden tenant egyenlegét tartalmazza, és
    // nem vonatkozik rá RLS. Csak a migráció hozza létre és a frissítő parancs
    // nyúl hozzá; bármi más az alkalmazáskódban tenantok közti szivárgás.
    $allowed = [
        'app/Console/Commands/VentpayRefreshLedgerBalancesCommand.php',
    ];

    $offenders = [];
    $finder = (new Finder)->files()->in(base_path('app'))->name('*.php');

    foreach ($finder as $file) {
        $relative = 'app/'.$file->getRelativePathname();

        if (in_array($relative, $allowed, true)) {
            continue;
        }

        if (str_contains($file->getContents(), 'ledger_balances_snapshot')) {
            $offenders[] = $relative;
        }
    }

    expect($offenders)->toBe([]);
});

it('az egyenleg hivatalos válasza a tételek összegzése, nem a nézet', function () {
    // A materializált nézet elavult adat. A Ledger::balance() ezért a sorokat
    // összegzi — ha egyszer a nézetre váltana, a hívó csendben kapna régi
    // számot ott, ahol a mai állást kérte.
    $poster = file_get_contents(base_path('app/Modules/Ledger/Infrastructure/LedgerPoster.php'));

    expect($poster)->toContain("table('journal_lines')")
        ->and($poster)->not->toContain('ledger_balances');
});

it('a ledger nem hivatalos forrás, amíg a kapcsoló hamis', function () {
    // HUMAN-QUEUE #1: a számlatükröt könyvelőnek kell átnéznie.
    expect(app(Ledger::class)->isAuthoritative())->toBeFalse();
});

it('a kapcsoló alapértelmezése hamis a példa env fájlban', function () {
    expect(file_get_contents(base_path('.env.example')))->toContain('LEDGER_AUTHORITATIVE=false');
});

it('az éles kapcsolók valódi boolean értékek', function (string $switch) {
    // Egy "" vagy "off" értékű kapcsoló csak véletlenül olvasódik hamisnak.
    expect(config('ventpay.live.'.$switch))->toBeBool();
})->with(['payments', 'invoicing', 'fx', 'ledger_authoritative']);

it('a HUMAN-QUEUE tartalmazza a számlatükör-kaput', function () {
    expect(file_get_contents(base_path('HUMAN-QUEUE.md')))
        ->toContain('Számlatükör jóváhagyása könyvelővel')
        ->toContain('LEDGER_AUTHORITATIVE');
});
