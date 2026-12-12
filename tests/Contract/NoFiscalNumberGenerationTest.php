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
    // Nem csak az `app/`. Egy `create sequence fiscal_numbers` vagy egy
    // sorszámot előállító trigger a migrációk közt születne meg a
    // legkényelmesebben — pont ott, ahol egy app-only keresés nem látja.
    foreach (['app', 'database', 'routes'] as $directory) {
        $iterator = new RecursiveIteratorIterator(new RecursiveDirectoryIterator(base_path($directory)));

        foreach ($iterator as $file) {
            if ($file->isFile() && $file->getExtension() === 'php') {
                $files[$file->getPathname()] = (string) file_get_contents($file->getPathname());
            }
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
        // Named, not a directory: this controller's `number` is a RESPONSE
        // field (`GET /v1/invoices`, Vemoa M3.4), the invoicer's number read
        // back — it writes no table.
        $isResponseField = str_ends_with($path, 'Modules/Invoicing/Http/Controllers/InvoiceController.php')
            || str_ends_with($path, 'Modules/Invoicing/Http/Controllers/MerchantFiscalDocumentController.php');

        if (! str_contains($path, '/Modules/Invoicing/') || $isResponseField) {
            // Más modul sorszámozott tételsora nem ennek a tesztnek a dolga;
            // a fiskális szám az Invoicingban él.
            continue;
        }

        if (preg_match("/'number'\s*=>/", $source) === 1) {
            $writers[] = str_replace(base_path().'/', '', $path);
        }
    }

    // The platform's own issuance and — V7b — the merchants' (a document issued in the merchant's
    // name, from the merchant's own invoicer account): two writers, and the same rule for each.
    expect($writers)->toBe([
        'app/Modules/Invoicing/Infrastructure/DatabaseFiscalIssuance.php',
        'app/Modules/Invoicing/Infrastructure/DatabaseMerchantFiscalIssuance.php',
    ]);

    foreach ($writers as $writer) {
        // És abból, ami visszajött — nem egy számlálóból, nem egy véletlenből.
        expect((string) file_get_contents(base_path($writer)))->toContain("'number' => \$result->number");
    }
});

it('az Invoicing modul nem tart sorszámlálót', function () {
    $offenders = [];

    foreach (invoicing_sources() as $path => $source) {
        if (! str_contains($path, '/Modules/Invoicing/')) {
            continue;
        }

        // Egy MAX(number)+1 minta pontosan az a „csak amíg nincs
        // szolgáltató" megoldás, amit a tiltás tilt.
        // Tágabban, mint a kézenfekvő alak: a `DB::raw('max(number)')`, a
        // `selectRaw` és a `orderByDesc('number')->first()` + 1 mind ugyanaz a
        // számláló, más ruhában.
        $counterShapes = '/max\s*\(\s*[\'"]?number'
            .'|increment\(\s*[\'"]number'
            .'|orderByDesc\(\s*[\'"]number'
            .'|orderBy\(\s*[\'"]number[\'"]\s*,\s*[\'"]desc'
            .'|selectRaw\([^)]*number/i';

        if (preg_match($counterShapes, $source) === 1) {
            $offenders[] = str_replace(base_path().'/', '', $path);
        }
    }

    expect($offenders)->toBe([]);
});
