<?php

declare(strict_types=1);

use Symfony\Component\Finder\Finder;

/**
 * S-c (security review, PR #97): `ServiceClient::create()` decides the row's
 * `credential_status` — `DatabaseServiceClients::register()` is the ONE
 * place that is allowed to leave that decision implicit (it always names the
 * column explicitly), because it is the one place ADR 0003 §2's
 * `pending_ventsso` rule is actually enforced.
 *
 * A second caller under `app/` would either have to repeat that decision or
 * silently take the column's own DB default — and the DB default is
 * `pending_ventsso`, which a second caller forgetting to say so would get
 * without ever deciding to.
 */
it('app/ alatt csak a DatabaseServiceClients hívja a ServiceClient::create()-et', function () {
    $violations = [];

    $finder = (new Finder)->files()->in(base_path('app'))->name('*.php');

    foreach ($finder as $file) {
        if (str_contains($file->getRelativePathname(), 'Identity/Infrastructure/DatabaseServiceClients.php')) {
            continue;
        }

        if (str_contains($file->getContents(), 'ServiceClient::create(')) {
            $violations[] = $file->getRelativePathname();
        }
    }

    expect($violations)->toBe([]);
});
