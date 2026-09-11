<?php

declare(strict_types=1);

use Symfony\Component\Finder\Finder;

it('két tesztfájl nem deklarál azonos nevű globális függvényt', function () {
    // Pest minden tesztfájlt ugyanabba a processzbe tölt be, tehát két azonos
    // nevű segédfüggvény fatális hibával áll meg — nem egy teszt bukik el,
    // hanem az egész készlet le sem fut. Háromszor futottam bele ugyanebbe,
    // mire őrt tettem rá.
    $declarations = [];

    $finder = (new Finder)->files()->in(base_path('tests'))->name('*.php');

    foreach ($finder as $file) {
        preg_match_all('/^function\s+([a-zA-Z_][a-zA-Z0-9_]*)\s*\(/m', $file->getContents(), $matches);

        foreach ($matches[1] as $name) {
            $declarations[$name][] = $file->getRelativePathname();
        }
    }

    $collisions = array_filter($declarations, fn (array $files): bool => count($files) > 1);

    expect($collisions)->toBe([]);
});
