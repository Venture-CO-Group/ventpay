<?php

declare(strict_types=1);

/**
 * A hatodik tiltás, szerződéses tesztként (`.claude/rules/testing.md`).
 *
 * A ventPay nem oszt fiskális sorszámot és nem hív NAV-ot. Ez a két állítás
 * kódban könnyen elromlik úgy, hogy semmi nem bukik el: egy „ideiglenes"
 * sorszámgenerátor egy üres adatbázison tökéletesen működik, és egy NAV-hívás
 * egy adapterben elfér. Mindkettő jogi kérdés, nem műszaki.
 */
function invoicing_sources(): array
{
    $files = [];
    $iterator = new RecursiveIteratorIterator(new RecursiveDirectoryIterator(base_path('app')));

    foreach ($iterator as $file) {
        if ($file->isFile() && $file->getExtension() === 'php') {
            $files[$file->getPathname()] = (string) file_get_contents($file->getPathname());
        }
    }

    return $files;
}

it('semmi nem hív adóhatósági végpontot', function () {
    // Az invoicer dolga. Egy közvetlen hívás itt azt jelentené, hogy a ventPay
    // adatszolgáltatóvá vált, a hozzá tartozó kötelezettségekkel.
    $offenders = [];

    foreach (invoicing_sources() as $path => $source) {
        if (preg_match('/onlineszamla|nav\.gov\.hu|szamlazasi-?adatszolgaltatas/i', $source) === 1) {
            $offenders[] = str_replace(base_path().'/', '', $path);
        }
    }

    expect($offenders)->toBe([]);
});

it('a fiskális sorszámot egyetlen hely írja, és a szolgáltató válaszából', function () {
    // Nem stílus kérdése. Ha két hely írhatja, akkor a második előbb-utóbb
    // olyat ír, amit nem a szolgáltatótól kapott.
    $writers = [];

    foreach (invoicing_sources() as $path => $source) {
        if (str_contains($source, "'number' =>")) {
            $writers[] = str_replace(base_path().'/', '', $path);
        }
    }

    expect($writers)->toBe(['app/Modules/Invoicing/Infrastructure/DatabaseFiscalIssuance.php']);

    $source = (string) file_get_contents(base_path($writers[0]));

    // És abból, ami visszajött — nem egy számlálóból, nem egy véletlenből.
    expect($source)->toContain("'number' => \$result->number");
});

it('az Invoicing modul nem tart sorszámlálót', function () {
    $offenders = [];

    foreach (invoicing_sources() as $path => $source) {
        if (! str_contains($path, '/Modules/Invoicing/')) {
            continue;
        }

        // Egy MAX(number)+1 minta pontosan az a „csak amíg nincs
        // szolgáltató" megoldás, amit a tiltás tilt.
        if (preg_match('/max\(\s*[\'"]number|increment\(\s*[\'"]number/i', $source) === 1) {
            $offenders[] = str_replace(base_path().'/', '', $path);
        }
    }

    expect($offenders)->toBe([]);
});
