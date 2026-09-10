<?php

declare(strict_types=1);

use Symfony\Component\Finder\Finder;

it('nem használ lebegőpontos oszloptípust pénzre a migrációkban', function () {
    $violations = [];
    $finder = (new Finder)->files()->in(base_path('database/migrations'))->name('*.php');

    foreach ($finder as $file) {
        $contents = $file->getContents();

        foreach (['->decimal(', '->float(', '->double(', '->unsignedDecimal('] as $needle) {
            if (str_contains($contents, $needle)) {
                $violations[] = "{$file->getRelativePathname()} → {$needle}";
            }
        }
    }

    expect($violations)->toBe([]);
});

it('nem használ float típusjelölést pénzt kezelő osztályokban', function () {
    $violations = [];
    $finder = (new Finder)->files()->in(base_path('app/Modules'))->name('*.php');

    foreach ($finder as $file) {
        $contents = $file->getContents();

        if (! str_contains($contents, 'Money')) {
            continue;
        }

        foreach (['float $', ': float', 'floatval(', '(float)'] as $needle) {
            if (str_contains($contents, $needle)) {
                $violations[] = "{$file->getRelativePathname()} → {$needle}";
            }
        }
    }

    expect($violations)->toBe([]);
});

it('nem tartalmaz saját users táblát vagy jelszó oszlopot', function () {
    $violations = [];
    // Also under app/Modules: a Schema::create('users', …) in a module's
    // Infrastructure layer would be just as much a local identity store.
    $finder = (new Finder)->files()
        ->in([base_path('database/migrations'), base_path('app/Modules')])
        ->name('*.php');

    foreach ($finder as $file) {
        $contents = $file->getContents();

        foreach (["create('users'", "'password'", '->password('] as $needle) {
            if (str_contains($contents, $needle)) {
                $violations[] = "{$file->getRelativePathname()} → {$needle}";
            }
        }
    }

    expect($violations)->toBe([]);
});

it('nem generál fiskális sorszámot', function () {
    $violations = [];
    $finder = (new Finder)->files()->in(base_path('app/Modules'))->name('*.php');

    foreach ($finder as $file) {
        $contents = $file->getContents();

        foreach (['generateInvoiceNumber', 'nextInvoiceNumber', 'fiscal_number_sequence'] as $needle) {
            if (str_contains($contents, $needle)) {
                $violations[] = "{$file->getRelativePathname()} → {$needle}";
            }
        }
    }

    expect($violations)->toBe([]);
});
