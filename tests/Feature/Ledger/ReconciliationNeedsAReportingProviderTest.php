<?php

declare(strict_types=1);

use App\Modules\Ledger\Domain\Contracts\Reconciliation;
use App\Modules\Ledger\Infrastructure\ProviderLedger;
use App\Modules\Payments\Domain\Contracts\PaymentGateway;
use App\Modules\Payments\Domain\Gateway\BalanceTransactionPage;
use App\Modules\Payments\Domain\Gateway\CancelResult;
use App\Modules\Payments\Domain\Gateway\DisputeResult;
use App\Modules\Payments\Domain\Gateway\GatewayCapabilities;
use App\Modules\Payments\Domain\Gateway\GatewayEvent;
use App\Modules\Payments\Domain\Gateway\OffSessionRequest;
use App\Modules\Payments\Domain\Gateway\PaymentIntentRequest;
use App\Modules\Payments\Domain\Gateway\PaymentIntentResult;
use App\Modules\Payments\Domain\Gateway\RefundRequest;
use App\Modules\Payments\Domain\Gateway\RefundResult;
use App\Modules\Payments\Domain\Gateway\SetupIntentRequest;
use App\Modules\Payments\Domain\Gateway\SetupIntentResult;
use App\Modules\Payments\Domain\Gateway\WebhookVerification;
use App\Modules\Payments\Domain\UnsupportedCapability;
use App\Modules\Platform\Domain\ConnectionOutcome;
use App\Modules\Platform\Domain\Contracts\TenantContext;
use App\Modules\Platform\Domain\Money\Currency;
use App\Modules\Platform\Domain\Money\Money;
use App\Modules\Platform\Domain\Tenancy\Mode;
use App\Modules\Platform\Infrastructure\Eloquent\Tenant;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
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
    $this->context->bind($this->tenant->id, Mode::Test);

    $this->huf = new Currency('HUF', 0);
    $this->from = Carbon::parse('2026-03-01T00:00:00Z');
    $this->until = Carbon::parse('2026-04-01T00:00:00Z');
});

afterEach(fn () => Carbon::setTestNow());

it('NEM JELENTŐ szolgáltatón a riport megtagadja magát, nem talál ki eltéréseket', function () {
    expect(fn () => app(Reconciliation::class)->run($this->from, $this->until, $this->huf))
        ->toThrow(UnsupportedCapability::class);

    // A rossz válasz nem egy kivétel hiánya lenne, hanem egy
    // `unknown_transaction` sor: az azt állítja, hogy a szolgáltató szerint ez
    // a fizetés nem történt meg. Azt, hogy ilyen sor NEM keletkezik, a fenti
    // `toThrow` tartja — ebben a tesztben nincs rendezett mozgás, tehát egy
    // `items === 0` állítás itt szándéknyilatkozat lenne, nem mérés. A valódi
    // „hazug hónap" esetét a `ReconciliationTest` méri, jelentő szolgáltatóval.
});

it('a MAGOT is méri: a hazudó adaptert a CORE fogja meg, nem az adapter maga', function () {
    // A packet tézise ez az egy sor a `ProviderLedger`-ben, és önmagában semmi
    // nem őrizte: a `NullGateway` a saját `balanceTransactions()`-jében is dob,
    // tehát a fenti teszt akkor is zöld, ha a core meg sem kérdezi a listát.
    // Mérve: a core-ellenőrzést törölve mind a 2456 teszt zöld maradt.
    //
    // Ez a dupla az a valódi eset, ami miatt az ellenőrzés kell: egy adapter,
    // ami NEM deklarálja a képességet, de készségesen válaszol rá — a Barion és
    // a SimplePay reális alakja, és pontosan az, amit a régi Null driver
    // csinált. A magnak kell megállítania, nem az adapter jóindulatának.
    $liar = new class implements PaymentGateway
    {
        public function checkConnection(): ConnectionOutcome
        {
            return ConnectionOutcome::NotConfigured;
        }

        public function capabilities(): GatewayCapabilities
        {
            return new GatewayCapabilities(['recurring', 'mit']);
        }

        public function assertUsable(): void {}

        public function balanceTransactions(
            Carbon $from,
            Carbon $until,
            ?string $currency = null,
            ?string $cursor = null,
        ): BalanceTransactionPage {
            // Készséges és üres — a hazug hónap.
            return new BalanceTransactionPage([]);
        }

        public function createSetupIntent(SetupIntentRequest $request): SetupIntentResult
        {
            throw new RuntimeException('nem ez a teszt tárgya');
        }

        public function createPaymentIntent(PaymentIntentRequest $request): PaymentIntentResult
        {
            throw new RuntimeException('nem ez a teszt tárgya');
        }

        public function confirmOffSession(OffSessionRequest $request): PaymentIntentResult
        {
            throw new RuntimeException('nem ez a teszt tárgya');
        }

        public function refund(RefundRequest $request): RefundResult
        {
            throw new RuntimeException('nem ez a teszt tárgya');
        }

        public function cancelPaymentIntent(string $reference, string $idempotencyKey): CancelResult
        {
            throw new RuntimeException('nem ez a teszt tárgya');
        }

        public function findRefund(string $paymentReference, string $ourReference, Money $expected): ?RefundResult
        {
            return null;
        }

        public function findPaymentIntent(string $reference, Money $expected): ?PaymentIntentResult
        {
            return null;
        }

        public function findDispute(string $reference): ?DisputeResult
        {
            return null;
        }

        public function detachPaymentMethod(string $token): void {}

        public function verifyWebhook(string $payload, array $headers): WebhookVerification
        {
            throw new RuntimeException('nem ez a teszt tárgya');
        }

        public function parseEvent(string $payload): GatewayEvent
        {
            throw new RuntimeException('nem ez a teszt tárgya');
        }
    };

    $ledger = new ProviderLedger($liar);

    expect(fn () => $ledger->between($this->from, $this->until))
        ->toThrow(UnsupportedCapability::class);
});

it('a parancs EGYSZER mondja meg, és megáll — nem bérlőnként hasal el', function () {
    // Az, hogy a beállított szolgáltató tud-e főkönyvet jelenteni, a
    // SZOLGÁLTATÓ tulajdonsága, nem a bérlőé: minden bérlőre ugyanaz. A
    // parancs bérlőnkénti tűrése — ami egy kiesés ellen helyes — itt
    // bérlőnként egy azonos log-sort termelne, és eltemetné az egyetlen tényt,
    // ami számít.
    //
    // HÁROM bérlő, mert egy bérlővel az „egyszer" és a „bérlőnként"
    // ugyanaz a kimenet — a teszt korábbi alakja emiatt akkor is zöld maradt,
    // amikor a parancs pont azt csinálta, amit a neve tilt. Mérve.
    foreach (['beta', 'gamma'] as $slug) {
        Tenant::create(['slug' => $slug, 'name' => ucfirst($slug), 'timezone' => 'UTC']);
    }

    $this->context->forget();

    // `Artisan::call`, mert a kimenet DARABSZÁMA a tét, és a `$this->artisan()`
    // váró objektuma csak tartalmazásra tud állítani.
    $exit = Artisan::call('ventpay:reconcile', [
        '--from' => '2026-03-01',
        '--until' => '2026-04-01',
    ]);

    expect($exit)->toBe(1)
        ->and(substr_count(Artisan::output(), 'cannot report its own ledger'))->toBe(1);

    // És egyetlen bérlő sem kapott hibás futássort. A szolgáltató képessége nem
    // az ő dolga — egy `failed` sor az első bérlőnél, minden éjjel, egy éven át
    // háromszázhatvanöt hamis ujjal-mutogatás.
    //
    // BÉRLŐNKÉNT, bekötve. Ennek az állításnak a korábbi alakja kötetlen
    // kontextusban számolt egy RLS-sel védett táblán, ahol a policy
    // `nullif(current_setting(...), '')::uuid` — bérlő nélkül NULL, tehát a
    // lekérdezés MINDEN esetben nullát ad, akármit írt a parancs. Mérve: az
    // előzetes ellenőrzést törölve a sor létrejön az első bérlőnél, és a teszt
    // korábbi alakja ezt nem vette észre.
    //
    // Általánosan: egy scope-olt táblán, kötetlen kontextusban futó
    // `count() === 0` állítás tautológia.
    // A ciklus tárgya is állítva: egy üres lista nulla állítást futtatna, és a
    // teszt némán zöld lenne — ugyanaz a tautológia, egy szinttel feljebb.
    expect(Tenant::all())->toHaveCount(3);

    foreach (Tenant::all() as $tenant) {
        expect($this->context->runFor($tenant->id, fn (): int => DB::table('reconciliation_runs')->count(), Mode::Test))
            ->toBe(0, "A(z) {$tenant->slug} bérlő hibás futássort kapott");
    }
});
