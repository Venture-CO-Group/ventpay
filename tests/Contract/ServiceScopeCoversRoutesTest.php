<?php

declare(strict_types=1);

use App\Modules\Identity\Domain\ServiceScope;

/**
 * SHOULD #6 (wizard packet 1 review): `ServiceScope` claims to be "the
 * closed catalogue of scopes `/v1` actually checks" — a promise nothing
 * enforced. This collects every `scope:*` middleware argument straight out
 * of `routes/api.php` and compares it against `ServiceScope::values()` BOTH
 * ways:
 *
 * - a route naming a scope `ServiceScope` does not know would let
 *   `ServiceClients::register()` refuse to grant it for ever — a permission
 *   nothing could hold;
 * - a `ServiceScope` case no route ever checks is a client holding a
 *   permission no endpoint consults — exactly the promise the enum's own
 *   docblock makes and nothing but this test measures.
 */
it('a routes/api.php scope: middleware-jei pontosan a ServiceScope értékei — mindkét irányban', function () {
    $contents = (string) file_get_contents(base_path('routes/api.php'));

    // `scope:a,b` is either of the two (M6.15).
    preg_match_all('/[\'"]scope:([a-z_.,]+)[\'"]/', $contents, $matches);

    /** @var list<string> $routeScopes */
    $routeScopes = array_values(array_unique(explode(',', implode(',', $matches[1]))));

    expect($routeScopes)->not->toBeEmpty();

    $unknown = array_values(array_diff($routeScopes, ServiceScope::values()));
    $unused = array_values(array_diff(ServiceScope::values(), $routeScopes));

    expect($unknown)->toBe([])
        ->and($unused)->toBe([]);
});
