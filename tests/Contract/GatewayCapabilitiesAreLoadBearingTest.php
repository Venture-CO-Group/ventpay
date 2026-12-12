<?php

declare(strict_types=1);

use App\Modules\Payments\Domain\Contracts\ConnectGateway;
use App\Modules\Payments\Domain\Contracts\PaymentGateway;
use App\Modules\Payments\Domain\Gateway\GatewayCapabilities;
use App\Modules\Payments\Domain\UnsupportedCapability;
use App\Modules\Platform\Domain\Contracts\TenantContext;
use App\Modules\Platform\Domain\Tenancy\Mode;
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
})->with(['null', 'stripe', 'simplepay', 'elavon']);

it('amit az adapter TAGAD, azt a hívása el is utasítja', function (string $driver) {
    // A leképzés, ami ma létezik: a kiegyenlítési riport a `payout_reporting`-on
    // áll. Ez az egyetlen képesség, aminek ma egy konkrét metódus felel meg —
    // és pont ez az, amiben a második adapter különbözni fog, mert a
    // Stripe-alakú főkönyvi export nem általános.
    //
    // Csak a TAGADÓ irány van itt. Az „állítja és tudja" irányra írt korábbi
    // állítás — hogy a metódust nem a `NullGateway` deklarálja — tautológia
    // volt: minden adapternél a saját osztálya deklarálja, akármit is csinál a
    // metódus. Mérve: a `StripeGateway::balanceTransactions()` első sorát üres
    // oldalra cserélve ez a teszt zöld maradt. Azt az irányt a
    // `StripeGatewayTest` méri viselkedéssel, hamis HTTP-válasszal.
    $gateway = gateway_for($driver);
    $denies = ! $gateway->capabilities()->supports('payout_reporting');

    try {
        $gateway->balanceTransactions(Carbon::now()->subDay(), Carbon::now());
        $raised = null;
    } catch (Throwable $e) {
        $raised = $e;
    }

    if ($denies) {
        expect($raised)->toBeInstanceOf(UnsupportedCapability::class);

        return;
    }

    // A másik irány, állítás nélkül hagyva korábban: aki ÁLLÍTJA a képességet,
    // az nem utasíthatja el a hívását. A hívás így is elszáll — mérve nem a
    // hálózaton, hanem a fiók-kapun („nincs ilyen szolgáltatói fiók
    // feljegyezve"), két réteggel a képesség-logika előtt —, de nem EZZEL a
    // kivétellel, és pont ez a különbség a mérhető.
    //
    // A `toBeNull` külön: egy `not->toBeInstanceOf` null esetén is átmegy,
    // tehát „nem szállt el semmivel" ugyanúgy zöld lenne, mint „a helyes
    // dologgal szállt el".
    expect($raised)->not->toBeNull()
        ->and($raised)->not->toBeInstanceOf(UnsupportedCapability::class);
})->with(['null', 'stripe', 'simplepay', 'elavon']);

it('minden adapter TELJES képességhalmaza ki van mondva', function (string $driver, array $expected) {
    // Mindkét irányban fog: ami lekerül, és ami felkerül. A `supports()`-ot
    // egyenként `toBeBool()`-lal állítani tautológia — a visszatérési típusa
    // `bool` —, tehát a korábbi alak csak a konstruktor elgépelés-ellenőrzését
    // mérte. Ez a halmaz az, ami egy csendes bővítést vagy szűkítést elkap:
    // a `payout_reporting` elcsúszása is pontosan így nézett ki, csak nem volt
    // aki nézze.
    $capabilities = gateway_for($driver)->capabilities();

    $declared = array_values(array_filter(
        GatewayCapabilities::NAMES,
        static fn (string $name): bool => $capabilities->supports($name),
    ));

    expect($declared)->toEqualCanonicalizing($expected);
})->with([
    // A `connect` 2026-12-12 óta (ADR 0012, Connect V2a): a merchant fiókja és
    // az onboarding-session nulla hitelesítővel. A Stripe a V3a-ban kapja meg.
    ['null', ['recurring', 'mit', 'partial_refund', 'multi_currency', 'connect']],
    // A `disputes` 2026-09-29 óta (HUMAN-QUEUE #28): a vitát a Stripe adapter
    // vissza tudja kérdezni, a másik kettő nem.
    // A `hosted_checkout` 2026-10-13 óta (HUMAN-QUEUE #119): ügyfél, hosztolt
    // kártyaoldal és kártyacsere-oldal a szolgáltatónál.
    ['stripe', ['recurring', 'mit', 'three_ds', 'partial_refund', 'multi_currency', 'payout_reporting', 'disputes', 'hosted_checkout', 'connect']],
    // A MÁSODIK adapter, és a lista a lényeg: nincs benne `payout_reporting`.
    // A szolgáltatónak nincs a rekonciliáció által olvasott alakú főkönyvi
    // exportja, és ezt a magnak tudnia kell — ez az a különbség, amiért az
    // M6.0 a listát egyáltalán olvashatóvá tette.
    ['simplepay', ['recurring', 'mit', 'three_ds', 'partial_refund', 'multi_currency']],
    // A harmadik (2026-11-01): hosztolt kártyaoldal és kereskedő által
    // kezdeményezett terhelés; nincs vita, nincs főkönyvi export, és nincs
    // `delayed_capture` sem — a szerződésben nincs capture-művelet.
    ['elavon', ['recurring', 'mit', 'three_ds', 'partial_refund', 'hosted_checkout']],
]);

it('a képességlistát ÉLES KÓD olvassa, nem csak a tesztek', function () {
    // Az őr, ami miatt ez a fájl létezik. Ha a `require()` utolsó éles hívója
    // is eltűnik, a lista visszaváltozik dokumentációvá, és a következő
    // elcsúszást megint csak egy éles incidens találja meg.
    //
    // AZ ADAPTEREN KÍVÜL. A korábbi alak az egész `app/`-ot nézte, és ezért a
    // `NullGateway` saját sorára is illeszkedett — egy adapter, ami önmagát
    // kérdezi, nem „az alkalmazás olvassa a listát". Mérve: az EGYETLEN
    // core-hívót törölve az őr zöld maradt, vagyis pont azt a visszacsúszást
    // nem vette észre, aminek a nevét viseli.
    $callers = [];

    foreach (Finder::create()->files()->in(base_path('app'))->name('*.php') as $file) {
        $path = 'app/'.$file->getRelativePathname();

        if (str_contains($path, 'Modules/Payments/Infrastructure/')) {
            continue;
        }

        if (str_contains((string) $file->getContents(), 'capabilities()->require(')) {
            $callers[] = $path;
        }
    }

    expect($callers)->not->toBeEmpty(
        'A képességlistát az adaptereken KÍVÜL senki nem kérdezi meg; visszacsúszott dokumentációvá.'
    );
});

function gateway_for(string $driver): PaymentGateway
{
    config()->set('ventpay.payments.driver', $driver);
    config()->set('ventpay.live.payments', $driver !== 'null');
    config()->set('ventpay.payments.stripe.secret', 'rk_'.'test_placeholder');
    config()->set('ventpay.payments.simplepay.merchant', 'TESZT');
    config()->set('ventpay.payments.simplepay.secret', 'ventpay-testing-simplepay-secret-0001');
    config()->set('ventpay.payments.elavon.merchant_alias', 'sandboxalias');
    config()->set('ventpay.payments.elavon.secret_key', 'sk_sandbox_placeholder');

    $context = app(TenantContext::class);

    if (! $context->has()) {
        $context->bind(Tenant::create(['slug' => 'alpha-'.$driver, 'name' => 'Alpha', 'timezone' => 'UTC'])->id, Mode::Test);
    }

    app()->forgetInstance(PaymentGateway::class);

    return app(PaymentGateway::class);
}

it('amit az adapter a vitáról TAGAD, azt a visszakérdezése is elutasítja — nem csendes null', function (string $driver) {
    // Egy tagadott képesség után adott `null` a hívónak azt mondaná, hogy a
    // szolgáltató nem tudott válaszolni — és a vita-esemény örökké
    // újrapróbálna (PR #83 review).
    $gateway = gateway_for($driver);

    expect($gateway->capabilities()->supports('disputes'))->toBeFalse()
        ->and(fn () => $gateway->findDispute('dp_teszt'))->toThrow(UnsupportedCapability::class);
})->with(['null', 'simplepay', 'elavon']);

it('a connect képesség nélküli adapter HANGOSAN utasít el — a merchant-út nem kap csendes semmit', function (string $driver) {
    expect(fn () => gateway_for($driver)->capabilities()->require('connect'))->toThrow(UnsupportedCapability::class)
        ->and(gateway_for($driver))->not->toBeInstanceOf(ConnectGateway::class);
})->with(['simplepay', 'elavon']);

it('a Stripe adapter a connect képességgel együtt a szerződést is teljesíti (Connect V3a)', function () {
    expect(gateway_for('stripe')->capabilities()->supports('connect'))->toBeTrue()
        ->and(gateway_for('stripe'))->toBeInstanceOf(ConnectGateway::class);
});
