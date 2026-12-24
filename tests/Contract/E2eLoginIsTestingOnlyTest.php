<?php

declare(strict_types=1);

use App\Support\E2e\E2eRoutes;
use Database\Seeders\E2eSeeder;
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
    expect(Route::has('e2e.login'))->toBeFalse()
        ->and(Route::has('e2e.cancel'))->toBeFalse();

    $this->get('/__e2e/login?role=owner')->assertNotFound();
    $this->get('/__e2e/cancel')->assertNotFound();
});

it('az e2e-előkészítő megtagadja a futást, ha URL-alapú adatbázis-beállítás van — a migrate:fresh máshová mutatna', function (string $connection) {
    config()->set('ventpay.e2e.enabled', true);
    // Both names agree, so only the URL can be what refuses it.
    config()->set('database.connections.pgsql.database', 'ventpay_e2e');
    config()->set('database.connections.pgsql_owner.database', 'ventpay_e2e');
    config()->set("database.connections.{$connection}.url", 'postgres://someone@127.0.0.1:5432/some_real_database');

    $this->artisan('ventpay:e2e-prepare')->expectsOutputToContain('DB_URL')->assertFailed();
})->with(['pgsql', 'pgsql_owner']);

it('az e2e-előkészítő megtagadja a futást, ha nem a pgsql az alapértelmezett kapcsolat', function () {
    config()->set('ventpay.e2e.enabled', true);
    config()->set('database.connections.pgsql.database', 'ventpay_e2e');
    config()->set('database.connections.pgsql_owner.database', 'ventpay_e2e');
    config()->set('database.default', 'pgsql_owner');

    $this->artisan('ventpay:e2e-prepare')->expectsOutputToContain('Refused')->assertFailed();
});

it('a belépő útvonal futásidőben is ellenőrzi a kaput — egy útvonal-cache sem nyitja meg élesben', function () {
    $source = (string) file_get_contents(base_path('routes/e2e.php'));

    expect($source)->toContain('E2eRoutes::shouldRegister(');
});

it('a routes/e2e.php-t egyetlen hely tölti be, a kapu alatt', function () {
    $bootstrap = (string) file_get_contents(base_path('bootstrap/app.php'));

    expect(substr_count($bootstrap, 'routes/e2e.php'))->toBe(1)
        ->and($bootstrap)->toMatch('/if \(E2eRoutes::shouldRegister\([^\n]*\n\s*Route::group\(\[\], base_path\(\'routes\/e2e\.php\'\)\);/');
});

it('az e2e-előkészítő megtagadja a futást, ha a tulajdonosi kapcsolat más adatbázisra mutat, mint az alapértelmezett', function () {
    // Exactly how this was found: only the default connection's name was
    // changed, the owner one — the one migrate:fresh runs on — still named
    // the real database.
    config()->set('ventpay.e2e.enabled', true);
    config()->set('database.connections.pgsql.database', 'ventpay_e2e');
    config()->set('database.connections.pgsql_owner.database', 'ventpay_somewhere_else');

    $this->artisan('ventpay:e2e-prepare')->assertFailed();
});

it('az e2e-seeder maga is megtagadja a futást a kapun kívül', function () {
    expect(fn () => (new E2eSeeder)->run())->toThrow(RuntimeException::class);
});
