<?php

declare(strict_types=1);

use App\Modules\Ledger\Providers\LedgerServiceProvider;
use App\Modules\Payments\Providers\PaymentsServiceProvider;
use App\Providers\ModuleServiceProvider;
use App\Support\ModuleRegistry;
use Illuminate\Foundation\Application;

interface FakeContract {}

final class FakeImplementation implements FakeContract {}

it('a kötéseket kérésre szűkítve regisztrálja', function () {
    $app = new Application;

    $provider = new class($app) extends ModuleServiceProvider
    {
        public function contractBindings(): array
        {
            return [FakeContract::class => FakeImplementation::class];
        }
    };

    $provider->register();

    expect($app->bound(FakeContract::class))->toBeTrue()
        ->and($app->make(FakeContract::class))->toBeInstanceOf(FakeImplementation::class)
        ->and($app->make(FakeContract::class))->toBe($app->make(FakeContract::class));
});

it('kötés nélkül semmit nem regisztrál', function () {
    $app = new Application;

    $provider = new class($app) extends ModuleServiceProvider {};

    expect($provider->contractBindings())->toBe([]);

    $provider->register();

    expect($app->bound(FakeContract::class))->toBeFalse();
});

it('hibát dob, ha a provider nem modul névtérben van', function () {
    $provider = new class(new Application) extends ModuleServiceProvider {};

    expect(fn () => $provider->moduleName())->toThrow(LogicException::class);
});

it('a modulnevet a névtérből olvassa ki', function () {
    $provider = new LedgerServiceProvider(new Application);

    expect($provider->moduleName())->toBe('Ledger');
});

it('boot közben feliratkozik a modulregiszterbe', function () {
    $app = new Application;
    $app->singleton(ModuleRegistry::class);

    (new PaymentsServiceProvider($app))->boot();

    expect($app->make(ModuleRegistry::class)->all())->toBe(['Payments']);
});

it('ugyanazt a modult nem veszi fel kétszer a regiszter', function () {
    $registry = new ModuleRegistry;

    $registry->register('Tax');
    $registry->register('Tax');

    expect($registry->all())->toBe(['Tax']);
});
