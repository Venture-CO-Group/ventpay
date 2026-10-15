<?php

declare(strict_types=1);

/**
 * HUMAN-QUEUE #108: `gateway_accounts.new_charges_stopped_reason` and
 * `usage_records.void_reason` are dropped one release AFTER the code stops
 * naming them — blue/green runs the migration while the previous release still
 * serves. v1.11.0 claimed to be that release and still selected the stop reason
 * by name on the connectors screen; this is the check that claim lacked.
 *
 * The one allowed mention is the switch's guarded clear, which works with the
 * column and without it.
 */
it('az alkalmazás kódja a két törlendő szöveges oszlopot név szerint nem kéri', function () {
    $allowed = ['app/Modules/Payments/Infrastructure/DatabaseGatewayAccountSwitch.php'];
    $offenders = [];

    $files = new RecursiveIteratorIterator(new RecursiveDirectoryIterator(base_path('app')));

    foreach ($files as $file) {
        if (! $file->isFile() || $file->getExtension() !== 'php') {
            continue;
        }

        $relative = str_replace(base_path().'/', '', $file->getPathname());

        if (in_array($relative, $allowed, true)) {
            continue;
        }

        $source = (string) file_get_contents($file->getPathname());

        if (preg_match('/[\'"](new_charges_stopped_reason|void_reason)[\'"]|->(new_charges_stopped_reason|void_reason)\b/', $source) === 1) {
            $offenders[] = $relative;
        }
    }

    expect($offenders)->toBe([]);
});
