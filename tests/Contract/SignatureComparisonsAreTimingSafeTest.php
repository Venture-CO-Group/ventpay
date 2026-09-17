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
 * AZ ELSŐ ALAKJA KÉT HELYET NEM FEDETT — pont azt a kettőt, amit a hozzá
 * tartozó kör módosított. A minta „puszta változót" követelt legalább az egyik
 * oldalon, egy négyelemű névlistából; a `SimplePayClient` viszont
 * `hash_equals($this->sign($raw), trim($offered))` és `hash_equals($body, $raw)`
 * alakban hasonlít. Mindkettőt `===`-re cserélve az őr zöld maradt. Az önmérése
 * ráadásul KITALÁLT sorokon állított, amik a repóban nem fordulnak elő, tehát a
 * hamis biztonságot sem tudta jelezni.
 *
 * Most a szabály egyszerűbb és tágabb: egy `hash_hmac`-et használó fájlban
 * minden `===`/`!==` gyanús, kivéve a jelenlét-ellenőrzéseket (`null`, `''`,
 * literál, szám). És az önmérés a REPÓ valódi sorainak `===`-re írt alakját
 * használja.
 */

/**
 * @return list<string>
 */
function unsafe_signature_comparisons(): array
{
    $violations = [];

    foreach (Finder::create()->files()->in(base_path('app'))->name('*.php') as $file) {
        $contents = (string) $file->getContents();

        // Csak ott, ahol egyáltalán van mit összehasonlítani.
        if (! str_contains($contents, 'hash_hmac')) {
            continue;
        }

        foreach (explode("\n", $contents) as $number => $line) {
            if (looks_like_signature_comparison($line)) {
                $violations[] = $file->getRelativePathname().':'.($number + 1);
            }
        }
    }

    sort($violations);

    return $violations;
}

/**
 * Két ÉRTÉK összehasonlítása egy kriptót használó fájlban, konstans idejű
 * függvény nélkül.
 */
function looks_like_signature_comparison(string $line): bool
{
    if (str_contains($line, 'hash_equals') || preg_match('/[!=]==/', $line) !== 1) {
        return false;
    }

    // Jelenlét- és alak-ellenőrzés, nem összehasonlítás: `=== null`,
    // `=== ''`, `!== 1` és társaik. Ezek a kriptó ELŐTT állnak, nem helyette.
    // A sor VÉGE is lezárás: egy többsoros feltétel első fele
    // (`return $id === null`) ugyanúgy jelenlét-ellenőrzés.
    if (preg_match("/[!=]==\\s*(null|''|\"\"|-?\\d+|true|false|\\[\\])\\s*([;)&|]|$)/i", $line) === 1) {
        return false;
    }

    // Ami marad: két kifejezés egyenlőségének vizsgálata ott, ahol HMAC is van.
    return preg_match('/[!=]==\s*[\$\w]/', $line) === 1;
}

it('aláírás-összehasonlítás csak hash_equals-szal történik', function () {
    expect(unsafe_signature_comparisons())->toBe([]);
});

it('az ŐR a REPÓ valódi sorain is megszólal, nem csak kitaláltakon', function () {
    // EGYSZERES idézőjel mindenhol. A dupla idézőjelben a PHP interpolál, és
    // a `$offered`/`$key` eltűnt volna a saját mérésemből — az őr pont azon a
    // két soron ment volna át, amit ellenőrizni akart.
    //
    // A korábbi önmérés szintetikus sorokat állított, amik sehol nem
    // fordulnak elő — és a két valódi, fedetlen helyszínt épp ezért nem
    // jelezte. Ezek a sorok a `SimplePayClient`-ből és a verifierekből valók,
    // `hash_equals` nélküli alakra írva.
    $wouldBeUnsafe = [
        'return $this->sign($raw) === trim($offered);',
        'if ($body === $raw || $this->sign($body) === (string) $response->header(\'Signature\')) {',
        'if ($expected !== $offered) {',
        'return $expected === $signature;',
    ];

    foreach ($wouldBeUnsafe as $line) {
        expect(looks_like_signature_comparison($line))->toBeTrue($line);
    }

    // És amit NEM szabad jelentenie: a jelenlét-ellenőrzések, amik a kriptó
    // előtt állnak.
    $safe = [
        'if ($offered === null) {',
        'if (\$offered === null || trim(\$offered) === \'\') {',
        'if ($timestamp === null || $signatures === []) {',
        'if (\$key === \'v1\' && count(\$signatures) < self::MAX_SIGNATURES) {',
        'return hash_equals($this->sign($raw), trim($offered));',
    ];

    foreach ($safe as $line) {
        expect(looks_like_signature_comparison($line))->toBeFalse($line);
    }
});
