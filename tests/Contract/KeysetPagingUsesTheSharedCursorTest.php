<?php

declare(strict_types=1);

/**
 * Minden keyset-lapozó lekérdezés a közös kurzort használja.
 *
 * A dekódoló három review kör alatt lett helyes (`KeysetCursor` docblockja
 * sorolja, mi bukott el és miért). Egy modul, ami a `(created_at, id) > (?, ?)`
 * feltételt a saját dekódolt értékeivel köti, mindhárom hibát újra el tudja
 * követni — és semmi más nem venné észre, mert a boldog úton ugyanúgy
 * működik.
 */
/**
 * A forrás kommentek nélkül, a PHP saját tokenizálójával.
 *
 * Az első futás a `KeysetCursor` docblockját jelölte meg — azt a mondatot,
 * ami a feltételt MAGYARÁZZA. Ugyanez a hiba volt már a sablon-őrben és a
 * `TenantDirectory` őrében is: egy őr, ami a róla szóló mondatot is
 * szabálysértésnek veszi, zaj. Nyelvvel olvasunk, nem mintával.
 */
function code_without_comments(string $source): string
{
    $code = '';

    foreach (token_get_all($source) as $token) {
        if (is_array($token) && in_array($token[0], [T_COMMENT, T_DOC_COMMENT], true)) {
            continue;
        }

        $code .= is_array($token) ? $token[1] : $token;
    }

    return $code;
}

it('aki keyset-feltételt köt, az a KeysetCursor határát köti', function () {
    $offences = [];

    $files = new RecursiveIteratorIterator(new RecursiveDirectoryIterator(app_path('Modules')));

    foreach ($files as $file) {
        if (! $file->isFile() || $file->getExtension() !== 'php') {
            continue;
        }

        $source = code_without_comments((string) file_get_contents($file->getPathname()));

        if (preg_match('/\(\s*created_at\s*,\s*id\s*\)\s*>\s*\(\s*\?\s*,\s*\?\s*\)/', $source) !== 1) {
            continue;
        }

        if (! str_contains($source, 'KeysetCursor::decode(') || ! str_contains($source, '->boundary()')) {
            $offences[] = str_replace(base_path().'/', '', $file->getPathname());
        }
    }

    expect($offences)->toBe(
        [],
        "Saját kurzor-dekódolás a közös helyett:\n".implode("\n", $offences)
    );
});

it('a teszt MÉR is: van legalább egy keyset-lekérdezés, amit vizsgál', function () {
    // Enélkül az előző állítás vákuumban igaz: ha a minta elcsúszik és
    // semmire nem illeszkedik, minden zöld.
    $source = code_without_comments(
        (string) file_get_contents(app_path('Modules/Subscriptions/Infrastructure/DatabaseSubscriptionBrowse.php'))
    );

    expect(preg_match('/\(\s*created_at\s*,\s*id\s*\)\s*>\s*\(\s*\?\s*,\s*\?\s*\)/', $source))->toBe(1);
});
