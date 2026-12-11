<?php

declare(strict_types=1);

use Illuminate\Routing\Route;
use Illuminate\Support\Facades\Route as Router;

/*
 * HUMAN-QUEUE #157: an idempotency key belongs to its caller, and the caller
 * is the actor an authenticating middleware bound. A route that ran
 * `idempotency` with nobody bound would put every caller under `system` — and
 * one client could be replayed another's answer again, silently.
 *
 * So every route that runs `idempotency` runs, BEFORE it, the middleware that
 * binds the caller: `tenant.scope` for `/v1` (a service client), or
 * `admin.session` for the admin screens (a member).
 */
it('minden idempotens útvonalon a hívót kötő middleware fut ELŐBB', function () {
    $binders = ['tenant.scope', 'admin.session'];
    $offenders = [];
    $checked = 0;

    /** @var Route $route */
    foreach (Router::getRoutes()->getRoutes() as $route) {
        $middleware = array_values(array_map(
            fn (mixed $name): string => is_string($name) ? $name : '',
            $route->gatherMiddleware(),
        ));

        $idempotency = null;

        foreach ($middleware as $index => $name) {
            if ($name === 'idempotency' || str_starts_with($name, 'idempotency:')) {
                $idempotency = $index;

                break;
            }
        }

        if ($idempotency === null) {
            continue;
        }

        $checked++;

        $bound = false;

        foreach (array_slice($middleware, 0, $idempotency) as $name) {
            foreach ($binders as $binder) {
                if ($name === $binder || str_starts_with($name, $binder.':')) {
                    $bound = true;
                }
            }
        }

        if (! $bound) {
            $offenders[] = implode('|', $route->methods()).' '.$route->uri();
        }
    }

    expect($checked)->toBeGreaterThan(10)
        ->and($offenders)->toBe([]);
});
