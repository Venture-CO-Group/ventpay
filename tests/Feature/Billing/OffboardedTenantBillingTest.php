<?php

declare(strict_types=1);

use App\Modules\Billing\Application\RunBillingCycle;
use App\Modules\Billing\Application\TokenPackageOrders;
use App\Modules\Billing\Domain\Contracts\BillingDocuments;
use App\Modules\Billing\Domain\Contracts\TokenPackageDocuments;
use App\Modules\Catalog\Domain\Contracts\Catalogue;
use App\Modules\Catalog\Domain\Contracts\TokenPackages;
use App\Modules\Catalog\Domain\Pricing\PricingModel;
use App\Modules\Customers\Domain\Contracts\Customers;
use App\Modules\Metering\Domain\Contracts\TokenWallets;
use App\Modules\Payments\Domain\Contracts\Payments;
use App\Modules\Platform\Domain\Contracts\TenantContext;
use App\Modules\Platform\Domain\Money\Currency;
use App\Modules\Platform\Domain\Money\Money;
use App\Modules\Platform\Domain\Tenancy\Mode;
use App\Modules\Platform\Domain\Tenancy\TenantOffboarded;
use App\Modules\Platform\Infrastructure\Eloquent\Tenant;
use App\Modules\Subscriptions\Domain\Contracts\Subscriptions;
use App\Modules\Subscriptions\Domain\SubscriptionState;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Concerns\LoadsTaxRates;
use Tests\Concerns\RebuildsSchemaWithoutTransaction;

uses(RebuildsSchemaWithoutTransaction::class, LoadsTaxRates::class);

/**
 * HUMAN-QUEUE #80 (a): a kivezetett bérlőt a számlázási lánc kihagyja — se
 * felvetés, se adódöntés, se véglegesítés, se terhelés. A bérlő pénze, de a
 * tulajdonosi döntés (2026-10-01) szerint a lánc egyszerűen megáll rajta.
 *
 * `RebuildsSchemaWithoutTransaction`, nem `RefreshesSchema` (mint a
 * `BillingCycleTest` többi tesztje): a kivezetés jelzőjét csak az OWNER
 * kapcsolat írhatja — az alkalmazás-szerep csak SELECT-et és INSERT-et kap a
 * `tenants` táblán (`enable_row_level_security` migráció) —, és egy másik
 * kapcsolat nem látja ennek a tesztnek a (különben visszagörgetett)
 * tranzakciójában még el nem köteleződött bérlő-sort. Tranzakció nélkül
 * mindkét kapcsolat ugyanazt a, valóban elkötelezett, sort látja.
 */
beforeEach(function () {
    $this->context = app(TenantContext::class);
    $this->tenant = Tenant::create(['slug' => 'off-bill', 'name' => 'Alpha Kft.', 'timezone' => 'Europe/Budapest']);
    $this->context->bind($this->tenant->id, Mode::Test);

    $huf = new Currency('HUF', 0);
    $catalogue = app(Catalogue::class);
    $plan = $catalogue->createPlan('ventstudio', 'pro', 'Pro');
    $version = $catalogue->draftVersion($plan->id);
    $catalogue->addPrice($version->id, $huf, 'month', PricingModel::Flat, Money::of(31_000, $huf));
    $catalogue->publish($version->id);
    $this->version = $version->id;

    $this->loadTaxRate('HU', 'standard', 2700);

    Carbon::setTestNow(Carbon::parse('2026-03-01T00:00:00', 'Europe/Budapest'));
});

afterEach(fn () => Carbon::setTestNow());

function offboarded_billing_customer(string $name): string
{
    $customers = app(Customers::class);
    $id = $customers->create($name)->id;
    $customers->setBillingProfile($id, 'HUF', $customers->setBillingAddress($id, 'HU', '1011', 'Budapest', 'Fő utca 1.'));

    $payments = app(Payments::class);
    $method = $payments->storePaymentMethod($id, 'pm_'.substr(md5($name), 0, 8), 'visa', '4242');
    $payments->acceptMandate($method->id, 'v1', 'Hozzájárulok.', 'HU');

    return $id;
}

function offboarded_billing_subscription(string $customerId): string
{
    $subscriptions = app(Subscriptions::class);
    $subscription = $subscriptions->create($customerId, test()->version, 'HUF');
    $subscriptions->transition($subscription->id, SubscriptionState::Active, 'fizetve');

    return $subscription->id;
}

function offboarded_billing_cycle_at(string $moment): array
{
    Carbon::setTestNow(Carbon::parse($moment, 'Europe/Budapest'));

    return app(RunBillingCycle::class)->handle(Carbon::now());
}

it('a kivezetett bérlőt a számlázási lánc teljesen kihagyja', function () {
    config()->set('ventpay.live.payments', true);
    $subscription = offboarded_billing_subscription(offboarded_billing_customer('Kilépő Kft.'));

    DB::connection('pgsql_owner')->table('tenants')->where('id', $this->tenant->id)->update(['offboarded_at' => now()]);

    $report = offboarded_billing_cycle_at('2026-04-01T00:05:00');

    expect($report)->toMatchArray(['raised' => 0, 'reassessed' => 0, 'finalized' => 0, 'charged' => 0, 'no_method' => 0, 'outside_window' => 0, 'failed' => 0])
        ->and(DB::table('billing_documents')->where('subscription_id', $subscription)->count())->toBe(0)
        ->and(DB::table('payments')->count())->toBe(0);
});

it('a kivezetés UTÁN is kihagyja a láncot — egy már felvetett bizonylatot sem véglegesít tovább, sem terhel', function () {
    config()->set('ventpay.live.payments', false);
    $subscription = offboarded_billing_subscription(offboarded_billing_customer('Később Kilépő Kft.'));

    // Kivezetés előtt: a felvetés és a véglegesítés a szokásos módon
    // lezajlik — a kapcsoló csak a TERHELÉST tartja vissza (lásd
    // `BillingCycleTest`, „PAYMENTS_LIVE nélkül nem terhel").
    offboarded_billing_cycle_at('2026-04-01T00:05:00');
    $raised = DB::table('billing_documents')->where('subscription_id', $subscription)->first();
    expect($raised)->not->toBeNull();
    $statusBefore = $raised->status;

    DB::connection('pgsql_owner')->table('tenants')->where('id', $this->tenant->id)->update(['offboarded_at' => now()]);
    config()->set('ventpay.live.payments', true);

    $report = offboarded_billing_cycle_at('2026-04-01T01:05:00');

    expect($report)->toMatchArray(['finalized' => 0, 'charged' => 0])
        ->and(DB::table('billing_documents')->where('subscription_id', $subscription)->value('status'))->toBe($statusBefore)
        // Nem csak az, hogy nem véglegesített/terhelt tovább: EGYETLEN
        // bizonylat maradt a periódusra — egy második kör nem vetett fel
        // egy újat sem (a `raised` fenti nullája ezt a számlálóban mondja,
        // ez pedig a táblán, a kettő nem ugyanaz az állítás).
        ->and(DB::table('billing_documents')->where('subscription_id', $subscription)->count())->toBe(1)
        ->and(DB::table('payments')->count())->toBe(0);
});

it('nem kivezetett bérlőnél a kihagyás nem fut le — a lánc a szokásos módon véglegesít és terhel', function () {
    config()->set('ventpay.live.payments', true);
    $subscription = offboarded_billing_subscription(offboarded_billing_customer('Maradó Kft.'));

    $report = offboarded_billing_cycle_at('2026-04-01T00:05:00');

    expect($report)->toMatchArray(['raised' => 1, 'finalized' => 1, 'charged' => 1])
        ->and(DB::table('billing_documents')->where('subscription_id', $subscription)->value('status'))->toBe('paid');
});

/**
 * HUMAN-QUEUE #80 review (PR #100), (3): a token-jóváírás pótlása egy MÁR
 * KIFIZETETT ár teljesítése, nem terhelés — a pénz a fizetési esemény
 * pillanatában mozgott, függetlenül attól, mi a bérlő mai állapota. Ezért fut
 * az offboarded-kihagyás ELŐTT a `RunBillingCycle`-ben.
 */
it('a token-jóváírás pótlása kivezetett bérlőn is lefut — ez teljesítés, nem terhelés', function () {
    $customerId = offboarded_billing_customer('Dead Letter Kft.');

    $packages = app(TokenPackages::class);
    $package = $packages->publish(
        $packages->create('ventsign', 'signatures-100', '100 aláírás', 100, null, 'standard', Money::of(50_000, new Currency('HUF', 0)))->id
    );

    $documentId = app(TokenPackageDocuments::class)->open((string) Str::uuid(), $customerId, $package->id)->id;
    $billing = app(BillingDocuments::class);
    $billing->finalize($documentId);
    // Kifizetve, de az esemény nem jutott el a listenerig (dead letter) — a
    // tárca üres marad, amíg a ciklus nem pótolja.
    $billing->markPaid($documentId, 'pay-1');

    DB::connection('pgsql_owner')->table('tenants')->where('id', $this->tenant->id)->update(['offboarded_at' => now()]);

    $report = app(RunBillingCycle::class)->handle(Carbon::now());

    $tokens = app(TokenWallets::class);

    expect($report['token_orders_credited'])->toBe(1)
        // A FŐ sáv viszont kihagyva marad — ez nem egy második kivétel az
        // offboarded-szünethez, hanem pontosan ugyanaz, amit a fenti tesztek
        // mérnek.
        ->and($report)->toMatchArray(['raised' => 0, 'finalized' => 0, 'charged' => 0])
        ->and($tokens->balance($tokens->walletFor($customerId, 'ventsign')->id))->toBe(100);
});

/**
 * HUMAN-QUEUE #80 review (PR #100), SHOULD #1: a réges alak csak a
 * `Payments::chargeOffSession()`-ön állt meg — AZUTÁN, hogy a `complete()`
 * már véglegesítette (kiállította) a bizonylatot. Az eredmény egy ISSUED,
 * SOHA NEM TERHELT számla lett volna, amit senki nem szed be. A
 * `TokenPackageOrders::place()` most, MIELŐTT bármi keletkezne, megtagad.
 */
it('kivezetett bérlőn egy ÚJ token-rendelés a dokumentum létrehozása előtt elutasít — nincs nyitott vagy véglegesített bizonylat', function () {
    config()->set('ventpay.live.payments', true);
    $customerId = offboarded_billing_customer('Token Vevő Kft.');

    $packages = app(TokenPackages::class);
    $package = $packages->publish(
        $packages->create('ventsign', 'signatures-100', '100 aláírás', 100, null, 'standard', Money::of(50_000, new Currency('HUF', 0)))->id
    );

    DB::connection('pgsql_owner')->table('tenants')->where('id', $this->tenant->id)->update(['offboarded_at' => now()]);

    $orders = app(TokenPackageOrders::class);
    $orderKey = (string) Str::uuid();

    expect(fn () => $orders->place($customerId, $package->id, 'ventsign', $orderKey))
        ->toThrow(TenantOffboarded::class);

    $id = $orders->idFor('ventsign', $orderKey);

    // NEM csak az, hogy nem fizetett — EGYETLEN bizonylat sem keletkezett
    // erre a rendelésre, se nyitott, se véglegesített.
    expect(DB::table('billing_documents')->where('id', $id)->exists())->toBeFalse()
        ->and(DB::table('payments')->count())->toBe(0);
});

/**
 * HUMAN-QUEUE #80 review (PR #100), SHOULD #1: a `place()` saját kapuja csak
 * egy ÚJ rendelésre vonatkozik (`sale($id) === null`) — egy már létező
 * piszkozatot (pl. egy korábbi, adó-felülvizsgálatra parkolt rendelés
 * ismételt kulccsal) a `complete()` SAJÁT kapuja fogja meg, közvetlenül a
 * véglegesítés előtt.
 */
it('egy már létező, adó-eldöntött piszkozatot a complete() nem véglegesít kivezetett bérlőn — a bizonylat piszkozat marad', function () {
    config()->set('ventpay.live.payments', false);
    $customerId = offboarded_billing_customer('Meglévő Piszkozat Kft.');

    $packages = app(TokenPackages::class);
    $package = $packages->publish(
        $packages->create('ventsign', 'signatures-100', '100 aláírás', 100, null, 'standard', Money::of(50_000, new Currency('HUF', 0)))->id
    );

    $documentId = app(TokenPackageDocuments::class)->open((string) Str::uuid(), $customerId, $package->id)->id;
    expect(DB::table('billing_documents')->where('id', $documentId)->value('status'))->toBe('draft');

    DB::connection('pgsql_owner')->table('tenants')->where('id', $this->tenant->id)->update(['offboarded_at' => now()]);

    expect(fn () => app(TokenPackageOrders::class)->complete($documentId))->toThrow(TenantOffboarded::class);

    expect(DB::table('billing_documents')->where('id', $documentId)->value('status'))->toBe('draft')
        ->and(DB::table('payments')->count())->toBe(0);
});

it('kivezetett bérlőn egy egyszerű off-session terhelési kísérlet is a Payments choke pointon áll meg', function () {
    config()->set('ventpay.live.payments', true);
    $customerId = offboarded_billing_customer('Közvetlen Terhelés Kft.');
    $subscription = offboarded_billing_subscription($customerId);

    // Felvetve és véglegesítve, MÉG a kivezetés előtt — ugyanaz a bizonylat,
    // amit egy élő bérlőn a lánc most terhelne.
    config()->set('ventpay.live.payments', false);
    offboarded_billing_cycle_at('2026-04-01T00:05:00');
    $document = DB::table('billing_documents')->where('subscription_id', $subscription)->first();

    DB::connection('pgsql_owner')->table('tenants')->where('id', $this->tenant->id)->update(['offboarded_at' => now()]);
    config()->set('ventpay.live.payments', true);

    $methodId = DB::table('payment_methods')->where('customer_id', $customerId)->value('id');

    expect(fn () => app(Payments::class)->chargeOffSession($document->id, $methodId))
        ->toThrow(TenantOffboarded::class);

    expect(DB::table('payments')->count())->toBe(0);
});

/**
 * HUMAN-QUEUE #80 review (PR #100), SHOULD #2: `payDocument()` (on-session —
 * az ügyfél saját fizetése) ugyanazt a kaput kapja, mint `chargeOffSession()`
 * — EVERY charge, nem csak az off-session út.
 */
it('kivezetett bérlőn egy on-session terhelési kísérlet (payDocument) is a Payments choke pointon áll meg', function () {
    config()->set('ventpay.live.payments', true);
    $customerId = offboarded_billing_customer('On-Session Kft.');
    $subscription = offboarded_billing_subscription($customerId);

    config()->set('ventpay.live.payments', false);
    offboarded_billing_cycle_at('2026-04-01T00:05:00');
    $document = DB::table('billing_documents')->where('subscription_id', $subscription)->first();

    DB::connection('pgsql_owner')->table('tenants')->where('id', $this->tenant->id)->update(['offboarded_at' => now()]);
    config()->set('ventpay.live.payments', true);

    $methodId = DB::table('payment_methods')->where('customer_id', $customerId)->value('id');

    expect(fn () => app(Payments::class)->payDocument($document->id, $methodId))
        ->toThrow(TenantOffboarded::class);

    expect(DB::table('payments')->count())->toBe(0);
});
