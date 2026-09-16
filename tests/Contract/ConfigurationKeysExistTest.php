<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Config;

/**
 * Every `ventpay.*` key the code reads has to exist in the configuration.
 *
 * Born from a real one: PendingVaultArchive guarded on
 * `ventpay.live.ventvault_enabled` while the switch actually lives at
 * `ventpay.family.ventvault_enabled`. Nothing failed — a missing key reads as
 * null, the guard never fired, and the test that covered it was green because
 * it had set the misspelled key itself. Live, VENTVAULT_ENABLED=true would
 * have gone on writing unencrypted invoices to a local disk.
 *
 * That is the shape to catch: a typo in a config key is not an error anywhere
 * in PHP or Laravel. It is a silent default, and on a live switch the silent
 * default is the dangerous side.
 */
it('minden olvasott ventpay konfigurációs kulcs létezik', function () {
    $files = [];
    $iterator = new RecursiveIteratorIterator(new RecursiveDirectoryIterator(base_path('app')));

    foreach ($iterator as $file) {
        if ($file->isFile() && $file->getExtension() === 'php') {
            $files[] = $file->getPathname();
        }
    }

    $missing = [];

    foreach ($files as $path) {
        $source = (string) file_get_contents($path);

        // Only actual configuration reads. The same string shape is also a
        // session key, a request attribute and a Postgres GUC name elsewhere
        // in the app, and none of those belong in config/ventpay.php.
        preg_match_all(
            "/(?:\\bconfig\\(|Config::(?:get|has|string|integer|boolean|array)\\()\\s*'(ventpay\\.[a-z0-9_.]+)'/i",
            $source,
            $matches
        );

        foreach ($matches[1] as $key) {
            if (str_ends_with($key, '.')) {
                // Futásidőben kiegészülő előtag
                // (`'ventpay.ledger.mappings.'.$event->name`). Az őr nem esik
                // ki: MAGÁNAK AZ ELŐTAGNAK léteznie kell — különben egy
                // elgépelt `ventpay.ledger.mapping.` ugyanúgy átcsúszna, mint
                // az a hiba, amiért ez a teszt megszületett.
                if (! Config::has(rtrim($key, '.'))) {
                    $missing[] = str_replace(base_path().'/', '', $path).': '.$key;
                }

                continue;
            }

            if (! Config::has($key)) {
                $missing[] = str_replace(base_path().'/', '', $path).': '.$key;
            }
        }
    }

    expect($missing)->toBe([], "Nem létező konfigurációs kulcsot olvas a kód:\n".implode("\n", $missing));
});
