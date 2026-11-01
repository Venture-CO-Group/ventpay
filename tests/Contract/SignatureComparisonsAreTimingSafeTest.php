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

    foreach (files_scanned_for_signatures() as $path => $contents) {
        foreach (explode("\n", $contents) as $number => $line) {
            if (looks_like_signature_comparison($line)) {
                $violations[] = $path.':'.($number + 1);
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
    // A felmentett részeket KIVESSZÜK a sorból, nem a sort mentjük fel
    // miattuk. Az első alakom sor-szintű kivételt adott, és emiatt a
    // `return $offered !== null && $this->sign($raw) === trim($offered);`
    // egysoros — egy teljesen hihető átírás — észrevétlen maradt: a jelenlét-
    // ellenőrzés felmentette a mellette álló, nem konstans idejű
    // összehasonlítást is. Egy sor két összehasonlítást is tarthat, és az
    // elsőtől a második nem lesz biztonságos.
    $rest = preg_replace(
        [
            // A helyes hívás, teljes egészében — LUSTA kvantorral. Mohóan a
            // soron belüli UTOLSÓ zárójelig mindent kitörölt, tehát egy
            // `if (hash_equals($a, $b) && $sig === $offered) {` alakban a
            // második, nem biztonságos összehasonlítás is eltűnt. A tesztbe
            // vett eset csak azért működött, mert utána nem állt zárójel.
            '/hash_equals\s*\([^;]*?\)/',
            // Jelenlét- és alak-ellenőrzés, és az osztály-KONSTANSHOZ
            // hasonlítás (`=== self::HEADER`), ami nem titok.
            //
            // A lezáró horgony visszakerült: nélküle a `null` és a `true`
            // ELŐTAGKÉNT ráillett egy konstans nevére, és a
            // `$sig === NULLABLE_SIG` néma maradt. És a konstans neve
            // NAGYBETŰS — `::\w+` a statikus METÓDUSHÍVÁST is felmentette,
            // vagyis pont azt, amiért ez az őr létezik:
            // `$offered === Config::get('…secret')`.
            "/[!=]==\s*(null|''|\"\"|-?\d+|true|false|\[\]|(?:self|static|[A-Z]\w*)::[A-Z_][A-Z0-9_]*)\s*([;)&|]|$)/",
        ],
        '',
        $line
    ) ?? $line;

    return preg_match('/[!=]==\s*[\$\w]/', $rest) === 1;
}

/**
 * Amit az őr egyáltalán megnéz — EGY pásztázó, amit mindkét állítás használ.
 *
 * Az első alakom két külön Findert tartott: a szkennelőt és egy MÁSOLATÁT a
 * „melyik fájlokat nézi" állításhoz. Mérve: az IGAZI ciklus `->name()`-jét
 * `'*.txt'`-re rontva mind a három teszt zöld maradt — a másolat becsületesen
 * jelentette, hogy a fájlok ott vannak, miközben az őr nullát nézett. Pont az
 * az alak, amit ez a fájl lezártnak mond.
 *
 * @return array<string, string> relatív útvonal => tartalom
 */
function files_scanned_for_signatures(): array
{
    $scanned = [];

    foreach (Finder::create()->files()->in(base_path('app'))->name('*.php') as $file) {
        $contents = (string) $file->getContents();

        // Csak ott, ahol egyáltalán van mit összehasonlítani.
        // Elavon's push signature is a digest, not an HMAC (2026-11-01):
        // a file that builds one is a file that compares one.
        if (str_contains($contents, 'hash_hmac') || str_contains($contents, "hash('sha512'")) {
            $scanned[$file->getRelativePathname()] = $contents;
        }
    }

    ksort($scanned);

    return $scanned;
}

it('aláírás-összehasonlítás csak hash_equals-szal történik', function () {
    expect(unsafe_signature_comparisons())->toBe([]);
});

it('az őr a VALÓDI aláíró helyeket nézi, nem nulla fájlt', function () {
    // A pásztázó fele mérés nélkül volt: a `->name('*.php')`-t elrontva vagy a
    // fájlszűrőt kilőve az őr NULLA fájlt nézett, és zölden jelentette, hogy
    // nincs sértés. Ugyanaz az alak, ami maga a B8 volt.
    expect(array_keys(files_scanned_for_signatures()))->toContain(
        'Modules/Payments/Infrastructure/SimplePay/SimplePayClient.php',
        'Modules/Payments/Infrastructure/SimplePay/SimplePayWebhookVerifier.php',
        'Modules/Payments/Infrastructure/Stripe/StripeWebhookVerifier.php',
        'Modules/Payments/Infrastructure/Elavon/ElavonWebhookVerifier.php',
    );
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
        // Egy soron két összehasonlítás: a jelenlét-ellenőrzés nem menti fel a
        // mellette állót.
        'return $offered !== null && $this->sign($raw) === trim($offered);',
        '$ok = hash_equals($a, $b) && $sig === $offered;',
        // Ugyanez zárójelben — a mohó kvantor ezt elnyelte.
        'if (hash_equals($a, $b) && $sig === $offered) {',
        'if (! hash_equals($this->sign($raw), $offered) || $expected === $signature) {',
        // Konstans-előtagú név és statikus hívás: egyik sem mentesség.
        'if ($sig === NULLABLE_SIG) {',
        'return $offered === static::sign($raw);',
        'if ($offered === Config::get(\'ventpay.payments.simplepay.secret\')) {',
        // A LEZÁRÓ HORGONY egyedül: horgony nélkül a `null` előtagként
        // felmentené ezt a nevet.
        'if ($sig === nullSignature) {',
        // A NAGYBETŰS konstansszabály egyedül. A horgony ezen a soron
        // TELJESÜL (zárójel követi), tehát a horgony elvétele nem változtat
        // rajta — így ez a sor pontosan azt az egy dolgot méri, hogy a
        // `::\w+` mentesség KISBETŰS nevet is felmentene.
        'if ($sig === self::signature) {',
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
        'if (strtolower($name) === self::HEADER && $value !== \'\') {',
    ];

    foreach ($safe as $line) {
        expect(looks_like_signature_comparison($line))->toBeFalse($line);
    }
});
