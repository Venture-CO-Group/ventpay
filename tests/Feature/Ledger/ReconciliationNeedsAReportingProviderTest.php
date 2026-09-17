<?php

declare(strict_types=1);

use App\Modules\Ledger\Domain\Contracts\Reconciliation;
use App\Modules\Payments\Domain\Contracts\SettledMovements;
use App\Modules\Payments\Domain\Gateway\BalanceTransactionType;
use App\Modules\Payments\Domain\Payment\SettledMovement;
use App\Modules\Payments\Domain\UnsupportedCapability;
use App\Modules\Platform\Domain\Contracts\TenantContext;
use App\Modules\Platform\Domain\Money\Currency;
use App\Modules\Platform\Domain\Money\Money;
use App\Modules\Platform\Infrastructure\Eloquent\Tenant;
use Illuminate\Support\Carbon;
use Tests\Concerns\RefreshesSchema;

uses(RefreshesSchema::class);

/**
 * Az első dolog, amit a MÁSODIK gateway bizonyít — és adapter nélkül is igaz.
 *
 * A `GatewayCapabilities` a spec 12.1 szerint azt mondja meg, mit tud egy
 * szolgáltató. Megmérve: az alkalmazásban **soha, sehol nem kérdezi meg senki**.
 * A `capabilities()`-t csak az adapterek deklarálják és a tesztek olvassák; a
 * `require()`-nek nulla hívója van éles kódban. Egy deklaráció, amit senki nem
 * olvas, nem absztrakció, hanem dokumentáció — és pont azon a ponton hallgat,
 * ahol a második adapter különbözik az elsőtől.
 *
 * A legdrágább eset a kiegyenlítési riport. A `payout_reporting` az a képesség,
 * amit a Null driver MA sem hirdet, és amit egy egész sor valódi szolgáltató
 * (Barion, SimplePay) sem ad a Stripe alakjában. A `ProviderLedger` mégis
 * meghívja a `balanceTransactions()`-t, és amit visszakap — egy üres oldalt —,
 * azt „a szolgáltató szerint nem történt semmi"-ként dolgozza fel.
 *
 * A következmény nem egy hiányzó funkció, hanem egy HAZUG riport: minden helyi
 * fizetés `unknown_transaction` lesz, a hónap sosem zárható, és az operátor
 * olyan eltéréseket magyaráz egyesével, amik nem eltérések — csak a
 * szolgáltatónak nincs ilyen API-ja. „Nem tudom megmondani" és „nem történt
 * semmi" a pénzügyben két különböző válasz, és pont ezt a kettőt ejtette egybe.
 */
beforeEach(function () {
    // A Null driver, amin a rendszer MA fut: a képességlistájában nincs
    // `payout_reporting`, és ez a lista igazat mond — nincs mit jelentenie.
    config()->set('ventpay.payments.driver', 'null');
    config()->set('ventpay.live.payments', false);

    $this->context = app(TenantContext::class);
    $this->tenant = Tenant::create(['slug' => 'alpha', 'name' => 'Alpha', 'timezone' => 'Europe/Budapest']);
    $this->context->bind($this->tenant->id);

    $this->huf = new Currency('HUF', 0);
    $this->from = Carbon::parse('2026-03-01T00:00:00Z');
    $this->until = Carbon::parse('2026-04-01T00:00:00Z');
});

afterEach(fn () => Carbon::setTestNow());

it('NEM JELENTŐ szolgáltatón a riport megtagadja magát, nem talál ki eltéréseket', function () {
    // Egy valódi, rendezett fizetés a mi oldalunkon. Nélküle a teszt akkor is
    // átmenne, ha a riport egyszerűen nem csinál semmit — így viszont van mit
    // hamisan eltérésnek nevezni.
    $huf = $this->huf;

    app()->forgetInstance(Reconciliation::class);
    app()->instance(SettledMovements::class, new class($huf) implements SettledMovements
    {
        public function __construct(private readonly Currency $currency) {}

        public function currenciesUsed(): array
        {
            return [$this->currency];
        }

        public function between(Carbon $from, Carbon $until, Currency $currency): array
        {
            return [new SettledMovement(
                gatewayReference: 'pi_valodi',
                type: BalanceTransactionType::Charge,
                amount: Money::of(31_000, $currency),
                occurredAt: Carbon::parse('2026-03-15T10:00:00Z'),
            )];
        }
    });

    // A rossz válasz az lenne, hogy egy `unknown_transaction` sor születik:
    // az azt állítja, hogy a szolgáltató szerint ez a fizetés nem történt meg.
    // A helyes válasz az, hogy a kérdést nem lehet feltenni ennek a
    // szolgáltatónak.
    expect(fn () => app(Reconciliation::class)->run($this->from, $this->until, $this->huf))
        ->toThrow(UnsupportedCapability::class);
});

it('a parancs EGYSZER mondja meg, és megáll — nem bérlőnként hasal el', function () {
    // Az, hogy a beállított szolgáltató tud-e főkönyvet jelenteni, a
    // SZOLGÁLTATÓ tulajdonsága, nem a bérlőé: minden bérlőre ugyanaz. A
    // parancs bérlőnkénti tűrése — ami egy kiesés ellen helyes — itt
    // bérlőnként egy azonos log-sort termelne, és eltemetné az egyetlen tényt,
    // ami számít.
    $this->context->forget();

    $this->artisan('ventpay:reconcile', [
        '--from' => '2026-03-01',
        '--until' => '2026-04-01',
    ])
        ->expectsOutputToContain('cannot report its own ledger')
        ->assertFailed();
});
