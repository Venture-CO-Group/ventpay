<?php

declare(strict_types=1);

/**
 * The application role cannot create tables, on purpose. Every place that runs
 * a migration therefore has to name the owner connection — and Laravel offers
 * no config key that would do it for us, so this is the guard.
 */
$callSites = [
    'Makefile',
    '.github/workflows/ci.yml',
    // composer.json's setup script ran on the default connection, which is
    // the application role: it would have failed at the first create table,
    // but only by accident of a privilege it might one day be given.
    'composer.json',
];

it('minden migrációs hívás az owner kapcsolatot nevezi meg', function () use ($callSites) {
    $violations = [];

    foreach ($callSites as $file) {
        $lines = file(base_path($file), FILE_IGNORE_NEW_LINES) ?: [];

        foreach ($lines as $number => $line) {
            if (preg_match('/artisan\s+migrate(:[a-z]+)?\b/', $line) !== 1) {
                continue;
            }

            if (! str_contains($line, '--database=pgsql_owner')) {
                $violations[] = $file.':'.($number + 1).' → '.trim($line);
            }
        }
    }

    expect($violations)->toBe([]);
});

it('a migrációs konfiguráció nem hordoz néma connection kulcsot', function () {
    // Laravel reads only `table` from database.migrations; a connection key
    // there looks like it works and does nothing.
    expect(config('database.migrations'))->not->toHaveKey('connection');
});

it('az alkalmazás kapcsolata nem az owner', function () {
    expect(config('database.connections.pgsql.username'))
        ->not->toBe(config('database.connections.pgsql_owner.username'));
});
