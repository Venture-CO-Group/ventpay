<?php

declare(strict_types=1);

use App\Modules\Fx\Domain\Contracts\FxProvider;
use App\Modules\Fx\Infrastructure\FxProviderFactory;
use App\Modules\Fx\Infrastructure\NullFxProvider;
use App\Modules\Invoicing\Domain\Contracts\Invoicer;
use App\Modules\Invoicing\Infrastructure\InvoicerFactory;
use App\Modules\Invoicing\Infrastructure\ModeRoutingInvoicer;
use App\Modules\Invoicing\Infrastructure\NullInvoicer;
use App\Modules\Payments\Domain\Contracts\PaymentGateway;
use App\Modules\Payments\Infrastructure\GatewayFactory;
use App\Modules\Payments\Infrastructure\NullGateway;
use App\Modules\Platform\Domain\Contracts\FileStore;
use App\Modules\Platform\Domain\Contracts\Mailer;
use App\Modules\Platform\Domain\Tenancy\Mode;
use App\Modules\Platform\Infrastructure\Mail\MailerFactory;
use App\Modules\Platform\Infrastructure\Mail\NullMailer;
use App\Modules\Platform\Infrastructure\Storage\NullFileStore;
use App\Modules\Platform\Providers\PlatformServiceProvider;
use App\Support\Drivers\LiveDriverDisabled;
use Illuminate\Http\Client\StrayRequestException;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Symfony\Component\Finder\Finder;

it('a számlázó mögött is Null áll: kulcsok nélkül mindkét világ a NullInvoicer (ADR 0004 §9)', function () {
    // The Invoicer contract routes per call by the bound world
    // (ModeRoutingInvoicer); what each world gets is the factory's answer.
    expect(app(Invoicer::class))->toBeInstanceOf(ModeRoutingInvoicer::class)
        ->and(app(InvoicerFactory::class)->forMode(Mode::Test))->toBeInstanceOf(NullInvoicer::class)
        ->and(app(InvoicerFactory::class)->forMode(Mode::Live))->toBeInstanceOf(NullInvoicer::class);
});

it('a többi külső kontraktus mögött is Null implementáció áll', function (string $contract, string $null) {
    expect(app($contract))->toBeInstanceOf($null);
})->with([
    [PaymentGateway::class, NullGateway::class],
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
    [MailerFactory::class, 'ventmail'],
]);

it('a kapcsoló felkapcsolva sem talál ki élő drivert', function () {
    // A kapcsoló nem varázsszó. A Stripe adapter az M2.1-ben elkészült, tehát
    // a példa egy olyan szolgáltató, amihez tényleg nincs kód — a hiba
    // kimondja, hogy nincs mit feloldani, nem azt, hogy a kapcsoló rossz.
    config()->set('ventpay.live.payments', true);

    expect(fn () => app(GatewayFactory::class)->make('barion'))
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
        // A szolgáltató GYÖKÉR-névtere, nem a sajátunké: az
        // `App\...\Infrastructure\Stripe\` a mi adapterünk névtere, a
        // `\Stripe\` az SDK-é. A `GatewayIsolationTest` ugyanezt méri a
        // Stripe-ra részletesebben; ez a teszt a többi szolgáltatót is fogja.
        foreach (['Stripe', 'Szamlazz'] as $vendor) {
            if (preg_match('/(?<![A-Za-z0-9_\\\\])'.$vendor.'\\\\/', $file->getContents()) === 1) {
                $offenders[] = $file->getRelativePathname().' → '.$vendor.' SDK';
            }
        }
    }

    expect($offenders)->toBe([])
        ->and(array_keys(json_decode(file_get_contents(base_path('composer.json')), true)['require']))
        ->not->toContain('stripe/stripe-php');
});

it('a webhook-ellenőrzés eredményét senki nem truthy-ként olvassa', function () {
    // Minden objektum truthy PHP-ban, tehát `if ($gateway->verifyWebhook(…))`
    // az elutasított ellenőrzést is átengedi. Az `eventIdOrFail()` a
    // biztonságos olvasás; ez a teszt a másikat tiltja.
    $offenders = [];
    $finder = (new Finder)->files()->in(base_path('app'))->name('*.php');

    foreach ($finder as $file) {
        // Komment nélkül: a biztonságos használatot épp a rossz minta
        // idézésével magyarázzuk el a docblockban, és a saját példánk buktatná
        // meg az őrt.
        $code = php_strip_whitespace($file->getPathname());

        if (preg_match('/(if|while)\s*\(\s*!?\s*\$[A-Za-z_>-]*->verifyWebhook\(/', $code) === 1) {
            $offenders[] = $file->getRelativePathname();
        }
    }

    expect($offenders)->toBe([]);
});

it('minden éles kapcsoló hamis alapból, és boolean', function (string $key) {
    expect(config("ventpay.{$key}"))->toBeFalse();
})->with([
    'live.payments', 'live.invoicing', 'live.fx', 'live.ledger_authoritative',
    'live.wizard', 'family.ventvault_enabled', 'family.ventmail_enabled',
]);

it('a config alapértéke is hamis, nem csak a teszt környezeté', function (string $env) {
    // A phpunit.xml mindet force-szal hamisra állítja, tehát a futásidejű
    // érték akkor is hamis lenne, ha a configban `env('PAYMENTS_LIVE', true)`
    // állna. Ezért a forrásban lévő alapértéket nézzük.
    expect(file_get_contents(base_path('config/ventpay.php')))
        ->toMatch("/env\\('{$env}', false\\)/");
})->with([
    'PAYMENTS_LIVE', 'INVOICING_LIVE', 'FX_LIVE', 'LEDGER_AUTHORITATIVE',
    'VENTVAULT_ENABLED', 'VENTMAIL_ENABLED', 'FACILITATOR_LIVE', 'WIZARD_ENABLED', 'CONNECT_LIVE',
    'INVOICING_MERCHANT_LIVE',
]);

it('a példa env fájl MINDEN kapcsolót hamisra állít', function (string $switch) {
    // Sor elején: egy kikommentelt `#PAYMENTS_LIVE=false` nem beállítás.
    expect(file_get_contents(base_path('.env.example')))->toMatch("/^{$switch}=false$/m");
})->with([
    'PAYMENTS_LIVE', 'INVOICING_LIVE', 'FX_LIVE', 'LEDGER_AUTHORITATIVE',
    'VENTVAULT_ENABLED', 'VENTMAIL_ENABLED', 'FACILITATOR_LIVE', 'WIZARD_ENABLED', 'CONNECT_LIVE',
    'INVOICING_MERCHANT_LIVE',
]);

it('a tesztkészlet globálisan tiltja a kimenő hívást', function () {
    // Viselkedés, nem grep: a hívás ott lehetne egy soha le nem futó ágban is,
    // és a forrásra néző állítás ugyanúgy zöld lenne.
    expect(fn () => Http::get('https://nem-letezo.example.test'))
        ->toThrow(StrayRequestException::class);
});

it('a HUMAN-QUEUE naprakész — a generátor nem írna mást', function () {
    // A `--check` pontosan azt teszi, amit a generátor írna, és nem ír.
    expect(test()->artisan('ventpay:human-queue', ['--check' => true])->run())->toBe(0);
});

/**
 * A generátor tesztjei ideiglenes fájlon futnak. Egy teszt, ami a
 * verziókövetett HUMAN-QUEUE.md-t írja, előbb-utóbb kitöröl belőle egy sort a
 * fejlesztő gépén — épp azért, mert a tartalom a környezettől függ.
 */
function human_queue_fixture(string $contents): string
{
    // A repón belül, mert a parancs szándékosan nem ír akárhová.
    $path = storage_path('framework/human-queue-'.bin2hex(random_bytes(6)).'.md');
    file_put_contents($path, $contents);

    return $path;
}

it('marker nélküli fájlhoz egyszer fűzi hozzá a blokkot', function () {
    $path = human_queue_fixture("# Emberi kapuk\n\n| 1 | Számlatükör | ⬜ |\n");

    expect(test()->artisan('ventpay:human-queue', ['--path' => $path])->run())->toBe(0);

    $once = (string) file_get_contents($path);

    expect(substr_count($once, '<!-- null-drivers:start -->'))->toBe(1)
        ->and($once)->toContain('Számlatükör');

    test()->artisan('ventpay:human-queue', ['--path' => $path])->run();

    // Kétszer futtatva bitre ugyanaz — ez az idempotencia, nem az, hogy
    // mindkétszer nem csinált semmit.
    expect(file_get_contents($path))->toBe($once);

    unlink($path);
});

it('sérült markerre leáll, és nem ír bele a fájlba', function (string $damaged) {
    // Ez az eset eszi meg a kézzel írt sorokat: egy árva START és egy frissen
    // hozzáfűzött END közé minden belefér, amit a következő futás kicserél.
    $contents = str_replace('MARKER', $damaged, "# Kapuk\n\nMARKER\n\n| 1 | Számlatükör | ⬜ |\n");
    $path = human_queue_fixture($contents);

    expect(test()->artisan('ventpay:human-queue', ['--path' => $path])->run())->toBe(1)
        ->and(file_get_contents($path))->toBe($contents);

    unlink($path);
})->with([
    'árva start' => '<!-- null-drivers:start -->',
    'árva end' => '<!-- null-drivers:end -->',
    'fordított sorrend' => "<!-- null-drivers:end -->\n<!-- null-drivers:start -->",
    'kétszer' => "<!-- null-drivers:start -->\n<!-- null-drivers:end -->\n"
        ."<!-- null-drivers:start -->\n<!-- null-drivers:end -->",
]);

it('a repón kívülre nem ír', function () {
    $outside = sys_get_temp_dir().'/kivul.md';
    file_put_contents($outside, "# semmi\n");

    expect(test()->artisan('ventpay:human-queue', ['--path' => $outside])->run())->toBe(1)
        ->and(file_get_contents($outside))->toBe("# semmi\n");

    unlink($outside);
});

it('az elavult fájlt a --check hibának jelenti, és nem javítja ki', function () {
    $stale = "# Kapuk\n\n<!-- null-drivers:start -->\nrégi tartalom\n<!-- null-drivers:end -->\n";
    $path = human_queue_fixture($stale);

    expect(test()->artisan('ventpay:human-queue', ['--path' => $path, '--check' => true])->run())->toBe(1)
        ->and(file_get_contents($path))->toBe($stale);

    unlink($path);
});

it('nem létező fájlra hibázik, nem hoz létre újat', function () {
    $path = storage_path('framework/nincs-ilyen-human-queue.md');

    expect(test()->artisan('ventpay:human-queue', ['--path' => $path])->run())->toBe(1)
        ->and(file_exists($path))->toBeFalse();
});

it('minden aktív Null driver benne van a HUMAN-QUEUE-ban', function (string $marker) {
    expect(file_get_contents(base_path('HUMAN-QUEUE.md')))->toContain($marker);
})->with(['PAYMENTS_LIVE', 'INVOICING_LIVE', 'FX_LIVE', 'VENTMAIL_ENABLED', 'VENTVAULT_ENABLED']);

it('éles környezetben hangosan kimondja, hogy Null driverekkel fut', function () {
    // Ami ellen a kapcsolók nem védenek: nem a Null driver élesítése a
    // veszély, hanem az, hogy egy éles deploy észrevétlenül Null driveren
    // marad. Akkor minden fizetés „sikerül", pénz nélkül.
    Log::spy();

    app()->detectEnvironment(fn (): string => 'production');
    (new PlatformServiceProvider(app()))->boot();

    Log::shouldHaveReceived('critical')
        ->withArgs(fn (string $message): bool => str_contains($message, 'null drivers in production')
            && str_contains($message, 'payments'));
})->after(function () {
    app()->detectEnvironment(fn (): string => 'testing');

    $warned = new ReflectionProperty(PlatformServiceProvider::class, 'warnedAboutNullDrivers');
    $warned->setValue(null, false);
});

it('a figyelmeztetés processzenként egyszer szól', function () {
    // Percenként több ezer critical sor két hét alatt kiszűrésre kerül — és
    // vele az a critical is, ami valódi.
    $provider = new PlatformServiceProvider(app());
    app()->detectEnvironment(fn (): string => 'production');

    $provider->warnAboutNullDriversInProduction();

    Log::spy();
    $provider->warnAboutNullDriversInProduction();

    Log::shouldNotHaveReceived('critical');
})->after(function () {
    app()->detectEnvironment(fn (): string => 'testing');

    $warned = new ReflectionProperty(PlatformServiceProvider::class, 'warnedAboutNullDrivers');
    $warned->setValue(null, false);
});

it('a reverb szerepben nem szól a Null driverekről: ott szándékosan nincs driver-env', function () {
    // The reverb container is an internet-facing relay with no payments, invoicing or fx
    // environment at all (deploy/compose.prod.yml): every boot would log a CRITICAL
    // for something that is true by design, and the line that matters would be filtered with it.
    $argv = $_SERVER['argv'] ?? null;
    $_SERVER['argv'] = ['artisan', 'reverb:start', '--host=0.0.0.0', '--port=8080'];
    app()->detectEnvironment(fn (): string => 'production');
    Log::spy();

    try {
        (new PlatformServiceProvider(app()))->warnAboutNullDriversInProduction();
    } finally {
        $_SERVER['argv'] = $argv;
    }

    Log::shouldNotHaveReceived('critical');
    // Not a once-per-process "spent" flag either: the role is the reason, not the latch.
    expect((new ReflectionProperty(PlatformServiceProvider::class, 'warnedAboutNullDrivers'))->getValue())->toBeFalse();
})->after(function () {
    app()->detectEnvironment(fn (): string => 'testing');

    $warned = new ReflectionProperty(PlatformServiceProvider::class, 'warnedAboutNullDrivers');
    $warned->setValue(null, false);
});

it('minden más szerepben és parancsnál továbbra is szól', function (array $argv) {
    (new ReflectionProperty(PlatformServiceProvider::class, 'warnedAboutNullDrivers'))->setValue(null, false);
    $before = $_SERVER['argv'] ?? null;
    $_SERVER['argv'] = $argv;
    app()->detectEnvironment(fn (): string => 'production');
    Log::spy();

    try {
        (new PlatformServiceProvider(app()))->warnAboutNullDriversInProduction();
    } finally {
        $_SERVER['argv'] = $before;
    }

    Log::shouldHaveReceived('critical')->once();
})->with([
    'horizon' => [['artisan', 'horizon']],
    'scheduler' => [['artisan', 'schedule:work']],
    'an empty argv (no console command)' => [[]],
    'a command that merely mentions reverb' => [['artisan', 'about', 'reverb:start']],
])->after(function () {
    app()->detectEnvironment(fn (): string => 'testing');

    $warned = new ReflectionProperty(PlatformServiceProvider::class, 'warnedAboutNullDrivers');
    $warned->setValue(null, false);
});
