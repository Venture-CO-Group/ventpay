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
