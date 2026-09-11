<?php

declare(strict_types=1);

use App\Modules\Fx\Domain\Contracts\FxProvider;
use App\Modules\Fx\Infrastructure\FxProviderFactory;
use App\Modules\Fx\Infrastructure\NullFxProvider;
use App\Modules\Invoicing\Domain\Contracts\Invoicer;
use App\Modules\Invoicing\Infrastructure\InvoicerFactory;
use App\Modules\Invoicing\Infrastructure\NullInvoicer;
use App\Modules\Payments\Domain\Contracts\PaymentGateway;
use App\Modules\Payments\Infrastructure\GatewayFactory;
use App\Modules\Payments\Infrastructure\NullGateway;
use App\Modules\Platform\Domain\Contracts\FileStore;
use App\Modules\Platform\Domain\Contracts\Mailer;
use App\Modules\Platform\Infrastructure\Mail\NullMailer;
use App\Modules\Platform\Infrastructure\Storage\NullFileStore;
use App\Support\Drivers\LiveDriverDisabled;
use Symfony\Component\Finder\Finder;

it('mind az öt külső kontraktus mögött Null implementáció áll', function (string $contract, string $null) {
    expect(app($contract))->toBeInstanceOf($null);
})->with([
    [PaymentGateway::class, NullGateway::class],
    [Invoicer::class, NullInvoicer::class],
    [FxProvider::class, NullFxProvider::class],
    [Mailer::class, NullMailer::class],
    [FileStore::class, NullFileStore::class],
]);

it('az éles driver feloldása kapcsoló nélkül kivétel', function (string $factory, string $driver) {
    expect(fn () => app($factory)->make($driver))->toThrow(LiveDriverDisabled::class);
})->with([
    [GatewayFactory::class, 'stripe'],
    [InvoicerFactory::class, 'szamlazz'],
    [FxProviderFactory::class, 'mnb'],
]);

it('a kapcsoló felkapcsolva sem talál ki élő drivert', function () {
    // A kapcsoló nem varázsszó: a Stripe adapter az M2-ben készül el, és
    // addig a hiba mondja ki, hogy nincs mit feloldani.
    config()->set('ventpay.live.payments', true);

    expect(fn () => app(GatewayFactory::class)->make('stripe'))
        ->toThrow(RuntimeException::class);
});

it('a kapcsolót kódból nem billenti senki', function () {
    // A tizennégy tiltás 9. pontja. Egy `config()->set('ventpay.live...')`
    // az alkalmazáskódban pontosan ezt tenné.
    $offenders = [];
    $finder = (new Finder)->files()->in([base_path('app'), base_path('routes')])->name('*.php');

    foreach ($finder as $file) {
        if (preg_match('/(Config::set|config\(\)->set)\([\'"]ventpay\.(live|family)/', $file->getContents()) === 1) {
            $offenders[] = $file->getRelativePathname();
        }
    }

    expect($offenders)->toBe([]);
});

it('éles SDK-t semmi nem példányosít', function () {
    // A Null driver nem „majdnem éles": a szolgáltatói SDK-nak nyoma sincs a
    // kódban, tehát nincs mit feltétel nélkül példányosítani.
    $offenders = [];
    $finder = (new Finder)->files()->in(base_path('app'))->name('*.php');

    foreach ($finder as $file) {
        foreach (['Stripe\\', 'new \\Stripe', 'Szamlazz\\'] as $needle) {
            if (str_contains($file->getContents(), $needle)) {
                $offenders[] = $file->getRelativePathname().' → '.$needle;
            }
        }
    }

    expect($offenders)->toBe([])
        ->and(array_keys(json_decode(file_get_contents(base_path('composer.json')), true)['require']))
        ->not->toContain('stripe/stripe-php');
});

it('minden éles kapcsoló hamis alapból, és boolean', function (string $key) {
    expect(config("ventpay.{$key}"))->toBeFalse();
})->with([
    'live.payments', 'live.invoicing', 'live.fx', 'live.ledger_authoritative',
    'family.ventvault_enabled', 'family.ventmail_enabled',
]);

it('a példa env fájl mind a hat kapcsolót hamisra állítja', function (string $switch) {
    expect(file_get_contents(base_path('.env.example')))->toContain("{$switch}=false");
})->with([
    'PAYMENTS_LIVE', 'INVOICING_LIVE', 'FX_LIVE', 'LEDGER_AUTHORITATIVE',
    'VENTVAULT_ENABLED', 'VENTMAIL_ENABLED',
]);

it('a tesztkészlet globálisan tiltja a kimenő hívást', function () {
    // Nem fájlonként: egy elfelejtett Http::fake() különben valódi hálózati
    // hívást engedne egy adapter-tesztből.
    expect(file_get_contents(base_path('tests/TestCase.php')))
        ->toContain('Http::preventStrayRequests()');
});

it('a HUMAN-QUEUE naprakész — a generátor nem írna mást', function () {
    // A `--check` pontosan azt teszi, amit a generátor írna, és nem ír.
    expect(test()->artisan('ventpay:human-queue', ['--check' => true])->run())->toBe(0);
});

it('a generátor kétszer futtatva sem duplikál', function () {
    $before = file_get_contents(base_path('HUMAN-QUEUE.md'));

    test()->artisan('ventpay:human-queue')->run();
    test()->artisan('ventpay:human-queue')->run();

    expect(file_get_contents(base_path('HUMAN-QUEUE.md')))->toBe($before);
});

it('minden aktív Null driver benne van a HUMAN-QUEUE-ban', function (string $marker) {
    expect(file_get_contents(base_path('HUMAN-QUEUE.md')))->toContain($marker);
})->with(['PAYMENTS_LIVE', 'INVOICING_LIVE', 'FX_LIVE', 'VENTMAIL_ENABLED', 'VENTVAULT_ENABLED']);
