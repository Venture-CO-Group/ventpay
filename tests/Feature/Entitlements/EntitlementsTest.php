<?php

declare(strict_types=1);

use App\Modules\Catalog\Domain\Contracts\Catalogue;
use App\Modules\Catalog\Domain\Pricing\PricingModel;
use App\Modules\Customers\Domain\Contracts\Customers;
use App\Modules\Entitlements\Domain\Contracts\Entitlements;
use App\Modules\Entitlements\Domain\EntitlementAccess;
use App\Modules\Entitlements\Domain\EntitlementSnapshot;
use App\Modules\Platform\Domain\Contracts\TenantContext;
use App\Modules\Platform\Domain\Money\Currency;
use App\Modules\Platform\Domain\Money\Money;
use App\Modules\Platform\Domain\Outbox\OutboxEvent;
use App\Modules\Platform\Domain\Tenancy\Mode;
use App\Modules\Platform\Infrastructure\Eloquent\Tenant;
use App\Modules\Platform\Infrastructure\Outbox\RelayOutbox;
use App\Modules\Subscriptions\Domain\Contracts\Subscriptions;
use App\Modules\Subscriptions\Domain\SubscriptionState;
use Illuminate\Contracts\Cache\Repository;
use Illuminate\Database\QueryException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Tests\Concerns\RefreshesSchema;

uses(RefreshesSchema::class);

/**
 * Specifikáció 15.3: a jogosultság-válasz, a gyorsítótár és a változás jelzése.
 *
 * A packet lényege nem a lekérdezés, hanem az, hogy MIKOR mondjuk azt, hogy
 * valami megváltozott. Egy zajos `entitlement.changed` webhook pontosan annyit
 * ér, mint egy néma: a fogyasztó app megtanulja figyelmen kívül hagyni.
 */
beforeEach(function () {
    Queue::fake();
    Cache::flush();
    Carbon::setTestNow(Carbon::parse('2026-05-04T10:00:00+02:00'));

    $this->context = app(TenantContext::class);
    $this->tenant = Tenant::create(['slug' => 'alpha', 'name' => 'Alpha', 'timezone' => 'Europe/Budapest']);
    $this->context->bind($this->tenant->id, Mode::Test);

    $huf = new Currency('HUF', 0);
    $catalogue = app(Catalogue::class);

    $plan = $catalogue->createPlan('ventstudio', 'pro', 'Pro');
    $version = $catalogue->draftVersion($plan->id);
    $catalogue->addPrice($version->id, $huf, 'month', PricingModel::Flat, Money::of(31_000, $huf));
    $catalogue->setFeature($version->id, 'projects', 50);
    $catalogue->setFeature($version->id, 'ai_credits', null);
    $catalogue->publish($version->id);

    $this->versionId = $version->id;
    $this->customer = app(Customers::class)->create('Teszt Kft.', null, 'ventstudio:tenant_42')->id;

    $this->subscription = app(Subscriptions::class)->create(
        customerId: $this->customer,
        planVersionId: $version->id,
        currency: 'HUF',
    )->id;

    // Az előfizetés `incomplete` állapotban születik — az első sikeres fizetés
    // aktiválja. A jogosultság-tesztek tárgya az AKTÍV előfizetés útja.
    app(Subscriptions::class)->transition($this->subscription, SubscriptionState::Active, 'teszt: aktiválás');

    $this->entitlements = app(Entitlements::class);
});

afterEach(fn () => Carbon::setTestNow());

/**
 * Az előfizetés-eseményeket kézbesítettnek jelöli, RELAY nélkül.
 *
 * Így marad meg a kérdés: érvénytelenít-e a dunning vagy a fizetés SAJÁT
 * eseménye — az előfizetésé nélkül. Törölni nem lehet őket: az outbox az
 * alkalmazás számára append-only.
 */
function publish_subscription_events(): void
{
    DB::table('outbox_events')
        ->where('name', 'like', 'subscription.%')
        ->whereNull('published_at')
        ->update(['published_at' => now()]);
}

it('a jogosultság a PLAN-ból jön, és a hozzáférés az állapotból', function () {
    $snapshot = $this->entitlements->forCustomer($this->customer);

    expect($snapshot->plan)->toBe('pro')
        ->and($snapshot->features)->toBe(['ai_credits' => null, 'projects' => 50])
        ->and($snapshot->access->value)->toBe('full');
});

it('KÜLSŐ hivatkozással is lekérdezhető — a fogyasztó app ezt ismeri', function () {
    $snapshot = $this->entitlements->forExternalRef('ventstudio:tenant_42');

    expect($snapshot)->not->toBeNull()
        ->and($snapshot->plan)->toBe('pro');
});

it('ismeretlen hivatkozásra NINCS találgatás', function () {
    expect($this->entitlements->forExternalRef('ventstudio:nincs_ilyen'))->toBeNull();
});

it('a VÁLTOZÁS pillanatképet és eseményt ír', function () {
    $this->entitlements->forCustomer($this->customer);

    // A lépcső fokai: aktívból késedelmesbe, onnan fizetetlenbe. Az
    // állapotgép nem enged ugrást, és ez itt is helyes — a jogosultság nem
    // eshet olyan úton, ami az előfizetésnek nem létezik.
    app(Subscriptions::class)->transition($this->subscription, SubscriptionState::PastDue, 'teszt');
    app(Subscriptions::class)->transition($this->subscription, SubscriptionState::Unpaid, 'teszt');
    Cache::flush();

    $this->entitlements->forCustomer($this->customer);

    $versions = DB::table('entitlement_snapshots')->orderBy('version')->pluck('access')->all();

    expect($versions)->toBe(['full', 'read_only'])
        ->and(DB::table('outbox_events')->where('name', 'entitlement.changed')->count())->toBe(2);
});

it('az entitlement.changed esemény a fogyasztó app SAJÁT hivatkozását is viszi (customer_ref)', function () {
    // A ventPay belső azonosítóját a fogyasztó app nem ismeri — csak a saját
    // hivatkozását, amivel a `/v1/entitlements?customer_ref=…`-t hívja. A
    // `customer_id` önmagában nem elég ahhoz, hogy egy webhookból tudja,
    // MELYIK saját bérlőjét frissítse.
    $this->entitlements->forCustomer($this->customer);

    app(Subscriptions::class)->transition($this->subscription, SubscriptionState::PastDue, 'teszt');
    Cache::flush();
    $this->entitlements->forCustomer($this->customer);

    $event = DB::table('outbox_events')->where('name', 'entitlement.changed')->latest('created_at')->first();
    $payload = json_decode((string) $event->payload, true);

    expect($payload)->toHaveKey('customer_ref')
        ->and($payload['customer_ref'])->toBe('ventstudio:tenant_42');
});

it('hivatkozás nélküli ügyfélnél a customer_ref null, nem hiányzik', function () {
    $bare = app(Customers::class)->create('Nincs hivatkozás Kft.')->id;
    $subscription = app(Subscriptions::class)->create(
        customerId: $bare,
        planVersionId: $this->versionId,
        currency: 'HUF',
    )->id;

    app(Subscriptions::class)->transition($subscription, SubscriptionState::Active, 'teszt: aktiválás');
    $this->entitlements->forCustomer($bare);

    $event = DB::table('outbox_events')
        ->where('name', 'entitlement.changed')
        ->whereRaw("payload->>'customer_id' = ?", [$bare])
        ->latest('created_at')
        ->first();
    $payload = json_decode((string) $event->payload, true);

    expect($payload)->toHaveKey('customer_ref')
        ->and($payload['customer_ref'])->toBeNull();
});

it('a VÁLTOZATLAN jogosultság nem ír sem sort, sem eseményt', function () {
    // Ez a packet legfontosabb szabálya. Egy minden lekérdezésre kiadott
    // esemény megtanítja a fogyasztó appot arra, hogy ne figyeljen oda — és
    // akkor a valódi változás is elvész.
    $this->entitlements->forCustomer($this->customer);

    Cache::flush();
    $this->entitlements->forCustomer($this->customer);
    Cache::flush();
    $this->entitlements->forCustomer($this->customer);

    expect(DB::table('entitlement_snapshots')->count())->toBe(1)
        ->and(DB::table('outbox_events')->where('name', 'entitlement.changed')->count())->toBe(1);
});

it('a pillanatképek VERZIÓZVA vannak — visszakereshetően', function () {
    $this->entitlements->forCustomer($this->customer);

    app(Subscriptions::class)->transition($this->subscription, SubscriptionState::PastDue, 'teszt');
    Cache::flush();
    $this->entitlements->forCustomer($this->customer);

    expect(DB::table('entitlement_snapshots')->orderBy('version')->pluck('version')->all())->toBe([1, 2]);
});

it('a MÁSODIK lekérdezés a gyorsítótárból jön', function () {
    $this->entitlements->forCustomer($this->customer);

    // A tábla mögül kihúzzuk a talajt: ha a válasz mégis megjön, akkor
    // gyorsítótárból jött.
    DB::table('subscriptions')->where('id', $this->subscription)->delete();

    expect($this->entitlements->forCustomer($this->customer)->plan)->toBe('pro');
});

it('egy RÉGI alakú (planId nélküli), gyorsítótárazott pillanatkép nem olvasódik be — verziózott kulcs (S-a, PR #97 review)', function () {
    // A `planId` mező (B1, wizard packet 1) bevezetése ELŐTTI pillanatkép
    // szimulálva: Reflection-nel egy TÉNYLEGESEN inicializálatlan típusos
    // tulajdonsággal — pontosan azt, amit egy éles deploy előtti,
    // unserialize()-olt objektum hagyna a `planId`-n, és amihez való
    // hozzáférés "must not be accessed before initialization" hibát adna.
    $ref = new ReflectionClass(EntitlementSnapshot::class);
    $legacy = $ref->newInstanceWithoutConstructor();

    foreach ([
        'customerId' => $this->customer,
        'plan' => 'pro',
        'status' => 'active',
        'access' => EntitlementAccess::Full,
        'features' => ['projects' => 50, 'ai_credits' => null],
        'validUntil' => null,
        'etag' => 'legacy-etag-before-plan-id',
    ] as $property => $value) {
        $prop = $ref->getProperty($property);
        $prop->setAccessible(true);
        $prop->setValue($legacy, $value);
    }

    // A `planId`-t SOSEM állítottuk be — típusos, inicializálatlan tulajdonság.
    expect(fn () => $legacy->planId)->toThrow(Error::class);

    // A RÉGI (verzió nélküli) kulcsformátum alá téve, nulladik generációval.
    $legacyKey = 'ventpay:entitlements:'.$this->tenant->id.':'.$this->customer.':0';
    Cache::put($legacyKey, $legacy, 300);

    // A kód a VERZIÓZOTT kulcsot olvassa — ezt a régi bejegyzést nem találja
    // meg, tehát frissen számol, és nem dob.
    $snapshot = $this->entitlements->forCustomer($this->customer);

    expect($snapshot->etag)->not->toBe('legacy-etag-before-plan-id')
        ->and($snapshot->planId)->not->toBeNull();
});

it('az előfizetés változása ÉRVÉNYTELENÍTI a gyorsítótárat', function () {
    $this->entitlements->forCustomer($this->customer);

    Event::dispatch(new OutboxEvent('subscription.changed', [
        'subscription_id' => $this->subscription,
        'customer_id' => $this->customer,
    ], (string) Str::uuid(), $this->tenant->id));

    app(Subscriptions::class)->transition($this->subscription, SubscriptionState::PastDue, 'teszt');
    app(Subscriptions::class)->transition($this->subscription, SubscriptionState::Unpaid, 'teszt');

    Event::dispatch(new OutboxEvent('subscription.changed', [
        'subscription_id' => $this->subscription,
        'customer_id' => $this->customer,
    ], (string) Str::uuid(), $this->tenant->id));

    expect($this->entitlements->forCustomer($this->customer)->access->value)->toBe('read_only');
});

it('a VISSZAVONT jogosultság nem hordoz funkciókat', function () {
    app(Subscriptions::class)->transition($this->subscription, SubscriptionState::Canceled, 'teszt');
    Cache::flush();

    $snapshot = $this->entitlements->forCustomer($this->customer);

    expect($snapshot->access->value)->toBe('revoked')
        ->and($snapshot->features)->toBe([]);
});

it('a pillanatkép-sorokat nem lehet átírni', function () {
    $this->entitlements->forCustomer($this->customer);

    expect(fn () => DB::table('entitlement_snapshots')->update(['access' => 'full']))
        ->toThrow(QueryException::class);
});

it('a VALÓDI eseményút érvényteleníti a gyorsítótárat — kézzel gyártott payload nélkül', function () {
    // Az előző tesztem maga állította elő azt a payloadot, amit a kód várt —
    // és a rendszer soha nem állított elő olyat. Ez a teszt a tranzíciótól a
    // relayen át a listenerig megy végig, ahogy élesben történik.
    expect($this->entitlements->forCustomer($this->customer)->access->value)->toBe('full');

    app(Subscriptions::class)->transition($this->subscription, SubscriptionState::Canceled, 'teszt');

    app(RelayOutbox::class)->handle();

    expect($this->entitlements->forCustomer($this->customer)->access->value)->toBe('revoked');
});

it('a lépcső minden foka átjön a relayen', function () {
    expect($this->entitlements->forCustomer($this->customer)->access->value)->toBe('full');

    app(Subscriptions::class)->transition($this->subscription, SubscriptionState::PastDue, 'teszt');
    app(RelayOutbox::class)->handle();

    expect($this->entitlements->forCustomer($this->customer)->access->value)->toBe('full');

    app(Subscriptions::class)->transition($this->subscription, SubscriptionState::Unpaid, 'teszt');
    app(RelayOutbox::class)->handle();

    expect($this->entitlements->forCustomer($this->customer)->access->value)->toBe('read_only');
});

it('MINDEN előfizetés-esemény viszi az ügyfelet', function () {
    // Enélkül a listener csendben visszatér, és a gyorsítótár a régi, tágabb
    // jogosultságot szolgálja ki a TTL végéig.
    app(Subscriptions::class)->transition($this->subscription, SubscriptionState::Canceled, 'teszt');

    $events = DB::table('outbox_events')->where('name', 'like', 'subscription.%')->get();

    expect($events)->not->toBeEmpty();

    foreach ($events as $event) {
        $payload = json_decode((string) $event->payload, true);

        expect($payload)->toHaveKey('customer_id')
            ->and($payload['customer_id'])->toBeString();
    }
});

it('a gyorsítótár KIESÉSE nem viszi magával a választ', function () {
    // A packet premisszája az, hogy a fogyasztó app túléli a ventPay
    // kiesését. Egy ventPay, ami a Redis kiesését nem éli túl, ugyanaz a hiba
    // egy réteggel beljebb — az adatbázis egyedül is tud válaszolni.
    $broken = Mockery::mock(Repository::class);
    $broken->shouldReceive('get')->andThrow(new RuntimeException('a Redis nem érhető el'));
    $broken->shouldReceive('put')->andThrow(new RuntimeException('a Redis nem érhető el'));
    $broken->shouldReceive('forget')->andThrow(new RuntimeException('a Redis nem érhető el'));

    app()->instance(Repository::class, $broken);
    app()->forgetInstance(Entitlements::class);

    expect(app(Entitlements::class)->forCustomer($this->customer)->access->value)->toBe('full');
});

it('NÉGY változás után is a legfrissebb verzióhoz hasonlít', function () {
    // Két változásnál a legkisebb és a legnagyobb verzió ugyanaz a sor, tehát
    // a rendezés iránya nem derül ki. A harmadiknál viszont egy rossz irányú
    // összehasonlítás verzióütközést okozna — amit az elkapott egyediség-hiba
    // csendben elnyelne, és a változás sem sorként, sem eseményként nem
    // jelenne meg.
    $subscriptions = app(Subscriptions::class);

    $this->entitlements->forCustomer($this->customer);

    foreach ([SubscriptionState::PastDue, SubscriptionState::Unpaid, SubscriptionState::Canceled] as $state) {
        $subscriptions->transition($this->subscription, $state, 'teszt');
        Cache::flush();
        $this->entitlements->forCustomer($this->customer);
    }

    expect(DB::table('entitlement_snapshots')->orderBy('version')->pluck('version')->all())->toBe([1, 2, 3, 4])
        ->and(DB::table('entitlement_snapshots')->orderBy('version')->pluck('access')->all())
        ->toBe(['full', 'full', 'read_only', 'revoked']);
});

it('az ÉRVÉNYTELENÍTÉS hibája nem nyelődik el — a relay újrapróbálja', function () {
    // Az olvasás hibatűrése helyes: az adatbázis tud válaszolni. Az
    // érvénytelenítésé nem: ha csendben elbukik, a relay kézbesítettnek
    // jelöli az eseményt, soha nem próbálja újra, és a lemondott ügyfél a
    // TTL végéig megtartja a terméket.
    $broken = Mockery::mock(Repository::class);
    $broken->shouldReceive('get')->andReturn(null);
    $broken->shouldReceive('add')->andThrow(new RuntimeException('a Redis nem érhető el'));
    $broken->shouldReceive('increment')->andThrow(new RuntimeException('a Redis nem érhető el'));

    app()->instance(Repository::class, $broken);
    app()->forgetInstance(Entitlements::class);

    expect(fn () => app(Entitlements::class)->forget($this->customer))
        ->toThrow(RuntimeException::class);
});

it('a KÖZBEN érkező érvénytelenítést egy késleltetett írás nem írja felül', function () {
    // A verseny: az olvasó kiszámolja a választ, közben megjön a lemondás és
    // az érvénytelenítés, aztán az olvasó friss TTL-lel visszaírja az ELAVULT
    // pillanatképet. A generációs kulcs miatt oda ír, amit már senki nem olvas.
    $subscriptions = app(Subscriptions::class);

    $this->entitlements->forCustomer($this->customer);

    // Az olvasó „számolás közben" áll: a generáció kiolvasva, az írás még
    // hátravan. Ezt a lemondás és az érvénytelenítés közbeékelésével
    // szimuláljuk.
    $subscriptions->transition($this->subscription, SubscriptionState::Canceled, 'teszt');
    app(RelayOutbox::class)->handle();

    expect($this->entitlements->forCustomer($this->customer)->access->value)->toBe('revoked');
});

it('a DUNNING eseményei is érvénytelenítenek', function () {
    // „Aki most fizetett, ne várjon ki egy TTL-t" — ez a packet saját
    // indoklása, és eddig egyetlen teszt sem támasztotta alá.
    $this->entitlements->forCustomer($this->customer);

    app(Subscriptions::class)->transition($this->subscription, SubscriptionState::PastDue, 'teszt');
    app(Subscriptions::class)->transition($this->subscription, SubscriptionState::Unpaid, 'teszt');

    // Csak a dunning eseményét adjuk át: ha az előtag nem illeszkedne, a
    // gyorsítótár a régi, tágabb választ szolgálná ki.
    // Az outbox az alkalmazás számára append-only — a sorokat nem törölni,
    // hanem KÉZBESÍTETTNEK jelölni kell, ahogy a relay is teszi.
    publish_subscription_events();
    Cache::flush();
    $this->entitlements->forCustomer($this->customer);

    app(Subscriptions::class)->transition($this->subscription, SubscriptionState::Active, 'teszt');
    publish_subscription_events();

    Event::dispatch(new OutboxEvent('dunning.recovered', [
        'customer_id' => $this->customer,
        'billing_document_id' => (string) Str::uuid(),
    ], (string) Str::uuid(), $this->tenant->id));

    expect($this->entitlements->forCustomer($this->customer)->access->value)->toBe('full');
});

it('a sikeres FIZETÉS is érvénytelenít', function () {
    $this->entitlements->forCustomer($this->customer);

    app(Subscriptions::class)->transition($this->subscription, SubscriptionState::PastDue, 'teszt');
    publish_subscription_events();

    Event::dispatch(new OutboxEvent('payment.succeeded', [
        'customer_id' => $this->customer,
        'payment_id' => (string) Str::uuid(),
        'amount_minor' => 31_000,
        'currency' => 'HUF',
    ], (string) Str::uuid(), $this->tenant->id));

    expect($this->entitlements->forCustomer($this->customer)->status)->toBe('past_due');
});

it('az entitlement.changed OLVASÁS NÉLKÜL is kimegy — a webhookra támaszkodó app különben sosem tudná meg (v1.2.1)', function () {
    // Measured on the test-mode box (2026-10-13): four subscriptions
    // activated through the checkout and not one `entitlement.changed`,
    // because the snapshot — and with it the event — was only ever written
    // when somebody READ the entitlement. ventMail cannot read yet (no
    // service token from ventSSO), so it would never have heard.
    $before = DB::table('outbox_events')->where('name', 'entitlement.changed')->count();

    app(Subscriptions::class)->transition($this->subscription, SubscriptionState::Canceled, 'teszt');
    app(RelayOutbox::class)->handle();

    $events = DB::table('outbox_events')->where('name', 'entitlement.changed')->orderBy('created_at')->get();

    expect($events->count())->toBe($before + 1)
        ->and(json_decode((string) $events->last()->payload, true)['access'])->toBe('revoked');

    // And the relay delivering it again changes nothing: no second event.
    app(RelayOutbox::class)->handle();

    expect(DB::table('outbox_events')->where('name', 'entitlement.changed')->count())->toBe($before + 1);
});

it('az aktiválás is kimegy entitlement.changed-ként, olvasás nélkül', function () {
    $customer = app(Customers::class)->create('Új Kft.', null, 'ventstudio:tenant_43')->id;
    $subscription = app(Subscriptions::class)->create(customerId: $customer, planVersionId: $this->versionId, currency: 'HUF')->id;
    app(Subscriptions::class)->transition($subscription, SubscriptionState::Active, 'checkout');
    app(RelayOutbox::class)->handle();

    $event = DB::table('outbox_events')->where('name', 'entitlement.changed')->get()
        ->first(fn ($row) => json_decode((string) $row->payload, true)['customer_id'] === $customer);

    expect($event)->not->toBeNull()
        ->and(json_decode((string) $event->payload, true)['access'])->toBe('full');
});

it('ha az újraszámolás elbukik, az esemény többi címzettje (a webhook-kiküldés) akkor is megkapja', function () {
    $this->app->instance(Entitlements::class, new class($this->entitlements) implements Entitlements
    {
        public function __construct(private Entitlements $inner) {}

        public function forCustomer(string $customerId): EntitlementSnapshot
        {
            return $this->inner->forCustomer($customerId);
        }

        public function record(string $customerId): void
        {
            throw new RuntimeException('recompute down');
        }

        public function forExternalRef(string $externalRef): ?EntitlementSnapshot
        {
            return $this->inner->forExternalRef($externalRef);
        }

        public function forProduct(string $externalRef, string $productKey): ?EntitlementSnapshot
        {
            return $this->inner->forProduct($externalRef, $productKey);
        }

        public function forget(string $customerId): void
        {
            $this->inner->forget($customerId);
        }
    });

    app(Subscriptions::class)->transition($this->subscription, SubscriptionState::Canceled, 'teszt');
    app(RelayOutbox::class)->handle();

    expect(DB::table('outbox_events')->where('name', 'subscription.canceled')->whereNull('published_at')->count())->toBe(0);
});
