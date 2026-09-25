<?php

declare(strict_types=1);

use App\Support\E2e\E2eRoutes;
use Illuminate\Support\Facades\Route;

/**
 * Az e2e-belépés (tulajdonosi döntés 2026-09-24) csak `testing` környezetben
 * ÉS bekapcsolt e2e-kapcsolóval létezik. Bármelyik egymagában kevés.
 */
it('csak testing környezetben és pontosan true kapcsolóval regisztrálódik', function (string $env, mixed $flag, bool $expected) {
    expect(E2eRoutes::shouldRegister($env, $flag))->toBe($expected);
})->with([
    ['testing', true, true],
    ['testing', false, false],
    ['testing', 'true', false],
    ['testing', null, false],
    ['production', true, false],
    ['staging', true, false],
    ['local', true, false],
]);

it('a tesztkészletben (kapcsoló nélkül) az útvonal nem létezik', function () {
    expect(Route::has('e2e.login'))->toBeFalse();

    $this->get('/__e2e/login?role=owner')->assertNotFound();
});
