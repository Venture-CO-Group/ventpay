<?php

declare(strict_types=1);

use App\Modules\Billing\Domain\Contracts\BillingDocuments;
use App\Modules\Billing\Domain\Contracts\BillingRun;
use App\Modules\Billing\Domain\Contracts\TokenPackageDocuments;
use App\Modules\Catalog\Domain\Contracts\Catalogue;
use App\Modules\Catalog\Domain\Contracts\TokenPackages;
use App\Modules\Catalog\Domain\Pricing\PricingModel;
use App\Modules\Customers\Domain\Contracts\Customers;
use App\Modules\Dunning\Application\ApplyDisputeLost;
use App\Modules\Dunning\Domain\Contracts\DisputeHolds;
use App\Modules\Entitlements\Domain\Contracts\Entitlements;
use App\Modules\Entitlements\Domain\EntitlementAccess;
use App\Modules\Payments\Domain\Contracts\Payments;
use App\Modules\Payments\Domain\Gateway\DisputeReason;
use App\Modules\Payments\Domain\Gateway\DisputeResult;
use App\Modules\Payments\Domain\Gateway\GatewayObjectKind;
use App\Modules\Payments\Domain\Payment\DisputeState;
use App\Modules\Payments\Domain\Payment\PaymentRef;
use App\Modules\Payments\Infrastructure\NullGateway;
use App\Modules\Platform\Domain\Contracts\Outbox;
use App\Modules\Platform\Domain\Contracts\TenantContext;
use App\Modules\Platform\Domain\Money\Currency;
use App\Modules\Platform\Domain\Money\Money;
use App\Modules\Platform\Domain\Outbox\OutboxEvent;
use App\Modules\Platform\Domain\Tenancy\Mode;
use App\Modules\Platform\Infrastructure\Eloquent\Tenant;
use App\Modules\Platform\Infrastructure\Outbox\RelayOutbox;
use App\Modules\Subscriptions\Domain\Contracts\Subscriptions;
use App\Modules\Subscriptions\Domain\SubscriptionState;
use App\Modules\Webhooks\Domain\Contracts\OutboundAddresses;
use App\Modules\Webhooks\Domain\Contracts\WebhookEndpoints;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Tests\Concerns\RefreshesSchema;
use Tests\Doubles\AllowsAnyOutboundAddress;
use Tests\Doubles\ScriptedGateway;

uses(RefreshesSchema::class);

/**
 * HUMAN-QUEUE #96 (b), owner decision of 2026-10-01, reworked per the PR #102
 * review (design SHOULD accepted 2026-10-02): a lost dispute's own
 * subscription consequence is no longer Payments calling Subscriptions
 * inside the dispute's own transaction — it is this module's own listener on
 * `dispute.lost`, exactly like `payment.failed`/`payment.succeeded` already
 * are (`DunningServiceProvider::followPayments()`). These tests measure the
 * REAL path: the dispute's own flow, the outbox relay, and the listener —
 * never a direct call to the listener's private method.
 */
beforeEach(function () {
    Carbon::setTestNow(Carbon::parse('2026-03-01T00:00:00', 'Europe/Budapest'));

    $this->huf = new Currency('HUF', 0);
});

afterEach(fn () => Carbon::setTestNow());

/**
 * A tenant, bound, with a plan version ready to subscribe to.
 *
 * @return array{tenant: Tenant, versionId: string}
 */
function dl_tenant(string $slug): array
{
    $tenant = Tenant::create(['slug' => $slug, 'name' => ucfirst($slug).' Kft.', 'timezone' => 'Europe/Budapest']);
    app(TenantContext::class)->bind($tenant->id, Mode::Test);

    $huf = new Currency('HUF', 0);
    $catalogue = app(Catalogue::class);
    $plan = $catalogue->createPlan('ventstudio', 'pro-'.Str::random(6), 'Pro');
    $version = $catalogue->draftVersion($plan->id);
    $catalogue->addPrice($version->id, $huf, 'month', PricingModel::Flat, Money::of(31_000, $huf));
    $catalogue->publish($version->id);

    return ['tenant' => $tenant, 'versionId' => $version->id];
}

function dl_customer(string $name = 'Vitatkozó Kft.'): string
{
    return untaxed_customer(app(Customers::class)->create($name)->id);
}

/**
 * An ACTIVE subscription, billed for its first period and paid — the
 * ordinary case every other starting state (past_due, paused, canceled) is
 * reached from by a further transition.
 *
 * @return array{customerId: string, subscriptionId: string, documentId: string, payment: PaymentRef}
 */
function dl_active_paid_subscription(string $versionId, string $customerId): array
{
    $subscription = app(Subscriptions::class)->create($customerId, $versionId, 'HUF');
    app(Subscriptions::class)->transition($subscription->id, SubscriptionState::Active, 'fizetve');

    // The period's own end, read back after activation — not `now()->addMonth()`,
    // which silently lands a day short here: "now" is midnight Budapest time,
    // a UTC instant the previous evening, and adding a calendar month to
    // THAT rounds the billed moment down to the wrong month's first day.
    $periodEnd = app(Subscriptions::class)->find($subscription->id)->currentPeriodEnd;
    Carbon::setTestNow($periodEnd->copy()->addMinutes(5));
    app(BillingRun::class)->execute(Carbon::now());

    $documentId = (string) DB::table('billing_documents')
        ->where('subscription_id', $subscription->id)
        ->orderByDesc('created_at')
        ->value('id');
    app(BillingDocuments::class)->finalize($documentId);

    $payments = app(Payments::class);
    $method = $payments->storePaymentMethod($customerId, 'pm_'.Str::random(8), 'visa', '4242');
    $payment = $payments->payDocument($documentId, $method->id);

    return [
        'customerId' => $customerId,
        'subscriptionId' => $subscription->id,
        'documentId' => $documentId,
        'payment' => $payment,
    ];
}

it('(a) a visszakérdezés csak a PSP saját válaszára mozdítja az előfizetést — egy állítólagos payload nem', function () {
    ['versionId' => $versionId] = dl_tenant('alpha-a');
    $fixture = dl_active_paid_subscription($versionId, dl_customer());

    $gateway = new ScriptedGateway(app(NullGateway::class), disputes: true);
    app()->instance(NullGateway::class, $gateway);

    $disputeResultFor = fn (DisputeState $state): DisputeResult => new DisputeResult(
        reference: 'dp_a',
        paymentReference: (string) $fixture['payment']->gatewayReference,
        state: $state,
        amount: Money::of(31_000, $this->huf),
        reason: DisputeReason::ProductNotReceived,
        respondBy: null,
        withdrawnAt: $state->isWithheld() ? Carbon::now() : null,
        reinstatedAt: null,
    );

    // The PSP's FIRST real answer: still under review. Nothing in the webhook
    // payload is ever read by `syncFromProvider` — only this scripted answer
    // is, which is the whole point of the fourth prohibition.
    $gateway->onFindDispute = fn () => $disputeResultFor(DisputeState::UnderReview);
    app(Payments::class)->syncFromProvider('dp_a', GatewayObjectKind::Dispute);
    app(RelayOutbox::class)->handle();

    expect(app(Subscriptions::class)->find($fixture['subscriptionId'])->state)->toBe(SubscriptionState::Active);

    // The PSP's answer changes — a REAL re-query, not a forged payload —  to
    // lost. Only THIS moves the subscription.
    $gateway->onFindDispute = fn () => $disputeResultFor(DisputeState::Lost);
    app(Payments::class)->syncFromProvider('dp_a', GatewayObjectKind::Dispute);
    app(RelayOutbox::class)->handle();

    expect(app(Subscriptions::class)->find($fixture['subscriptionId'])->state)->toBe(SubscriptionState::Unpaid)
        ->and(app(Entitlements::class)->forCustomer($fixture['customerId'])->access)->toBe(EntitlementAccess::ReadOnly);
});

it('(b) egy rögtön elvesztettként érkező vita is mozdítja az előfizetést', function () {
    ['versionId' => $versionId] = dl_tenant('alpha-b');
    $fixture = dl_active_paid_subscription($versionId, dl_customer());

    app(Payments::class)->openDispute(
        $fixture['payment']->id, 'dp_b', DisputeState::Lost, Money::of(31_000, $this->huf)
    );

    app(RelayOutbox::class)->handle();

    expect(app(Subscriptions::class)->find($fixture['subscriptionId'])->state)->toBe(SubscriptionState::Unpaid)
        ->and(app(Entitlements::class)->forCustomer($fixture['customerId'])->access)->toBe(EntitlementAccess::ReadOnly);
});

it('(c) már past_due előfizetésnél egy lépés, egy esemény', function () {
    ['versionId' => $versionId] = dl_tenant('alpha-c');
    $fixture = dl_active_paid_subscription($versionId, dl_customer());

    app(Subscriptions::class)->transition($fixture['subscriptionId'], SubscriptionState::PastDue, 'teszt');

    $before = DB::table('outbox_events')->where('name', 'subscription.changed')->count();

    app(Payments::class)->openDispute(
        $fixture['payment']->id, 'dp_c', DisputeState::Lost, Money::of(31_000, $this->huf)
    );
    app(RelayOutbox::class)->handle();

    expect(app(Subscriptions::class)->find($fixture['subscriptionId'])->state)->toBe(SubscriptionState::Unpaid)
        ->and(DB::table('outbox_events')->where('name', 'subscription.changed')->count())->toBe($before + 1)
        ->and(DB::table('subscription_events')->where('subscription_id', $fixture['subscriptionId'])->where('reason', 'like', 'dispute_lost:%')->count())->toBe(1);
});

it('(d) két különböző, elvesztett vita ugyanazon az előfizetésen nem lép kétszer, és mindkettő visszakövethető', function () {
    ['versionId' => $versionId] = dl_tenant('alpha-d');
    $fixture = dl_active_paid_subscription($versionId, dl_customer());

    $disputeA = app(Payments::class)->openDispute(
        $fixture['payment']->id, 'dp_d_a', DisputeState::NeedsResponse, Money::of(31_000, $this->huf)
    );
    app(Payments::class)->advanceDispute($disputeA->id, DisputeState::Lost);
    app(RelayOutbox::class)->handle();

    expect(app(Subscriptions::class)->find($fixture['subscriptionId'])->state)->toBe(SubscriptionState::Unpaid);

    $afterFirst = DB::table('subscription_events')->where('subscription_id', $fixture['subscriptionId'])->where('reason', 'like', 'dispute_lost:%')->get();

    expect($afterFirst)->toHaveCount(2);
    foreach ($afterFirst as $row) {
        expect((string) $row->reason)->toStartWith("dispute_lost:{$disputeA->id}:");
    }

    // A MÁSODIK, különböző vita ugyanazon a fizetésen (a dispute-modell ezt
    // engedi — lásd `DisputeTest.php`, "a fizetést meghaladó vita RÖGZÜL").
    $disputeB = app(Payments::class)->openDispute(
        $fixture['payment']->id, 'dp_d_b', DisputeState::Lost, Money::of(31_000, $this->huf)
    );
    app(RelayOutbox::class)->handle();

    expect(app(Subscriptions::class)->find($fixture['subscriptionId'])->state)->toBe(SubscriptionState::Unpaid);

    $afterSecond = DB::table('subscription_events')->where('subscription_id', $fixture['subscriptionId'])->where('reason', 'like', 'dispute_lost:%')->get();

    // Nem lépett tovább — nincs hova —, és a megmaradt két sor TOVÁBBRA IS az
    // ELSŐ vitát nevezi meg, nem a másodikat.
    expect($afterSecond)->toHaveCount(2);
    foreach ($afterSecond as $row) {
        expect((string) $row->reason)->toStartWith("dispute_lost:{$disputeA->id}:")
            ->not->toContain((string) $disputeB->id);
    }
});

it('(e1) szüneteltetett előfizetésen a vita vesztése nem lép — nincs út a lépcsőn', function () {
    ['versionId' => $versionId] = dl_tenant('alpha-e1');
    $fixture = dl_active_paid_subscription($versionId, dl_customer());

    app(Subscriptions::class)->transition($fixture['subscriptionId'], SubscriptionState::Paused, 'ügyfél kérte');

    app(Payments::class)->openDispute(
        $fixture['payment']->id, 'dp_e1', DisputeState::Lost, Money::of(31_000, $this->huf)
    );
    app(RelayOutbox::class)->handle();

    expect(app(Subscriptions::class)->find($fixture['subscriptionId'])->state)->toBe(SubscriptionState::Paused)
        ->and(DB::table('subscription_events')->where('subscription_id', $fixture['subscriptionId'])->where('reason', 'like', 'dispute_lost:%')->count())->toBe(0);
});

it('(e2) próbaidős előfizetésen a vita vesztése nem lép', function () {
    ['versionId' => $versionId] = dl_tenant('alpha-e2');
    $customerId = dl_customer();

    $subscription = app(Subscriptions::class)->create($customerId, $versionId, 'HUF', trialDays: 14);

    // Ehhez a próbaidős előfizetéshez tartozó bizonylatot nyersen kötjük be —
    // próbaidőn ÁLLÓ bizonylat a valódi számlázási úton soha nem jön létre
    // (`SubscriptionState::hasDocumentForPeriod()` hamis rá), ez a teszt a
    // LISTENER védekező viselkedését méri, nem a számlázási utat.
    $documentId = dl_fake_billing_document($subscription->id, $customerId);

    Event::dispatch(new OutboxEvent('dispute.lost', [
        'dispute_id' => (string) Str::uuid(),
        'payment_id' => (string) Str::uuid(),
        'customer_id' => $customerId,
        'billing_document_id' => $documentId,
        'amount_minor' => 31_000,
        'currency' => 'HUF',
        'entitlement_decision' => 'revoke',
    ], (string) Str::uuid(), app(TenantContext::class)->id()));

    expect(app(Subscriptions::class)->find($subscription->id)->state)->toBe(SubscriptionState::Trialing)
        ->and(DB::table('subscription_events')->where('subscription_id', $subscription->id)->where('reason', 'like', 'dispute_lost:%')->count())->toBe(0);
});

it('(e3) a seprés által még nem zárt, lejárt próbaidős előfizetésen a listener a JOB-ot bízza meg — a seprés után a job végzi el a lépést', function () {
    // Ez pontosan a PR #102 review által leírt determinisztikus hiba: a
    // `Subscriptions::find()` FELBONTOTT NÉZETE egy lejárt, de még nem
    // söpört próbaidőt `active`-nak mutat (`DatabaseSubscriptions::toRef()`
    // → `withTrialResolved()`), miközben `transition()` a SAJÁT, nyers
    // olvasásával dönt — ami itt még `trialing`. A listener pre-ellenőrzése
    // a FELBONTOTT `active`-ot látja, enged — az átmenet mégis
    // `ForbiddenTransition`-nel bukik a TÁROLT `trialing` miatt.
    //
    // A review harmadik köre (owner feedback, 2026-10-0x): a listener ezt
    // TOVÁBB NEM DOBJA — az a `dispute.lost` kézbesítés TÖBBI figyelőjét
    // (ledger, Entitlements, webhook-kiküldés) tartaná vissza ugyanabban a
    // `RelayOutbox` hívásban. Ehelyett a saját, `ApplyDisputeLost` jobját
    // bízza meg, és az esemény EZEN a körön publikálódik.
    Queue::fake();

    ['versionId' => $versionId] = dl_tenant('alpha-e3');
    $customerId = dl_customer();

    $subscription = app(Subscriptions::class)->create($customerId, $versionId, 'HUF', trialDays: 5);

    // A próbaidő lejárt, de a seprés (`endExpiredTrials()`) még nem futott.
    Carbon::setTestNow(Carbon::now()->addDays(10));

    // A felbontott nézet MÁR `active`-ot mutat — ez maga a csapda, nem a mi
    // kódunk hibája.
    expect(app(Subscriptions::class)->find($subscription->id)->state)->toBe(SubscriptionState::Active)
        ->and(DB::table('subscriptions')->where('id', $subscription->id)->value('state'))->toBe('trialing');

    $documentId = dl_fake_billing_document($subscription->id, $customerId);
    $disputeId = (string) Str::uuid();

    app(Outbox::class)->record(new OutboxEvent('dispute.lost', [
        'dispute_id' => $disputeId,
        'payment_id' => (string) Str::uuid(),
        'customer_id' => $customerId,
        'billing_document_id' => $documentId,
        'amount_minor' => 31_000,
        'currency' => 'HUF',
        'entitlement_decision' => 'revoke',
    ]));

    $tenantId = app(TenantContext::class)->id();

    app(RelayOutbox::class)->handle();

    // AZ ESEMÉNY MOST MÁR PUBLIKÁLÓDIK — ez a lényegi különbség a korábbi
    // (relay-visszaütemezős) változathoz képest: a listener nem dobott.
    expect(DB::table('outbox_events')->where('name', 'dispute.lost')->value('published_at'))->not->toBeNull()
        // A TÁROLT oszlop egyáltalán nem mozdult — a lépést a job végzi majd.
        ->and(DB::table('subscriptions')->where('id', $subscription->id)->value('state'))->toBe('trialing')
        ->and(DB::table('subscription_events')->where('subscription_id', $subscription->id)->where('reason', 'like', 'dispute_lost:%')->count())->toBe(0);

    Queue::assertPushed(ApplyDisputeLost::class, fn (ApplyDisputeLost $job): bool => $job->tenantId === $tenantId
        && $job->disputeId === $disputeId
        && $job->subscriptionId === $subscription->id);

    // A SEPRÉS lefut — a próbaidő most már VALÓDIAN lezárul.
    app(Subscriptions::class)->endExpiredTrials();

    expect(DB::table('subscriptions')->where('id', $subscription->id)->value('state'))->toBe('active');

    // A JOB SAJÁT visszapróbálása fut le — nem a relayé. A `Queue::fake()`
    // csak elfogta az első kiadást; ez szimulálja, hogy a worker a
    // visszaütemezett pillanatban tényleg lefuttatja.
    //
    // A kontextus elfelejtve ELŐTTE (PR #102 review NIT): egy valódi worker
    // sem köt bérlőt a job futása előtt — ez bizonyítja, hogy a job SAJÁT
    // maga köti be, nem a teszt korábbi, még bekötött kontextusán „utazik".
    app(TenantContext::class)->forget();
    app()->call([new ApplyDisputeLost($tenantId, $disputeId, $subscription->id, Mode::Test), 'handle']);

    // A job saját `runFor()`-ja a lefutása után visszaállítja, amit előtte
    // talált — itt: ismét kötetlenre. A következő olvasásokhoz (nyers
    // `DB::table()`, a sorszintű biztonság alá esve) a teszt köti vissza.
    app(TenantContext::class)->bind($tenantId, Mode::Test);

    expect(DB::table('subscriptions')->where('id', $subscription->id)->value('state'))->toBe('unpaid')
        ->and(
            DB::table('subscription_events')
                ->where('subscription_id', $subscription->id)
                ->where('reason', 'like', "dispute_lost:{$disputeId}:%")
                ->count()
        )->toBe(2);
});

/**
 * A billing document naming an existing subscription, built the short way —
 * raw, because a trialing subscription never has one on the real path (see
 * the tests above). Only `subscription_id` and `customer_id` matter to the
 * listener; everything else is filler the schema requires.
 */
function dl_fake_billing_document(string $subscriptionId, string $customerId): string
{
    $id = (string) Str::uuid();
    $now = Carbon::now();

    DB::table('billing_documents')->insert([
        'id' => $id,
        'tenant_id' => app(TenantContext::class)->id(),
        'subscription_id' => $subscriptionId,
        'customer_id' => $customerId,
        'status' => 'paid',
        'currency' => 'HUF',
        'period_start' => $now->copy()->subMonth(),
        'period_end' => $now,
        'subtotal_minor' => 31_000,
        'tax_minor' => 0,
        'total_minor' => 31_000,
        'finalized_at' => $now,
        'created_at' => $now,
        'updated_at' => $now,
    ]);

    return $id;
}

it('(f) ha a listener lépése ütközik, a dispute.lost ELSŐRE publikálódik — a ledger egyszer könyvel, a webhook egyszer megy ki, a job végzi a lépést', function () {
    // A review harmadik köre: `RelayOutbox::drain()` EGY hívásban dönti el
    // minden, erre az eseményre feliratkozott figyelőt
    // (`Dispatcher::dispatch()`), és az ELSŐ dobó figyelőnél megáll — a
    // többi, utána regisztrált figyelő (itt: a ledger a sorrend miatt
    // véletlenül biztonságban volt, de Entitlements és a webhook-kiküldés,
    // akik EZ UTÁN a modul UTÁN indulnak, egyáltalán nem futottak volna le).
    // Ez a teszt méri, hogy a lépés ütközése ezt MÁR NEM teszi meg.
    Queue::fake();
    Http::preventStrayRequests();

    ['versionId' => $versionId] = dl_tenant('alpha-f');
    $fixture = dl_active_paid_subscription($versionId, dl_customer());

    // A címőr készenlétbe helyezve — ez a teszt a lépésről, a ledgerről és a
    // kézbesítés-sorról szól, nem egy DNS-lekérdezésről.
    app()->instance(OutboundAddresses::class, new AllowsAnyOutboundAddress);

    // Egy végpont, ami éppen erre az eseményre iratkozott fel — a fanOut csak
    // sort ír, HTTP-t nem hív (azt a sweep teszi), ezért nincs szükség
    // `Http::fake()`-re a kézbesítés rögzítéséhez.
    app(WebhookEndpoints::class)->register('https://ventstudio.test/hooks', ['dispute.lost']);

    $raced = false;

    DB::beforeExecuting(function (string $query) use (&$raced, $fixture): void {
        if ($raced || ! str_contains($query, 'update "subscriptions"')) {
            return;
        }

        $raced = true;

        // Egy másik írás közben a sort máshova viszi — a listener saját,
        // frissen olvasott `active`-ja innentől elavult, és a feltételes
        // UPDATE nulla sort talál (`ConcurrentStateChange`). Ez az írás a
        // SAJÁT (a `transition()` köré vont) tranzakción belül fut — ugyanaz
        // a kapcsolat —, úgyhogy amikor a feltételes UPDATE emiatt 0 sort
        // talál és a tranzakció visszagördül, EZ az írás is vele gördül
        // vissza: a sor a végén a race ELŐTTI, eredeti `active` értéken áll.
        // Egy valódi versenyben a másik író saját, FÜGGETLEN tranzakciója
        // commitolna — ez a különbség itt nem számít: a lényeg a dobott
        // `ConcurrentStateChange`, nem a race-sor sorsa.
        DB::table('subscriptions')->where('id', $fixture['subscriptionId'])->update(['state' => 'past_due']);
    });

    $tenantId = app(TenantContext::class)->id();

    $dispute = app(Payments::class)->openDispute(
        $fixture['payment']->id, 'dp_f', DisputeState::Lost, Money::of(31_000, $this->huf)
    );

    // A vita saját könyvelése MÁR MEGTÖRTÉNT, a relay előtt.
    expect(DB::table('disputes')->where('id', $dispute->id)->value('state'))->toBe('lost');

    $disputeLostEvent = DB::table('outbox_events')->where('name', 'dispute.lost')->first();

    app(RelayOutbox::class)->handle();

    expect($raced)->toBeTrue()
        // AZ ESEMÉNY ELSŐRE PUBLIKÁLÓDIK — a listener nem dobott, csak a
        // retryable lépést adta át a saját jobjának.
        ->and(DB::table('outbox_events')->where('id', $disputeLostEvent->id)->value('published_at'))->not->toBeNull()
        // A vita könyvelése ettől még áll: lezárt, auditált.
        ->and(DB::table('disputes')->where('id', $dispute->id)->value('state'))->toBe('lost')
        ->and(DB::table('audit_logs')->where('action', 'dispute.opened')->where('resource_id', $dispute->id)->exists())->toBeTrue();

    // A LEDGER pontosan egyszer könyvelt erről az eseményről (1200 D / 1100 C
    // — lásd `tests/Golden/fixtures/07-dispute-lost.json`).
    $entry = DB::table('journal_entries')->where('source_event_id', $disputeLostEvent->id)->first();

    expect($entry)->not->toBeNull()
        ->and(DB::table('journal_entries')->where('source_event_id', $disputeLostEvent->id)->count())->toBe(1)
        ->and(DB::table('journal_lines')->where('journal_entry_id', $entry->id)->count())->toBe(2);

    // Pontosan egy kézbesítési sor a FELIRATKOZOTT végpontnak.
    expect(DB::table('webhook_deliveries')->count())->toBe(1);

    // Az előfizetés a race-sorral EGYÜTT gördült vissza a saját tranzakciójában
    // elszenvedett `ConcurrentStateChange` miatt — a sor a race előtti,
    // eredeti `active` értéken áll, és a lépést a job végzi majd.
    expect(app(Subscriptions::class)->find($fixture['subscriptionId'])->state)->toBe(SubscriptionState::Active);

    Queue::assertPushed(ApplyDisputeLost::class, fn (ApplyDisputeLost $job): bool => $job->tenantId === $tenantId
        && $job->disputeId === $dispute->id
        && $job->subscriptionId === $fixture['subscriptionId']);

    // A JOB SAJÁT (immár nem ütköző) próbálkozása végzi el a teljes
    // `active → past_due → unpaid` lépéssort.
    //
    // A kontextus elfelejtve ELŐTTE (PR #102 review NIT): egy valódi worker
    // sem köt bérlőt a job futása előtt — ez bizonyítja, hogy a job SAJÁT
    // maga köti be, nem a teszt korábbi, még bekötött kontextusán „utazik".
    app(TenantContext::class)->forget();
    app()->call([new ApplyDisputeLost($tenantId, $dispute->id, $fixture['subscriptionId'], Mode::Test), 'handle']);

    // A job saját `runFor()`-ja a lefutása után visszaállítja, amit előtte
    // talált — itt: ismét kötetlenre. A következő olvasásokhoz a teszt köti
    // vissza.
    app(TenantContext::class)->bind($tenantId, Mode::Test);

    expect(app(Subscriptions::class)->find($fixture['subscriptionId'])->state)->toBe(SubscriptionState::Unpaid)
        ->and(
            DB::table('subscription_events')
                ->where('subscription_id', $fixture['subscriptionId'])
                ->where('reason', 'like', "dispute_lost:{$dispute->id}:%")
                ->count()
        )->toBe(2);
});

it('(g) az egyik bérlő vitája nem mozdítja a másik bérlő előfizetését', function () {
    ['tenant' => $tenantA, 'versionId' => $versionA] = dl_tenant('alpha-g');
    $fixtureA = dl_active_paid_subscription($versionA, dl_customer('Alpha Ügyfél Kft.'));

    ['tenant' => $tenantB, 'versionId' => $versionB] = dl_tenant('beta-g');
    $fixtureB = dl_active_paid_subscription($versionB, dl_customer('Beta Ügyfél Kft.'));

    app(TenantContext::class)->bind($tenantA->id, Mode::Test);
    app(Payments::class)->openDispute(
        $fixtureA['payment']->id, 'dp_g', DisputeState::Lost, Money::of(31_000, $this->huf)
    );

    // The relay walks every tenant on its own — neither assertion below binds
    // one by hand, which is the point: tenant B's subscription is read under
    // tenant B's own context, never under whatever the test last bound.
    app(RelayOutbox::class)->handle();

    app(TenantContext::class)->bind($tenantA->id, Mode::Test);
    expect(app(Subscriptions::class)->find($fixtureA['subscriptionId'])->state)->toBe(SubscriptionState::Unpaid);

    app(TenantContext::class)->bind($tenantB->id, Mode::Test);
    expect(app(Subscriptions::class)->find($fixtureB['subscriptionId'])->state)->toBe(SubscriptionState::Active);
});

it('a lemondott előfizetés lemondott marad egy elvesztett vita után — nem éled fel', function () {
    ['versionId' => $versionId] = dl_tenant('alpha-canceled');
    $fixture = dl_active_paid_subscription($versionId, dl_customer());

    app(Subscriptions::class)->cancel($fixture['subscriptionId'], true, 'ügyfél lemondta');

    app(Payments::class)->openDispute(
        $fixture['payment']->id, 'dp_canceled', DisputeState::Lost, Money::of(31_000, $this->huf)
    );
    app(RelayOutbox::class)->handle();

    expect(app(Subscriptions::class)->find($fixture['subscriptionId'])->state)->toBe(SubscriptionState::Canceled)
        ->and(DB::table('subscription_events')->where('subscription_id', $fixture['subscriptionId'])->where('reason', 'like', 'dispute_lost:%')->count())->toBe(0);
});

it('egy előfizetés nélküli (token-rendelés) vita vesztése csak az eseményt adja, mást nem mozdít', function () {
    dl_tenant('alpha-no-sub');
    $customerId = dl_customer('Token Vásárló Kft.');

    $packages = app(TokenPackages::class);
    $package = $packages->publish(
        $packages->create('ventstudio', 'extra-100', '100 extra token', 100, 365, 'standard', Money::of(10_000, $this->huf))->id
    );

    $documentId = (string) Str::uuid();
    app(TokenPackageDocuments::class)->open($documentId, $customerId, $package->id);
    app(BillingDocuments::class)->finalize($documentId);

    $payments = app(Payments::class);
    $method = $payments->storePaymentMethod($customerId, 'pm_token', 'visa', '4242');
    $payment = $payments->payDocument($documentId, $method->id);

    $before = DB::table('outbox_events')->where('name', 'subscription.changed')->count();

    $payments->openDispute(
        $payment->id, 'dp_no_sub', DisputeState::Lost, Money::of(10_000, $this->huf)
    );
    app(RelayOutbox::class)->handle();

    expect(DB::table('outbox_events')->where('name', 'subscription.changed')->count())->toBe($before)
        ->and(DB::table('outbox_events')->where('name', 'dispute.lost')->count())->toBe(1)
        ->and(app(Entitlements::class)->forCustomer($customerId)->access)->toBe(EntitlementAccess::Revoked);
});

it('#105 (c) egy RÉGI periódus bizonylatának vitája nem rontja le a mostani előfizetést', function () {
    // Tulajdonosi döntés (2026-10-15): csak a jelenlegi (vagy épp lezárt)
    // periódus bizonylatának vitája lép; egy hónapokkal korábbi számla
    // chargebackje a ma rendben fizetett előfizetést nem teszi read_only-vá.
    ['versionId' => $versionId] = dl_tenant('alpha-105c');
    $fixture = dl_active_paid_subscription($versionId, dl_customer());

    DB::table('subscriptions')->where('id', $fixture['subscriptionId'])->update([
        'current_period_start' => DB::raw("current_period_start + interval '2 months'"),
        'current_period_end' => DB::raw("current_period_end + interval '2 months'"),
    ]);

    app(Payments::class)->openDispute($fixture['payment']->id, 'dp_105c', DisputeState::Lost, Money::of(31_000, $this->huf));
    app(RelayOutbox::class)->handle();

    expect(app(Subscriptions::class)->find($fixture['subscriptionId'])->state)->toBe(SubscriptionState::Active)
        ->and(DB::table('dunning_dispute_holds')->count())->toBe(0);
});

it('#105 (a) az elvesztett vita miatt unpaid előfizetés a 30. napon megszűnik', function () {
    ['versionId' => $versionId] = dl_tenant('alpha-105a');
    $fixture = dl_active_paid_subscription($versionId, dl_customer());

    app(Payments::class)->openDispute($fixture['payment']->id, 'dp_105a', DisputeState::Lost, Money::of(31_000, $this->huf));
    app(RelayOutbox::class)->handle();

    expect(app(Subscriptions::class)->find($fixture['subscriptionId'])->state)->toBe(SubscriptionState::Unpaid)
        ->and(DB::table('dunning_dispute_holds')->whereNull('ended_at')->count())->toBe(1);

    Carbon::setTestNow(Carbon::now()->addDays(29));
    $this->artisan('ventpay:run-dunning')->assertSuccessful();
    expect(app(Subscriptions::class)->find($fixture['subscriptionId'])->state)->toBe(SubscriptionState::Unpaid);

    Carbon::setTestNow(Carbon::now()->addDays(1));
    $this->artisan('ventpay:run-dunning')->assertSuccessful();

    expect(app(Subscriptions::class)->find($fixture['subscriptionId'])->state)->toBe(SubscriptionState::Canceled)
        ->and(DB::table('dunning_dispute_holds')->value('end_reason'))->toBe('canceled');
});

it('#105 (b) owner/finance indoklással visszaállíthatja — és a 30. napi seprés már nem mond le', function () {
    ['tenant' => $tenant, 'versionId' => $versionId] = dl_tenant('alpha-105b');
    $fixture = dl_active_paid_subscription($versionId, dl_customer());

    app(Payments::class)->openDispute($fixture['payment']->id, 'dp_105b', DisputeState::Lost, Money::of(31_000, $this->huf));
    app(RelayOutbox::class)->handle();

    // Indoklás nélkül nem.
    $this->artisan('ventpay:restore-after-lost-dispute', ['tenant' => $tenant->slug, 'subscription' => $fixture['subscriptionId'], '--mode' => 'test'])
        ->assertFailed();

    $this->artisan('ventpay:restore-after-lost-dispute', [
        'tenant' => $tenant->slug, 'subscription' => $fixture['subscriptionId'], '--mode' => 'test',
        '--reason' => 'A vevő a vitatott összeget átutalással rendezte.',
    ])->assertSuccessful();

    expect(app(Subscriptions::class)->find($fixture['subscriptionId'])->state)->toBe(SubscriptionState::Active)
        ->and(DB::table('dunning_dispute_holds')->value('end_reason'))->toBe('restored')
        ->and(DB::table('audit_logs')->where('action', 'subscription.restored_after_lost_dispute')->count())->toBe(1);

    $changes = json_decode((string) DB::table('audit_logs')->where('action', 'subscription.restored_after_lost_dispute')->value('changes'), true);
    expect($changes)->not->toHaveKey('reason')->and($changes['reason_ref'])->toBeString();

    Carbon::setTestNow(Carbon::now()->addDays(31));
    $this->artisan('ventpay:run-dunning')->assertSuccessful();

    expect(app(Subscriptions::class)->find($fixture['subscriptionId'])->state)->toBe(SubscriptionState::Active);
});

it('#105 a tartás lezárul, ha az előfizetés közben máshogy lépett tovább; ismételt tartás nem duplikál', function () {
    ['versionId' => $versionId] = dl_tenant('alpha-105m');
    $fixture = dl_active_paid_subscription($versionId, dl_customer());

    app(Payments::class)->openDispute($fixture['payment']->id, 'dp_105m', DisputeState::Lost, Money::of(31_000, $this->huf));
    app(RelayOutbox::class)->handle();

    $holds = app(DisputeHolds::class);
    $holds->hold($fixture['subscriptionId'], (string) DB::table('dunning_dispute_holds')->value('dispute_id'), $fixture['documentId']);
    expect(DB::table('dunning_dispute_holds')->count())->toBe(1);

    // A vevő maga mondta le közben.
    app(Subscriptions::class)->transition($fixture['subscriptionId'], SubscriptionState::Canceled, 'vevő');
    $this->artisan('ventpay:run-dunning')->assertSuccessful();

    expect(DB::table('dunning_dispute_holds')->value('end_reason'))->toBe('moved_on');
});

it('#105 tartás nélkül a visszaállítás elutasítva — nem lép, nem auditál', function () {
    ['tenant' => $tenant, 'versionId' => $versionId] = dl_tenant('alpha-105r');
    $fixture = dl_active_paid_subscription($versionId, dl_customer());

    $this->artisan('ventpay:restore-after-lost-dispute', [
        'tenant' => $tenant->slug, 'subscription' => $fixture['subscriptionId'], '--mode' => 'test', '--reason' => 'próba',
    ])->assertFailed();

    expect(DB::table('audit_logs')->where('action', 'subscription.restored_after_lost_dispute')->count())->toBe(0);
});
