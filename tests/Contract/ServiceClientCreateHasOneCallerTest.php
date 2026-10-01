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
 *
 * NOT ONE SHAPE (NIT, wizard packet 1 and 2 reviews): `ServiceClient::create()`
 * is the Eloquent facade's most common spelling, but `ServiceClient::query()
 * ->create()`, `new ServiceClient` (followed by `->save()`), `forceCreate()`,
 * `insertOrIgnore()`, `upsert()`, `updateOrCreate()` and a raw
 * `table('service_clients')->insert()` all write the same row the same way,
 * and a narrower guard would have let any of the others through unnoticed.
 */
it('app/ alatt csak a DatabaseServiceClients hoz létre service_clients sort', function () {
    $violations = [];

    $patterns = [
        'ServiceClient::create(',
        'ServiceClient::query()->create(',
        'new ServiceClient(',
        'ServiceClient::forceCreate(',
        'ServiceClient::query()->forceCreate(',
        'ServiceClient::insertOrIgnore(',
        'ServiceClient::query()->insertOrIgnore(',
        'ServiceClient::upsert(',
        'ServiceClient::query()->upsert(',
        'ServiceClient::updateOrCreate(',
        'ServiceClient::query()->updateOrCreate(',
        "table('service_clients')->insert(",
        'table("service_clients")->insert(',
        "table('service_clients')->insertOrIgnore(",
        'table("service_clients")->insertOrIgnore(',
        "table('service_clients')->upsert(",
        'table("service_clients")->upsert(',
    ];

    $finder = (new Finder)->files()->in(base_path('app'))->name('*.php');

    foreach ($finder as $file) {
        if (str_contains($file->getRelativePathname(), 'Identity/Infrastructure/DatabaseServiceClients.php')) {
            continue;
        }

        $contents = $file->getContents();

        foreach ($patterns as $pattern) {
            if (str_contains($contents, $pattern)) {
                $violations[] = $file->getRelativePathname().' → '.$pattern;
            }
        }
    }

    expect($violations)->toBe([]);
});
