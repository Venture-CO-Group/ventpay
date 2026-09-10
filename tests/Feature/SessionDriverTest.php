<?php

declare(strict_types=1);
use Illuminate\Session\Store;

it('a database session driver feloldása megtagadva', function () {
    expect(fn () => app('session')->driver('database'))
        ->toThrow(RuntimeException::class, 'raw client IP');
});

it('a támogatott driverek feloldhatók', function (string $driver) {
    expect(app('session')->driver($driver))->toBeInstanceOf(Store::class);
})->with(['array', 'file', 'cookie']);

it('a session konfiguráció alapértelmezése redis', function () {
    // .env.example ships redis; the default in config must agree, or a
    // developer with no SESSION_DRIVER line silently gets something else.
    expect(file_get_contents(base_path('config/session.php')))
        ->toContain("env('SESSION_DRIVER', 'redis')");
});
