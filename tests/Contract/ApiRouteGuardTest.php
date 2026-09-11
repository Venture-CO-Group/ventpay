<?php

declare(strict_types=1);

use Illuminate\Routing\Route;
use Illuminate\Support\Facades\Route as Router;

/**
 * @return list<Route>
 */
function v1_routes(): array
{
    return array_values(array_filter(
        Router::getRoutes()->getRoutes(),
        fn (Route $route): bool => str_starts_with($route->uri(), 'v1/'),
    ));
}

it('van mit őriznie ennek a tesztnek', function () {
    // Üres lista mellett minden alábbi állítás vákuumban igaz lenne.
    expect(v1_routes())->not->toBe([]);
});

it('minden /v1 route tenant-scope mögött van', function () {
    $unscoped = array_values(array_map(
        fn (Route $route): string => $route->methods()[0].' '.$route->uri(),
        array_filter(v1_routes(), fn (Route $route): bool => ! in_array('tenant.scope', $route->gatherMiddleware(), true)),
    ));

    expect($unscoped)->toBe([]);
});

it('minden /v1 route jogosultságot követel', function () {
    // A hiba, amit ez megelőz, már megtörtént egyszer: a scope-ok ott voltak
    // a kliens során, és senki nem nézte meg őket. Egy elfelejtett
    // `->middleware('scope:…')` a következő modul route-jain ugyanez lenne,
    // némán.
    $unguarded = [];

    foreach (v1_routes() as $route) {
        $hasScope = array_filter(
            $route->gatherMiddleware(),
            fn (mixed $middleware): bool => is_string($middleware) && str_starts_with($middleware, 'scope:'),
        );

        if ($hasScope === []) {
            $unguarded[] = $route->methods()[0].' '.$route->uri();
        }
    }

    expect($unguarded)->toBe([]);
});

it('minden állapotváltoztató /v1 route idempotencia-kulcsot követel', function () {
    $unguarded = [];

    foreach (v1_routes() as $route) {
        $changesState = array_intersect(['POST', 'PUT', 'PATCH', 'DELETE'], $route->methods()) !== [];

        if ($changesState && ! in_array('idempotency', $route->gatherMiddleware(), true)) {
            $unguarded[] = $route->methods()[0].' '.$route->uri();
        }
    }

    expect($unguarded)->toBe([]);
});

it('minden /v1 route korlátozott ütemű', function () {
    $unlimited = [];

    foreach (v1_routes() as $route) {
        $throttled = array_filter(
            $route->gatherMiddleware(),
            fn (mixed $middleware): bool => is_string($middleware) && str_starts_with($middleware, 'throttle:'),
        );

        if ($throttled === []) {
            $unlimited[] = $route->methods()[0].' '.$route->uri();
        }
    }

    expect($unlimited)->toBe([]);
});

it('a hitelesítetlen korlát a tenant-feloldás elé van kötve', function () {
    // A ScopeTenant 401-gyel megáll, tehát ami mögötte van, azt egy hamis
    // tokennel érkező kérés soha nem éri el — a mögé kötött limiter nem véd
    // semmit.
    foreach (v1_routes() as $route) {
        $middleware = array_values($route->gatherMiddleware());

        $anonymous = array_search('throttle:ventpay-unauthenticated', $middleware, true);
        $tenant = array_search('tenant.scope', $middleware, true);

        expect($anonymous)->not->toBeFalse()
            ->and($tenant)->not->toBeFalse()
            ->and($anonymous)->toBeLessThan($tenant);
    }
});
