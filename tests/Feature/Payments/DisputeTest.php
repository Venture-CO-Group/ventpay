<?php

declare(strict_types=1);

use App\Modules\Billing\Domain\Contracts\BillingDocuments;
use App\Modules\Billing\Domain\Contracts\BillingRun;
use App\Modules\Catalog\Domain\Contracts\Catalogue;
use App\Modules\Catalog\Domain\Pricing\PricingModel;
use App\Modules\Customers\Domain\Contracts\Customers;
use App\Modules\Payments\Domain\Contracts\Payments;
use App\Modules\Payments\Domain\Gateway\DisputeReason;
use App\Modules\Payments\Domain\Payment\DisputeState;
use App\Modules\Platform\Domain\Contracts\TenantContext;
use App\Modules\Platform\Domain\Money\Currency;
use App\Modules\Platform\Domain\Money\Money;
use App\Modules\Platform\Domain\Tenancy\Mode;
use App\Modules\Platform\Infrastructure\Eloquent\Tenant;
use App\Modules\Subscriptions\Domain\Contracts\Subscriptions;
use App\Modules\Subscriptions\Domain\SubscriptionState;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Tests\Concerns\RefreshesSchema;

uses(RefreshesSchema::class);

beforeEach(function () {
    $this->context = app(TenantContext::class);
    $this->tenant = Tenant::create(['slug' => 'alpha', 'name' => 'Alpha Kft.', 'timezone' => 'Europe/Budapest']);
    $this->context->bind($this->tenant->id, Mode::Test);

    $this->huf = new Currency('HUF', 0);
    $catalogue = app(Catalogue::class);
    $plan = $catalogue->createPlan('ventstudio', 'pro', 'Pro');
    $version = $catalogue->draftVersion($plan->id);
    $catalogue->addPrice($version->id, $this->huf, 'month', PricingModel::Flat, Money::of(31_000, $this->huf));
    $catalogue->publish($version->id);

    Carbon::setTestNow(Carbon::parse('2026-03-01T00:00:00', 'Europe/Budapest'));

    $customer = untaxed_customer(app(Customers::class)->create('Vitatkozó Kft.')->id);
    $subscription = app(Subscriptions::class)->create($customer, $version->id, 'HUF');
    app(Subscriptions::class)->transition($subscription->id, SubscriptionState::Active, 'fizetve');

    Carbon::setTestNow(Carbon::parse('2026-04-01T00:05:00', 'Europe/Budapest'));
    app(BillingRun::class)->execute(Carbon::now());

    $documentId = (string) DB::table('billing_documents')->value('id');
    app(BillingDocuments::class)->finalize($documentId);

    $this->payments = app(Payments::class);
    $method = $this->payments->storePaymentMethod($customer, 'pm_teszt', 'visa', '4242');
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
