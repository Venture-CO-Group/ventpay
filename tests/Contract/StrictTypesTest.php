<?php

declare(strict_types=1);

use Symfony\Component\Finder\Finder;

/**
 * PHP decides coercion at the *call site*, not in the class being called.
 *
 * From a file without strict_types, Money::of('127.00', $eur) quietly becomes
 * 127 and Money::of(127.5, $eur) becomes 127 with only an E_DEPRECATED notice
 * — which production error_reporting usually drops. The type declarations in
 * the money kernel are therefore only a gate if every caller is strict, and
 * that is what this test enforces.
 */
it('minden PHP fájl kikényszeríti a strict_types-ot', function (string $directory) {
    $offenders = [];
    $finder = (new Finder)->files()
        ->in(base_path($directory))
        // Generated caches are not source, and they are gitignored.
        ->exclude('cache')
        ->name('*.php');

    foreach ($finder as $file) {
        if (! str_contains($file->getContents(), 'declare(strict_types=1)')) {
            $offenders[] = $directory.'/'.$file->getRelativePathname();
        }
    }

    expect($offenders)->toBe([]);
})->with(['app', 'config', 'database', 'routes', 'tests', 'bootstrap']);

it('a Money hívási helyei strictek, tehát a típusjelölés kapu', function () {
    // Egy nem-strict hívó a teljes védelmet kikerüli, ezért a fenti teszt a
    // pénzkernel egyik legfontosabb őre — itt csak kimondjuk, miért.
    $callers = [];
    $finder = (new Finder)->files()->in(base_path('app'))->name('*.php');

    foreach ($finder as $file) {
        $contents = $file->getContents();

        if (str_contains($contents, 'Money::of(') && ! str_contains($contents, 'declare(strict_types=1)')) {
            $callers[] = $file->getRelativePathname();
        }
    }

    expect($callers)->toBe([]);
});
