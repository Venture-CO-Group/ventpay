<?php

declare(strict_types=1);

/**
 * Egy konfigurációs fájlban egy kulcs egyszer szerepel.
 *
 * Ez a teszt egy valódi hibából született: az `invoicing` kulcs kétszer került
 * a `config/ventpay.php`-be, és a PHP CSENDBEN az utolsót tartja meg. A
 * korábbi — a `driver`-rel — eltűnt volna, és a hiba nem konfigurációs
 * hibaként jelentkezett volna, hanem úgy, hogy a rendszer a null drivert
 * használja, miközben a fájlban ott áll, hogy mást kellene.
 */
it('a ventpay konfigurációban nincs duplikált felső szintű kulcs', function () {
    $source = (string) file_get_contents(config_path('ventpay.php'));

    preg_match_all("/^    '([a-z_]+)' => \[/m", $source, $matches);

    $keys = $matches[1];
    $duplicates = array_keys(array_filter(array_count_values($keys), fn (int $count): bool => $count > 1));

    expect($duplicates)->toBe([], 'duplikált konfigurációs kulcs: '.implode(', ', $duplicates));

    // És van mit őriznie: ha a minta egyszer nem illeszkedik semmire, a teszt
    // üresen zöld lenne, és pont azt nem venné észre, amiért megírtuk.
    expect(count($keys))->toBeGreaterThan(8);
});

it('minden éles kapcsoló alapértéke hamis', function () {
    // A hatodik fejezet: mind alapértelmezés false, és a teljes tesztkészlet
    // nulla hitelesítő adattal fut le.
    /** @var array<string, bool> $switches */
    $switches = config('ventpay.live');

    foreach ($switches as $name => $value) {
        expect($value)->toBeFalse("a(z) {$name} kapcsoló alapból be van kapcsolva");
    }

    expect(array_keys($switches))->toContain('payments', 'invoicing', 'fx', 'ledger_authoritative');
});

it('a „nincs ilyen bizonylat" hibakód ismert, nem üres', function () {
    // Három packeten át üres volt, „a #3 majd kitölti" indoklással — közben a
    // szolgáltató lekérdező dokumentációja kimondja: *„Missing data: invoice
    // xml (unknown invoice number, order number or external identifier)"*,
    // 7-es kóddal. Üresen hagyva minden elutasítás „nem tudtuk megkérdezni",
    // tehát EGYETLEN időtúllépés a bizonylat mind a nyolc kísérletét egy
    // lekérdezésre égeti el, ami soha nem tud feloldódni — és `abandoned`
    // lesz, számla nélkül, kézi munkaként.
    //
    // A kapu attól még nyitva van (sandbox-megerősítés kell), de az már nem
    // igaz, hogy senki nem tudja az értéket.
    expect(config('ventpay.invoicing.szamlazz.not_found_codes'))->toBe(['7']);
});
