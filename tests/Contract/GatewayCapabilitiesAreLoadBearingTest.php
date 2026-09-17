<?php

declare(strict_types=1);

use App\Modules\Payments\Domain\Contracts\PaymentGateway;
use App\Modules\Payments\Domain\Gateway\GatewayCapabilities;
use App\Modules\Payments\Domain\UnsupportedCapability;
use App\Modules\Payments\Infrastructure\NullGateway;
use App\Modules\Platform\Domain\Contracts\TenantContext;
use App\Modules\Platform\Infrastructure\Eloquent\Tenant;
use Illuminate\Support\Carbon;
use Symfony\Component\Finder\Finder;
use Tests\Concerns\RefreshesSchema;

uses(RefreshesSchema::class);

/**
 * A képességlista TEHERHORDÓ, nem dokumentáció.
 *
 * A második gateway adapter packetje ezzel kezdődött, és ezt találta meg
 * mielőtt egyetlen sor adapter megíródott volna: a `GatewayCapabilities` a
 * spec 12.1 szerint azt mondja meg, mit tud egy szolgáltató — és éles kódban
 * **soha, sehol nem kérdezte meg senki.** A `require()`-nek nulla hívója volt
 * az `app/` alatt; a `capabilities()`-t minden adapter deklarálta és csak a
 * tesztek olvasták.
 *
 * Aminek a következménye nem elméleti. Egy deklaráció, amit senki nem olvas,
 * elcsúszik a kódtól — és el is csúszott: a Stripe adapter listája
 * `payout_reporting`-ot TAGADOTT, miközben a `balanceTransactions()`-je lapoz,
 * forrásobjektumot bont ki, és az egész rekonciliáció rajta fut. Ugyanaz a
 * hibafajta, amit az `InvoicerCapabilitiesAreRealTest` a Számlázz.hu adapter
 * elgépelt képességneve után rögzített, egy réteggel odébb.
 *
 * A másik irányban pedig a Null driver — amin a rendszer MA fut — üres oldalt
 * adott vissza a kiegyenlítési riportra, holott a saját listája szerint nem
 * tud ilyet. „Nem tudom megmondani" és „nem történt semmi" a pénzügyben két
 * különböző válasz; egybeejtve minden helyi fizetés `unknown_transaction` lesz,
 * és a hónap sosem zárható.
 */
it('minden adapter képességlistája felépíthető és megnevezett képességekből áll', function (string $driver) {
    $capabilities = gateway_for($driver)->capabilities();

    expect($capabilities)->toBeInstanceOf(GatewayCapabilities::class);

    foreach (GatewayCapabilities::NAMES as $name) {
        expect($capabilities->supports($name))->toBeBool();
    }
})->with(['null', 'stripe']);

it('amit az adapter TAGAD, azt a hívása el is utasítja', function (string $driver) {
    // A leképzés, ami ma létezik: a kiegyenlítési riport a `payout_reporting`-on
    // áll. Ez az egyetlen képesség, aminek ma egy konkrét metódus felel meg —
    // és pont ez az, amiben a második adapter különbözni fog, mert a
    // Stripe-alakú főkönyvi export nem általános.
    $gateway = gateway_for($driver);

    if ($gateway->capabilities()->supports('payout_reporting')) {
        // Nem hívjuk meg — a hálózat tiltott —, de azt kimondjuk, hogy a
        // deklaráció nem üres: az adapternek saját megvalósítása van rá, nem a
        // közös „nem tudom" ága.
        expect(method_declared_by($gateway, 'balanceTransactions'))->not->toBe(NullGateway_marker());

        return;
    }

    expect(fn () => $gateway->balanceTransactions(Carbon::now()->subDay(), Carbon::now()))
        ->toThrow(UnsupportedCapability::class);
})->with(['null', 'stripe']);

it('a képességlistát ÉLES KÓD olvassa, nem csak a tesztek', function () {
    // Az őr, ami miatt ez a fájl létezik. Ha a `require()` utolsó éles hívója
    // is eltűnik, a lista visszaváltozik dokumentációvá, és a következő
    // elcsúszást megint csak egy éles incidens találja meg.
    $callers = [];

    foreach (Finder::create()->files()->in(base_path('app'))->name('*.php') as $file) {
        $contents = (string) $file->getContents();

        if (str_contains($contents, 'capabilities()->require(')) {
            $callers[] = 'app/'.$file->getRelativePathname();
        }
    }

    expect($callers)->not->toBeEmpty(
        'A képességlistát éles kódban senki nem kérdezi meg; visszacsúszott dokumentációvá.'
    );
});

function gateway_for(string $driver): PaymentGateway
{
    config()->set('ventpay.payments.driver', $driver);
    config()->set('ventpay.live.payments', $driver !== 'null');
    config()->set('ventpay.payments.stripe.secret', 'rk_'.'test_placeholder');

    $context = app(TenantContext::class);

    if (! $context->has()) {
        $context->bind(Tenant::create(['slug' => 'alpha-'.$driver, 'name' => 'Alpha', 'timezone' => 'UTC'])->id);
    }

    app()->forgetInstance(PaymentGateway::class);

    return app(PaymentGateway::class);
}

/**
 * Melyik osztály deklarálja a metódust — így a „van saját megvalósítása"
 * állítás mérhető anélkül, hogy a hálózatra kellene menni.
 */
function method_declared_by(object $gateway, string $method): string
{
    return (new ReflectionMethod($gateway, $method))->getDeclaringClass()->getName();
}

function NullGateway_marker(): string
{
    return NullGateway::class;
}
