<?php

declare(strict_types=1);

use App\Modules\Billing\Domain\Contracts\BillingDocuments;
use App\Modules\Billing\Domain\Contracts\BillingRun;
use App\Modules\Catalog\Domain\Contracts\Catalogue;
use App\Modules\Catalog\Domain\Pricing\PricingModel;
use App\Modules\Customers\Domain\Contracts\Customers;
use App\Modules\Ledger\Domain\Contracts\Reconciliation;
use App\Modules\Ledger\Domain\Reconciliation\ReconciliationResult;
use App\Modules\Payments\Domain\Contracts\Payments;
use App\Modules\Platform\Domain\Contracts\TenantContext;
use App\Modules\Platform\Domain\Money\Currency;
use App\Modules\Platform\Domain\Money\Money;
use App\Modules\Platform\Domain\Tenancy\Mode;
use App\Modules\Platform\Infrastructure\Eloquent\Tenant;
use App\Modules\Subscriptions\Domain\Contracts\Subscriptions;
use App\Modules\Subscriptions\Domain\SubscriptionState;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Tests\Concerns\RefreshesSchema;

uses(RefreshesSchema::class);

/**
 * A szolgáltatói könyv az EGÉSZ platformé, az összevetés egy bérlőé.
 *
 * Egy szolgáltatói fiók szolgál ki minden bérlőt (HUMAN-QUEUE #22), tehát a
 * `balance_transactions` válasza mindenki mozgását hozza. Attribúció nélkül
 * Béta `pi_…` hivatkozása Alpha `reconciliation_items` sorába kerülne
 * `missing_event`-ként — egy másik ügyfél azonosítója egy idegen bérlő
 * könyvelésébe, amit aztán egy embernek kell kimagyaráznia, mielőtt a hónap
 * zárható. A tenancy-határ nem fogja meg, mert a sor jogszerűen Alpháé.
 *
 * Végig valódi rekonciliálóval és valódi fizetésekkel: a szintetikus olvasó
 * pont ezt a rést fedte el.
 */
beforeEach(function () {
    config()->set('ventpay.payments.driver', 'stripe');
    config()->set('ventpay.live.payments', true);
    config()->set('ventpay.payments.stripe.secret', 'rk_'.'test_placeholder');

    // Minden terhelés SAJÁT intent-hivatkozást kap. Közös fixtúra-azonosítóval
    // mindkét bérlő fizetése ugyanarra a `pi_…`-re állna, a tulajdonos-térkép
    // pedig az elsőnek adná — vagyis a teszt pont azt a keveredést gyártaná,
    // amit mérni akar.
    Http::fake([
        'api.stripe.com/v1/payment_intents' => Http::sequence()
            ->push(['id' => 'pi_alpha', 'object' => 'payment_intent', 'amount' => 3_100_000,
                'currency' => 'huf', 'status' => 'succeeded', 'livemode' => false])
            ->push(['id' => 'pi_beta', 'object' => 'payment_intent', 'amount' => 3_100_000,
                'currency' => 'huf', 'status' => 'succeeded', 'livemode' => false]),
    ]);

    $this->context = app(TenantContext::class);
    $this->huf = new Currency('HUF', 0);
    $this->from = Carbon::parse('2026-04-01T00:00:00Z');
    $this->until = Carbon::parse('2026-04-02T00:00:00Z');
});

afterEach(fn () => Carbon::setTestNow());

/**
 * Egy bérlő, egy aktív előfizetéssel és egy rendezett fizetéssel.
 *
 * @return array{0: string, 1: string} a bérlő azonosítója és a fizetés szolgáltatói hivatkozása
 */
function tenant_with_payment(string $slug): array
{
    $tenant = Tenant::create(['slug' => $slug, 'name' => ucfirst($slug), 'timezone' => 'Europe/Budapest']);
    app(TenantContext::class)->bind($tenant->id, Mode::Test);

    DB::table('gateway_accounts')->insert([
        'id' => (string) Str::uuid(),
        'tenant_id' => $tenant->id,
        'provider' => 'stripe',
        'external_account_id' => 'acct_probe',
        'livemode' => false,
        'credential_source' => 'env',
        'display_name' => 'sandbox',
        'created_at' => now(),
        'updated_at' => now(),
    ]);

    $huf = new Currency('HUF', 0);
    $catalogue = app(Catalogue::class);
    $plan = $catalogue->createPlan('ventstudio', 'pro', 'Pro');
    $version = $catalogue->draftVersion($plan->id);
    $catalogue->addPrice($version->id, $huf, 'month', PricingModel::Flat, Money::of(31_000, $huf));
    $catalogue->publish($version->id);

    Carbon::setTestNow(Carbon::parse('2026-03-01T00:00:00', 'Europe/Budapest'));

    $customer = untaxed_customer(app(Customers::class)->create('Fizető Kft.')->id);
    $subscription = app(Subscriptions::class)->create($customer, $version->id, 'HUF');
    app(Subscriptions::class)->transition($subscription->id, SubscriptionState::Active, 'fizetve');

    Carbon::setTestNow(Carbon::parse('2026-04-01T10:00:00', 'Europe/Budapest'));
    app(BillingRun::class)->execute(Carbon::now());

    $documentId = (string) DB::table('billing_documents')->value('id');
    app(BillingDocuments::class)->finalize($documentId);

    $method = app(Payments::class)->storePaymentMethod($customer, 'pm_teszt', 'visa', '4242');
    $payment = app(Payments::class)->payDocument($documentId, $method->id);

    return [$tenant->id, (string) $payment->gatewayReference];
}

/**
 * @param  list<string>  $references
 */
function platform_ledger(array $references): void
{
    Http::fake([
        'api.stripe.com/v1/balance_transactions*' => Http::response([
            'object' => 'list',
            'has_more' => false,
            'data' => array_map(fn (string $reference, int $index): array => [
                'id' => 'txn_'.$index,
                'object' => 'balance_transaction',
                'type' => 'charge',
                'amount' => 3_100_000,
                'fee' => 0,
                'net' => 3_100_000,
                'currency' => 'huf',
                'created' => Carbon::parse('2026-04-01T10:00:00Z')->getTimestamp(),
                'source' => ['id' => 'ch_'.$index, 'object' => 'charge', 'payment_intent' => $reference],
            ], $references, array_keys($references)),
        ]),
    ]);
}

it('egy bérlő futása nem látja a másik bérlő mozgásait', function () {
    [$alpha, $alphaReference] = tenant_with_payment('alpha');
    [$beta, $betaReference] = tenant_with_payment('beta');

    // A szolgáltató mindkettőt visszaadja, mert egy fiókon mennek.
    platform_ledger([$alphaReference, $betaReference]);

    $this->context->bind($alpha, Mode::Test);
    app()->forgetInstance(Reconciliation::class);
    $outcome = app(Reconciliation::class)->run($this->from, $this->until, $this->huf);
    $result = $outcome->result;

    expect($result->findings)->toBe([])
        // A másik bérlő mozgása nem tétel, de nem is láthatatlan — csak nem a
        // bérlő eredményén, hanem az üzemeltetőén.
        ->and($outcome->diagnostics->foreignCount)->toBe(1)
        ->and($outcome->diagnostics->unattributed)->toBe([])
        // Egyetlen bérlő összege, nem a platformé.
        ->and($result->providerTotal->amountMinor)->toBe(31_000)
        ->and($result->recordedTotal->amountMinor)->toBe(31_000);

    // És a másik bérlő hivatkozása SEHOL nem jelenik meg Alpha soraiban.
    expect(DB::table('reconciliation_items')->count())->toBe(0);
});

it('a másik bérlő hivatkozása nem kerül be idegen tételként', function () {
    [$alpha] = tenant_with_payment('alpha');
    [, $betaReference] = tenant_with_payment('beta');

    // Alpha fizetése nincs a szolgáltatói listán, Bétáé igen.
    platform_ledger([$betaReference]);

    $this->context->bind($alpha, Mode::Test);
    app()->forgetInstance(Reconciliation::class);
    $result = app(Reconciliation::class)->run($this->from, $this->until, $this->huf)->result;

    // Alpha SAJÁT fizetése hiányzik a szolgáltatótól — ez valódi tétel.
    expect($result->findings)->toHaveCount(1)
        ->and($result->findings[0]->internalReference)->not->toBe($betaReference);

    $references = DB::table('reconciliation_items')->pluck('external_reference')->all();

    expect($references)->not->toContain($betaReference);
});

it('a senkihez nem tartozó mozgás nem lesz csendben egy bérlőé', function () {
    // Egy terhelés, amit nem mi hoztunk létre (szolgáltatói felületről), vagy
    // amihez elveszett a tulajdonos-sor. Ez a legriasztóbb dolog, amit ez a
    // job láthat — de nem ennek a bérlőnek a tétele.
    [$alpha, $alphaReference] = tenant_with_payment('alpha');

    platform_ledger([$alphaReference, 'pi_senkie']);

    $this->context->bind($alpha, Mode::Test);
    app()->forgetInstance(Reconciliation::class);
    $outcome = app(Reconciliation::class)->run($this->from, $this->until, $this->huf);

    expect($outcome->result->findings)->toBe([])
        // A gazdátlan mozgás nem a bérlő eredményén utazik: egy admin képernyő
        // biztosan azt rendereli, és ott más bérlők hivatkozásai jelennének
        // meg — a B1 szivárgás visszatérve egy másik ajtón.
        ->and($outcome->diagnostics->unattributed)->toBe(['pi_senkie']);
});

it('a bérlőnek szóló eredmény nem hordoz platform-szintű adatot', function () {
    // Az első review blokkolója az volt, hogy más bérlők hivatkozásai ennek a
    // bérlőnek a soraiba kerültek. Ugyanaz visszatérhetne egy másik ajtón: egy
    // admin képernyő biztosan a `ReconciliationResult`-ot rendereli, és ami
    // ráteszünk, az ott meg is jelenik.
    $fields = array_map(
        fn (ReflectionProperty $property): string => $property->getName(),
        (new ReflectionClass(ReconciliationResult::class))->getProperties(),
    );

    sort($fields);

    expect($fields)->toBe(['findings', 'ledgerTotal', 'providerTotal', 'recordedTotal', 'runId']);
});

it('a szolgáltatói fiók nélküli bérlő futása akkor is elbukik, ha másik bérlő már lekérte a könyvet', function () {
    // A könyvet ablakonként egyszer lapozzuk végig, és a többi bérlő a
    // memóriából kapja. A hálózati hívás megspórolható; a „nem hívunk olyan
    // szolgáltatói fiókot, amit senki nem írt le" ellenőrzés nem — mögé bújva
    // a második bérlőtől kezdve senki nem érné el, és egy bérlő, aki sosem
    // kötötte be a szolgáltatót (vagy éles fiókot írt be teszt-kulcs mellé),
    // simán rekonciliálna és zárná a hónapjait.
    [$alpha, $alphaReference] = tenant_with_payment('alpha');

    // Béta létezik, fizetése van — de szolgáltatói fiókja nincs bejegyezve.
    [$beta] = tenant_with_payment('beta');
    DB::table('gateway_accounts')->where('tenant_id', $beta)->delete();

    platform_ledger([$alphaReference]);

    // Alpha futása megmelegíti a memóriát.
    $this->context->bind($alpha, Mode::Test);
    app()->forgetInstance(Reconciliation::class);
    app(Reconciliation::class)->run($this->from, $this->until, $this->huf);

    // A példányt NEM felejtjük el: a memoizálás így él, ahogy a parancsban is,
    // és a teszt pont azt méri, hogy a kapu a memo ELŐTT fut.
    $this->context->bind($beta, Mode::Test);

    expect(fn () => app(Reconciliation::class)->run($this->from, $this->until, $this->huf))
        ->toThrow(RuntimeException::class);
});
