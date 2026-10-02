<?php

declare(strict_types=1);

use App\Modules\Billing\Domain\Contracts\BillingDocuments;
use App\Modules\Billing\Domain\Contracts\BillingRun;
use App\Modules\Billing\Domain\Contracts\TokenPackageDocuments;
use App\Modules\Catalog\Domain\Contracts\Catalogue;
use App\Modules\Catalog\Domain\Contracts\TokenPackages;
use App\Modules\Catalog\Domain\Pricing\PricingModel;
use App\Modules\Customers\Domain\Contracts\Customers;
use App\Modules\Entitlements\Domain\Contracts\Entitlements;
use App\Modules\Entitlements\Domain\EntitlementAccess;
use App\Modules\Payments\Domain\Contracts\Payments;
use App\Modules\Payments\Domain\Gateway\DisputeReason;
use App\Modules\Payments\Domain\Payment\DisputeState;
use App\Modules\Platform\Domain\Contracts\TenantContext;
use App\Modules\Platform\Domain\Money\Currency;
use App\Modules\Platform\Domain\Money\Money;
use App\Modules\Platform\Infrastructure\Eloquent\Tenant;
use App\Modules\Subscriptions\Domain\Contracts\Subscriptions;
use App\Modules\Subscriptions\Domain\SubscriptionState;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Concerns\RefreshesSchema;

uses(RefreshesSchema::class);

beforeEach(function () {
    $this->context = app(TenantContext::class);
    $this->tenant = Tenant::create(['slug' => 'alpha', 'name' => 'Alpha Kft.', 'timezone' => 'Europe/Budapest']);
    $this->context->bind($this->tenant->id);

    $this->huf = new Currency('HUF', 0);
    $catalogue = app(Catalogue::class);
    $plan = $catalogue->createPlan('ventstudio', 'pro', 'Pro');
    $version = $catalogue->draftVersion($plan->id);
    $catalogue->addPrice($version->id, $this->huf, 'month', PricingModel::Flat, Money::of(31_000, $this->huf));
    $catalogue->publish($version->id);

    Carbon::setTestNow(Carbon::parse('2026-03-01T00:00:00', 'Europe/Budapest'));

    $this->customerId = untaxed_customer(app(Customers::class)->create('Vitatkozó Kft.')->id);
    $subscription = app(Subscriptions::class)->create($this->customerId, $version->id, 'HUF');
    $this->subscriptionId = $subscription->id;
    app(Subscriptions::class)->transition($subscription->id, SubscriptionState::Active, 'fizetve');

    Carbon::setTestNow(Carbon::parse('2026-04-01T00:05:00', 'Europe/Budapest'));
    app(BillingRun::class)->execute(Carbon::now());

    $documentId = (string) DB::table('billing_documents')->value('id');
    app(BillingDocuments::class)->finalize($documentId);

    $this->payments = app(Payments::class);
    $method = $this->payments->storePaymentMethod($this->customerId, 'pm_teszt', 'visa', '4242');
    $this->payment = $this->payments->payDocument($documentId, $method->id);
});

afterEach(fn () => Carbon::setTestNow());

it('a dispute megnyitása eseményt ad, a válaszhatáridővel együtt', function () {
    $respondBy = Carbon::now()->addDays(7);

    $dispute = $this->payments->openDispute(
        $this->payment->id,
        gatewayReference: 'dp_probe',
        state: DisputeState::NeedsResponse,
        amount: Money::of(31_000, $this->huf),
        reason: DisputeReason::ProductNotReceived,
        respondBy: $respondBy,
    );

    expect($dispute->state)->toBe(DisputeState::NeedsResponse)
        ->and($dispute->state->isWithheld())->toBeTrue();

    /** @var object{payload: string} $event */
    $event = DB::table('outbox_events')->where('name', 'dispute.opened')->first();
    $payload = json_decode($event->payload, true);

    // A határidő a leglényegesebb mező: a válaszra nyitva álló ablak napokban
    // mérhető, és lekésve a vita automatikusan elveszik.
    expect($payload['respond_by'])->not->toBeNull()
        ->and($payload['amount_minor'])->toBe(31_000);
});

it('ugyanaz a dispute kétszer jelentve egy sor', function () {
    // A webhookok ismétlődnek. Két sor ugyanarról a vitáról két bizonyítékot
    // és két könyvelést jelentene.
    $first = $this->payments->openDispute(
        $this->payment->id, 'dp_probe', DisputeState::NeedsResponse, Money::of(31_000, $this->huf)
    );
    $second = $this->payments->openDispute(
        $this->payment->id, 'dp_probe', DisputeState::UnderReview, Money::of(31_000, $this->huf)
    );

    expect($second->id)->toBe($first->id)
        ->and(DB::table('disputes')->count())->toBe(1);
});

it('az elvesztett vita kimondja az entitlement-döntést is', function () {
    // Specifikáció 12.6: a pénz elment, a díj ráfordítás, és a jogosultságról
    // dönteni kell. Az alapértelmezés az azonnali visszavonás — és az esemény
    // KIMONDJA, nem a fogyasztóra bízza, hogy kitalálja.
    $dispute = $this->payments->openDispute(
        $this->payment->id, 'dp_probe', DisputeState::NeedsResponse, Money::of(31_000, $this->huf)
    );

    $this->payments->advanceDispute($dispute->id, DisputeState::UnderReview);
    $lost = $this->payments->advanceDispute($dispute->id, DisputeState::Lost);

    expect($lost->state)->toBe(DisputeState::Lost)
        ->and($lost->resolvedAt)->not->toBeNull();

    /** @var object{payload: string} $event */
    $event = DB::table('outbox_events')->where('name', 'dispute.lost')->first();
    $payload = json_decode($event->payload, true);

    expect($payload['entitlement_decision'])->toBe('revoke')
        ->and($payload['amount_minor'])->toBe(31_000)
        ->and($payload['billing_document_id'])->toBe($this->payment->billingDocumentId);
});

it('a megnyert vita is eseményt ad', function () {
    $dispute = $this->payments->openDispute(
        $this->payment->id, 'dp_probe', DisputeState::NeedsResponse, Money::of(31_000, $this->huf)
    );

    $won = $this->payments->advanceDispute($dispute->id, DisputeState::Won);

    expect($won->state->isWithheld())->toBeFalse()
        ->and(DB::table('outbox_events')->where('name', 'dispute.won')->count())->toBe(1);
});

it('a lezárt vita nem nyílik újra — a sorrenden kívüli webhook elhal', function () {
    // Egy újranyíló vita ÚJ vita, saját hivatkozással és saját bizonyítékkal.
    // Összevonva elveszne, melyik bizonyíték melyikre válaszolt.
    //
    // De NEM kivétellel: a spec 12.5 szerint a fordított sorrendű kézbesítés a
    // normális eset, és egy kivétel itt egy örökké piros, örökké újrapróbáló
    // jobot csinál belőle. A régebbi állapot egyszerűen elhal.
    $dispute = $this->payments->openDispute(
        $this->payment->id, 'dp_probe', DisputeState::NeedsResponse, Money::of(31_000, $this->huf)
    );

    $this->payments->advanceDispute($dispute->id, DisputeState::Lost);

    foreach (DisputeState::cases() as $state) {
        $unchanged = $this->payments->advanceDispute($dispute->id, $state);

        expect($unchanged->state)->toBe(DisputeState::Lost);
    }

    // És a következmény pontosan egyszer hangzott el, nem ötször.
    expect(DB::table('outbox_events')->where('name', 'dispute.lost')->count())->toBe(1);
});

it('a már lezártan érkező vita is kimondja a következményét', function () {
    // A `charge.dispute.closed` webhook lehet az ELSŐ, amit egy vitáról
    // hallunk. Csak `dispute.opened`-et adva a pénz elment, a díj ráfordítás,
    // és az ügyfél megtartja azt, amit visszapereltek — mert senki nem szólt.
    $dispute = $this->payments->openDispute(
        $this->payment->id, 'dp_kesobb', DisputeState::Lost, Money::of(31_000, $this->huf)
    );

    expect($dispute->state)->toBe(DisputeState::Lost)
        ->and($dispute->resolvedAt)->not->toBeNull();

    /** @var object{payload: string} $event */
    $event = DB::table('outbox_events')->where('name', 'dispute.lost')->first();

    expect($event)->not->toBeNull()
        ->and(json_decode($event->payload, true)['entitlement_decision'])->toBe('revoke');
});

it('ugyanaz az állapot kétszer jelentve nem hiba és nem ismétli a következményt', function () {
    $dispute = $this->payments->openDispute(
        $this->payment->id, 'dp_probe', DisputeState::NeedsResponse, Money::of(31_000, $this->huf)
    );

    $this->payments->advanceDispute($dispute->id, DisputeState::Lost);
    $this->payments->advanceDispute($dispute->id, DisputeState::Lost);

    expect(DB::table('outbox_events')->where('name', 'dispute.lost')->count())->toBe(1);
});

it('a figyelmeztetés nem vita — a pénz még nálunk van', function () {
    // Néhány kártyatársaság a formális vita ELŐTT szól. Vitaként kezelve rossz
    // (nem mozdult pénz), figyelmen kívül hagyva elveszik az egyetlen ablak,
    // amiben egy visszatérítés még elkerüli a díjat.
    $dispute = $this->payments->openDispute(
        $this->payment->id, 'dp_probe', DisputeState::WarningNeedsResponse, Money::of(31_000, $this->huf)
    );

    expect($dispute->state->isWithheld())->toBeFalse()
        ->and($dispute->state->isResolved())->toBeFalse();

    // És innen a formális vitába léphet.
    $escalated = $this->payments->advanceDispute($dispute->id, DisputeState::NeedsResponse);

    expect($escalated->state->isWithheld())->toBeTrue();
});

it('minden vita-állapotra kimondott, hogy lezárt-e és nálunk van-e a pénz', function () {
    foreach (DisputeState::cases() as $state) {
        expect($state->isResolved())->toBeBool()
            ->and($state->isWithheld())->toBeBool()
            ->and($state->next())->toBeArray();

        // Lezárt állapotból nincs tovább.
        if ($state->isResolved()) {
            expect($state->next())->toBe([], "{$state->value}: lezárt, mégis van tovább");
        }
    }
});

it('az egyetlen, fizetésnél nagyobb vita is riadót ad — de rögzül', function () {
    // Ez a szám az, amit a ledger ellentételez, és amihez a dispute-díj
    // mérődik. Elutasítani viszont nem lehet: kívülről érkező tény.
    $dispute = $this->payments->openDispute(
        $this->payment->id, 'dp_tul_nagy', DisputeState::NeedsResponse, Money::of(999_999, $this->huf)
    );

    expect($dispute->amount->amountMinor)->toBe(999_999)
        ->and(DB::table('outbox_events')->where('name', 'dispute.exceeds_payment')->count())->toBe(1);
});

it('más devizájú vitát sem fogad el', function () {
    expect(fn () => $this->payments->openDispute(
        $this->payment->id, 'dp_deviza', DisputeState::NeedsResponse,
        Money::of(100, new Currency('EUR', 2))
    ))->toThrow(InvalidArgumentException::class);
});

it('a fizetést meghaladó vita RÖGZÜL, de riadót ad', function () {
    // A vitát nem mi választjuk: egy kártyatársaság közli, mit tett már meg.
    // Elutasítva a webhook-feldolgozó örökké bukik, a válaszadási határidő
    // közben lejár, és a vitát automatikusan elveszítjük. Amit a túllépés ér,
    // az riasztás, nem visszautasítás.
    $first = $this->payments->openDispute(
        $this->payment->id, 'dp_egy', DisputeState::NeedsResponse, Money::of(31_000, $this->huf)
    );

    $this->payments->advanceDispute($first->id, DisputeState::Lost);

    $second = $this->payments->openDispute(
        $this->payment->id, 'dp_ketto', DisputeState::NeedsResponse, Money::of(31_000, $this->huf)
    );

    expect($second->id)->not->toBeEmpty()
        ->and(DB::table('disputes')->count())->toBe(2);

    /** @var object{payload: string} $alarm */
    $alarm = DB::table('outbox_events')->where('name', 'dispute.exceeds_payment')->first();

    expect($alarm)->not->toBeNull();

    $payload = json_decode($alarm->payload, true);

    expect($payload['payment_minor'])->toBe(31_000)
        ->and($payload['already_going_back_minor'])->toBe(31_000)
        ->and($payload['dispute_minor'])->toBe(31_000);
});

it('visszatérítés után nyíló vita is riadót ad', function () {
    // A vevő a visszatérítés ELLENÉRE reklamál — valós eset. A pénz kétszer
    // menne vissza, tehát valakinek oda kell néznie; de a vita akkor is
    // létezik, és határideje van.
    $this->payments->refund($this->payment->id, Money::of(31_000, $this->huf), 'duplicate', 'ticket-1');

    $dispute = $this->payments->openDispute(
        $this->payment->id, 'dp_utana', DisputeState::NeedsResponse, Money::of(31_000, $this->huf)
    );

    expect($dispute->state)->toBe(DisputeState::NeedsResponse)
        ->and(DB::table('outbox_events')->where('name', 'dispute.exceeds_payment')->count())->toBe(1);
});

it('a vita-verseny vesztese ÚJRAÉRTÉKEL, nem dobja el a döntést', function () {
    // A `needs_response`-ból `under_review` ÉS `lost` is érvényes. Ha két
    // worker ugyanabból indul, a vesztes szándéka nem feltétlenül régebbi —
    // és feltétel nélkül visszatérve egy ELVESZTETT vita tűnik el: nincs
    // ledger-ellentételezés, nincs entitlement-döntés, a pénzt viszont
    // elvitte a kártyatársaság.
    $dispute = $this->payments->openDispute(
        $this->payment->id, 'dp_probe', DisputeState::NeedsResponse, Money::of(31_000, $this->huf)
    );

    $raced = false;

    DB::beforeExecuting(function (string $query) use (&$raced, $dispute): void {
        if ($raced || ! str_contains($query, 'update "disputes"')) {
            return;
        }

        $raced = true;

        // Egy másik worker közben `under_review`-ra viszi.
        DB::table('disputes')->where('id', $dispute->id)->update(['state' => 'under_review']);
    });

    $resolved = $this->payments->advanceDispute($dispute->id, DisputeState::Lost);

    expect($raced)->toBeTrue()
        ->and($resolved->state)->toBe(DisputeState::Lost)
        ->and(DB::table('outbox_events')->where('name', 'dispute.lost')->count())->toBe(1);
});

/*
 * A vita-beszúrás verseny-ága ugyanazért nincs tesztelve, amiért a fizetésé és
 * a visszatérítésé (lásd `PaymentFlowTest`): a beszúrás savepointon fut, tehát
 * egy egy szálon beékelt ütköző sor ugyanazzal a savepointtal gördül vissza,
 * amit provokálni akar.
 *
 * A savepoint maga nem kényelmi kérdés: Postgresben egy elbukott utasítás
 * megmérgezi a befoglaló tranzakciót, és az alatta lévő audit- meg outbox-írás
 * „current transaction is aborted"-dal dőlne — a szűkített `catch` eltörné,
 * amit védeni akart. Amit mérni lehet — a `(tenant_id, gateway_reference)`
 * egyediség —, az a `PaymentTablesTest`-ben mérve van.
 */

/*
 * HUMAN-QUEUE #96 (b), tulajdonosi döntés (2026-10-01): elvesztett vitánál a
 * ventPay maga lép — az előfizetés `unpaid`, a jogosultság `read_only`. A meglévő
 * útvonalon keresztül: `Subscriptions::transition()`, ugyanúgy, ahogy a dunning
 * lépcső is teszi (`RunDunning::moveTo()`), így az `entitlement.changed` és a
 * `subscription.changed` a megszokott úton megy ki, nem egy párhuzamos íráson.
 */

it('az elvesztett vita az előfizetést unpaidra, a jogosultságot read_onlyra viszi', function () {
    $dispute = $this->payments->openDispute(
        $this->payment->id, 'dp_lost_sub', DisputeState::NeedsResponse, Money::of(31_000, $this->huf)
    );

    $this->payments->advanceDispute($dispute->id, DisputeState::Lost);

    expect(app(Subscriptions::class)->find($this->subscriptionId)->state)->toBe(SubscriptionState::Unpaid)
        ->and(app(Entitlements::class)->forCustomer($this->customerId)->access)->toBe(EntitlementAccess::ReadOnly)
        // A machine `active → unpaid` direkt átmenetet nem enged — a lépcső
        // `past_due`-n át ér oda, ahogy a dunning is teszi, és mindkét lépés
        // a maga `subscription.changed` eseményét adja.
        ->and(DB::table('outbox_events')->whereRaw("payload->>'to' = ?", ['past_due'])->count())->toBe(1)
        ->and(DB::table('outbox_events')->whereRaw("payload->>'to' = ?", ['unpaid'])->count())->toBe(1)
        ->and(DB::table('subscription_events')->where('subscription_id', $this->subscriptionId)->where('reason', 'like', 'dispute_lost:%')->count())->toBe(2);
});

it('a vita-vesztés következménye újraküldött webhookra sem ismétlődik', function () {
    // Alapzaj: a `beforeEach` maga is ad egy `subscription.changed` eseményt
    // (incomplete → active, a fixture felvetele közben) — ezt kell változatlanul
    // hagynia egy webhook-ismétlésnek.
    $before = DB::table('outbox_events')->where('name', 'subscription.changed')->count();

    $dispute = $this->payments->openDispute(
        $this->payment->id, 'dp_lost_replay', DisputeState::NeedsResponse, Money::of(31_000, $this->huf)
    );

    $this->payments->advanceDispute($dispute->id, DisputeState::Lost);
    // Webhook-ismétlés: ugyanaz a lezárt állapot érkezik meg még egyszer.
    $this->payments->advanceDispute($dispute->id, DisputeState::Lost);

    expect(app(Subscriptions::class)->find($this->subscriptionId)->state)->toBe(SubscriptionState::Unpaid)
        ->and(DB::table('outbox_events')->whereRaw("payload->>'to' = ?", ['unpaid'])->count())->toBe(1)
        // Pontosan két ÚJ esemény (past_due, unpaid) — a második `lost` nem ad többet.
        ->and(DB::table('outbox_events')->where('name', 'subscription.changed')->count())->toBe($before + 2);
});

it('a lezárt vita után érkező "won" nem állítja vissza az előfizetést', function () {
    // A `DisputeState::Lost->next()` üres: a kódból megállapíthatóan egy
    // elveszett vita után érkező `won` csendben elhal (ForbiddenDisputeTransition
    // ága, `isResolved()` igaz oldal) — tehát ez a forgatókönyv a mai kódban
    // nem jut el `announceResolution()`-ig, de a teszt lezárja ezt a tényt.
    $before = DB::table('outbox_events')->where('name', 'subscription.changed')->count();

    $dispute = $this->payments->openDispute(
        $this->payment->id, 'dp_lost_then_won', DisputeState::NeedsResponse, Money::of(31_000, $this->huf)
    );

    $this->payments->advanceDispute($dispute->id, DisputeState::Lost);
    $unchanged = $this->payments->advanceDispute($dispute->id, DisputeState::Won);

    expect($unchanged->state)->toBe(DisputeState::Lost)
        ->and(app(Subscriptions::class)->find($this->subscriptionId)->state)->toBe(SubscriptionState::Unpaid)
        ->and(DB::table('outbox_events')->where('name', 'subscription.changed')->count())->toBe($before + 2)
        ->and(DB::table('outbox_events')->where('name', 'dispute.won')->count())->toBe(0);
});

it('a lemondott előfizetés lemondott marad egy elvesztett vita után — nem éled fel', function () {
    app(Subscriptions::class)->cancel($this->subscriptionId, true, 'ügyfél lemondta');

    $dispute = $this->payments->openDispute(
        $this->payment->id, 'dp_lost_canceled', DisputeState::NeedsResponse, Money::of(31_000, $this->huf)
    );
    $this->payments->advanceDispute($dispute->id, DisputeState::Lost);

    expect(app(Subscriptions::class)->find($this->subscriptionId)->state)->toBe(SubscriptionState::Canceled)
        ->and(DB::table('outbox_events')->whereRaw("payload->>'reason' like ?", ['dispute_lost:%'])->count())->toBe(0);
});

it('egy előfizetés nélküli (token-rendelés) vita vesztése csak az eseményt adja, mást nem mozdít', function () {
    // Spec: ha a vitatott fizetés egyetlen előfizetéshez sem tartozik — egy
    // token-rendelés vagy más egyszeri bizonylat —, a ventPay-nek nincs mit
    // `unpaid`-re vinnie. Az esemény ugyanúgy kimegy, de ezen túl semmi nem
    // mozdul.
    $before = DB::table('outbox_events')->where('name', 'subscription.changed')->count();

    $otherCustomer = untaxed_customer(app(Customers::class)->create('Token Vásárló Kft.')->id);

    $packages = app(TokenPackages::class);
    $package = $packages->publish(
        $packages->create('ventstudio', 'extra-100', '100 extra token', 100, 365, 'standard', Money::of(10_000, $this->huf))->id
    );

    $documentId = (string) Str::uuid();
    app(TokenPackageDocuments::class)->open($documentId, $otherCustomer, $package->id);
    app(BillingDocuments::class)->finalize($documentId);

    $method = $this->payments->storePaymentMethod($otherCustomer, 'pm_token', 'visa', '4242');
    $payment = $this->payments->payDocument($documentId, $method->id);

    $dispute = $this->payments->openDispute(
        $payment->id, 'dp_lost_token', DisputeState::NeedsResponse, Money::of(10_000, $this->huf)
    );
    $this->payments->advanceDispute($dispute->id, DisputeState::Lost);

    expect(DB::table('outbox_events')->where('name', 'subscription.changed')->count())->toBe($before)
        ->and(DB::table('outbox_events')->where('name', 'dispute.lost')->count())->toBe(1)
        // Előfizetés soha nem is volt neki — a jogosultsága továbbra is
        // "nincs", nem a mi lépésünk vitte oda.
        ->and(app(Entitlements::class)->forCustomer($otherCustomer)->access)->toBe(EntitlementAccess::Revoked);
});
