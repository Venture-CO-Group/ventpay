<?php

declare(strict_types=1);

use App\Providers\AppServiceProvider;
use App\Providers\ModuleServiceProvider;
use App\Support\ModuleRegistry;

it('mind a tizenhét modulhoz tartozik ModuleServiceProvider', function (string $module) {
    $class = "App\\Modules\\{$module}\\Providers\\{$module}ServiceProvider";

    expect(class_exists($class))->toBeTrue("Hiányzó provider: {$class}")
        ->and(is_subclass_of($class, ModuleServiceProvider::class))->toBeTrue();
})->with(ventpay_modules());

it('minden ModuleServiceProvider be van kötve és bootol', function (string $module) {
    $class = "App\\Modules\\{$module}\\Providers\\{$module}ServiceProvider";

    /** @var list<ModuleServiceProvider> $providers */
    $providers = array_values(app()->getProviders($class));

    expect($providers)->toHaveCount(1);

    $provider = $providers[0];

    expect($provider)->toBeInstanceOf($class)
        ->and($provider->moduleName())->toBe($module);
})->with(ventpay_modules());

it('minden modul kötése a saját Domain/Contracts interfészére szól és feloldható', function (string $module) {
    $class = "App\\Modules\\{$module}\\Providers\\{$module}ServiceProvider";

    /** @var ModuleServiceProvider $provider */
    $provider = array_values(app()->getProviders($class))[0];

    $bindings = $provider->contractBindings();

    expect($bindings)->toBeArray();

    foreach ($bindings as $abstract => $concrete) {
        expect($abstract)->toStartWith("App\\Modules\\{$module}\\Domain\\Contracts\\")
            ->and(interface_exists($abstract))->toBeTrue("Nem interfész: {$abstract}")
            ->and($concrete)->toStartWith("App\\Modules\\{$module}\\Infrastructure\\")
            ->and(app()->bound($abstract))->toBeTrue("Nincs kötve: {$abstract}")
            ->and(app()->make($abstract))->toBeInstanceOf($abstract);
    }
})->with(ventpay_modules());

it('a bootstrap/providers.php pontosan az alkalmazás- és a modulprovidereket tartalmazza', function () {
    /** @var list<class-string> $registered */
    $registered = require base_path('bootstrap/providers.php');

    $expected = collect(ventpay_modules())
        ->map(fn (string $module): string => "App\\Modules\\{$module}\\Providers\\{$module}ServiceProvider")
        ->prepend(AppServiceProvider::class)
        ->all();

    expect($registered)->toEqualCanonicalizing($expected);
});

it('nincs tizennyolcadik modul', function () {
    $dirs = collect(glob(base_path('app/Modules/*'), GLOB_ONLYDIR) ?: [])
        ->map(fn (string $path): string => basename($path))
        ->sort()
        ->values()
        ->all();

    expect($dirs)->toBe(collect(ventpay_modules())->sort()->values()->all());
});

it('minden modul megtartja a négy réteget és a Contracts könyvtárat', function (string $module) {
    foreach (['Domain', 'Domain/Contracts', 'Application', 'Infrastructure', 'Http'] as $layer) {
        expect(is_dir(base_path("app/Modules/{$module}/{$layer}")))
            ->toBeTrue("Hiányzó réteg: {$module}/{$layer}");
    }
})->with(ventpay_modules());

it('a modulregiszter minden bebootolt modult ismer', function () {
    $registry = app(ModuleRegistry::class);

    expect($registry->all())->toEqualCanonicalizing(ventpay_modules())
        ->and($registry->has('Platform'))->toBeTrue()
        ->and($registry->has('Payouts'))->toBeFalse();
});
