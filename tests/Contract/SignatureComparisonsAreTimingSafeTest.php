<?php

declare(strict_types=1);

use Symfony\Component\Finder\Finder;

/**
 * Aláírást csak `hash_equals` hasonlít, sehol máshol.
 *
 * A kód ma helyes, és pont ezért van erre szerződés: egy `===`-re cserélt
 * összehasonlítás semmilyen teszten nem látszik — mérve, a csere után a teljes
 * készlet zöld marad —, mert az időzítési oldalcsatornát nem lehet
 * tesztkészletből megfogni. Ami megfogható, az hogy a HELYES függvényt hívjuk.
 *
 * Ugyanaz a fajta állítás, mint a float-tilalom: nem a viselkedést méri, hanem
 * a konstrukciót — mert a viselkedés itt nem mérhető.
 */
it('aláírás-összehasonlítás csak hash_equals-szal történik', function () {
    $violations = [];

    foreach (Finder::create()->files()->in(base_path('app'))->name('*.php') as $file) {
        $contents = (string) $file->getContents();

        if (! str_contains($contents, 'hash_hmac')) {
            continue;
        }

        foreach (explode("\n", $contents) as $number => $line) {
            // Egy sor, ami két ÉRTÉKET hasonlít össze, és az egyik aláírásnak
            // nevezi magát. A jobb oldalon változónak kell állnia: a
            // `$offered === null` és a `trim($offered) === ''` jelenlét-
            // ellenőrzés, nem aláírás-összehasonlítás — az első alakom
            // mindkettőt bejelentette, és négy hamis pozitívval indult.
            $compares = preg_match(
                '/\$(expected|offered|signature|signatures)\w*\s*[!=]==\s*\$|\$\w+\s*[!=]==\s*\$(expected|offered|signature|signatures)\w*/i',
                $line
            ) === 1;

            if ($compares && ! str_contains($line, 'hash_equals')) {
                $violations[] = $file->getRelativePathname().':'.($number + 1);
            }
        }
    }

    expect($violations)->toBe([]);
});

it('az ŐR megszólal egy szintetikus párra is', function () {
    // Enélkül ez a teszt a repó mai állapotát méri, nem az őrt.
    $pattern = '/\$(expected|offered|signature|signatures)\w*\s*[!=]==\s*\$|\$\w+\s*[!=]==\s*\$(expected|offered|signature|signatures)\w*/i';

    // Amit el KELL kapnia.
    expect(preg_match($pattern, '        if ($expected === $offered) {'))->toBe(1)
        ->and(preg_match($pattern, '        return $raw !== $signature;'))->toBe(1);

    // És amit NEM: a jelenlét-ellenőrzés nem aláírás-összehasonlítás.
    expect(preg_match($pattern, '        if ($offered === null) {'))->toBe(0)
        ->and(preg_match($pattern, "        if (trim(\$offered) === '') {"))->toBe(0);
});
