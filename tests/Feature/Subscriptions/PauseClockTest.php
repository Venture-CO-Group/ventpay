<?php

declare(strict_types=1);

use App\Modules\Billing\Domain\Contracts\BillingRun;
use App\Modules\Billing\Domain\Contracts\ProrationPlanner;
use App\Modules\Catalog\Domain\Contracts\Catalogue;
use App\Modules\Catalog\Domain\Pricing\PricingModel;
use App\Modules\Customers\Domain\Contracts\Customers;
use App\Modules\Platform\Domain\Contracts\TenantContext;
use App\Modules\Platform\Domain\Money\Currency;
use App\Modules\Platform\Domain\Money\Money;
use App\Modules\Platform\Domain\Tenancy\Mode;
use App\Modules\Platform\Infrastructure\Eloquent\Tenant;
use App\Modules\Subscriptions\Domain\ChangeReason;
use App\Modules\Subscriptions\Domain\ConcurrentStateChange;
use App\Modules\Subscriptions\Domain\Contracts\Subscriptions;
use App\Modules\Subscriptions\Domain\ForbiddenTransition;
use App\Modules\Subscriptions\Domain\SubscriptionPaused;
use App\Modules\Subscriptions\Domain\SubscriptionState;
use App\Modules\Subscriptions\Domain\SubscriptionStateMachine;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Tests\Concerns\RefreshesSchema;

uses(RefreshesSchema::class);

/**
 * Tulajdonosi döntés (2026-09-13): a szüneteltetés MEGÁLLÍTJA a periódus
 * óráját. A vevő teljes hónapot fizet és teljes hónapnyi szolgáltatást kap.
 *
 * Ez kerüli meg azt, ami a kérdést eddig megoldhatatlanná tette: nem kell
 * tudni, mely napokat szolgáltuk le, mert minden nap, amit kifizettek, meg is
 * kapják. Nincs szüneteltetés-arányosítás.
 */
beforeEach(function () {
    $this->context = app(TenantContext::class);
    $this->subscriptions = app(Subscriptions::class);
    $this->run = app(BillingRun::class);

    $this->tenant = Tenant::create(['slug' => 'alpha', 'name' => 'Alpha Kft.', 'timezone' => 'Europe/Budapest']);
    $this->context->bind($this->tenant->id, Mode::Test);

    $huf = new Currency('HUF', 0);
    $catalogue = app(Catalogue::class);
    $plan = $catalogue->createPlan('ventstudio', 'pro', 'Pro');
    $version = $catalogue->draftVersion($plan->id);
    $catalogue->addPrice($version->id, $huf, 'month', PricingModel::Flat, Money::of(31_000, $huf));
    $catalogue->publish($version->id);
    $this->version = $version->id;

    Carbon::setTestNow(Carbon::parse('2026-03-01T00:00:00', 'Europe/Budapest'));

    $this->customerId = app(Customers::class)->create('Szünetelő Kft.')->id;
    $this->subscription = $this->subscriptions->create($this->customerId, $this->version, 'HUF');
    $this->subscriptions->transition($this->subscription->id, SubscriptionState::Active, 'fizetve');
});

afterEach(fn () => Carbon::setTestNow());

it('a szüneteltetés napjaival meghosszabbodik a periódus', function () {
    // Tíz nap szünet a hónap közepén: a fordulónap tíz nappal kitolódik, és a
    // vevő ugyanannyi szolgáltatást kap, amennyit kifizet.
    $before = $this->subscriptions->find($this->subscription->id);

    Carbon::setTestNow(Carbon::parse('2026-03-10T00:00:00', 'Europe/Budapest'));
    $this->subscriptions->transition($this->subscription->id, SubscriptionState::Paused, 'szünet');

    Carbon::setTestNow(Carbon::parse('2026-03-20T00:00:00', 'Europe/Budapest'));
    $resumed = $this->subscriptions->transition($this->subscription->id, SubscriptionState::Active, 'vissza');

    expect($resumed->currentPeriodEnd->equalTo($before->currentPeriodEnd->copy()->addDays(10)))->toBeTrue()
        // A periódus KEZDETE nem mozdul: azok a napok le lettek szolgálva.
        ->and($resumed->currentPeriodStart->equalTo($before->currentPeriodStart))->toBeTrue();
});

it('a meghosszabbított periódust a maga idejében, teljes áron számlázzuk', function () {
    Carbon::setTestNow(Carbon::parse('2026-03-10T00:00:00', 'Europe/Budapest'));
    $this->subscriptions->transition($this->subscription->id, SubscriptionState::Paused, 'szünet');

    Carbon::setTestNow(Carbon::parse('2026-03-20T00:00:00', 'Europe/Budapest'));
    $this->subscriptions->transition($this->subscription->id, SubscriptionState::Active, 'vissza');

    // Az eredeti fordulónapon még nem: a periódus tíz nappal tovább tart.
    Carbon::setTestNow(Carbon::parse('2026-04-01T00:05:00', 'Europe/Budapest'));
    expect($this->run->execute(Carbon::now()))->toBe(0);

    // A meghosszabbított határon viszont igen, teljes áron.
    Carbon::setTestNow(Carbon::parse('2026-04-11T00:05:00', 'Europe/Budapest'));
    expect($this->run->execute(Carbon::now()))->toBe(1);

    expect((int) DB::table('billing_documents')
        ->where('subscription_id', $this->subscription->id)
        ->sum('total_minor'))->toBe(31_000);
});

it('a hónap végén szüneteltetőnek nem lesz ingyen hónapja', function () {
    // A régi szabály szerint aki a fordulónapon szünetelt, arra a hónapra
    // semmit nem fizetett — havonta ismételhetően. Most a periódus egyszerűen
    // tovább tart, és amikor véget ér, kifizeti.
    Carbon::setTestNow(Carbon::parse('2026-03-31T00:00:00', 'Europe/Budapest'));
    $this->subscriptions->transition($this->subscription->id, SubscriptionState::Paused, 'szünet a hónap végén');

    Carbon::setTestNow(Carbon::parse('2026-04-05T00:00:00', 'Europe/Budapest'));
    $this->subscriptions->transition($this->subscription->id, SubscriptionState::Active, 'vissza');

    Carbon::setTestNow(Carbon::parse('2026-04-06T00:05:00', 'Europe/Budapest'));
    expect($this->run->execute(Carbon::now()))->toBe(1);

    expect((int) DB::table('billing_documents')
        ->where('subscription_id', $this->subscription->id)
        ->sum('total_minor'))->toBe(31_000);
});

it('a szüneteltetés alatt a futás nem számláz, de a hónap nem vész el', function () {
    Carbon::setTestNow(Carbon::parse('2026-03-10T00:00:00', 'Europe/Budapest'));
    $this->subscriptions->transition($this->subscription->id, SubscriptionState::Paused, 'szünet');

    // Hónapokig szünetel: a futás minden hónapban nemet mond.
    foreach (['2026-04-01', '2026-05-01', '2026-06-01'] as $moment) {
        Carbon::setTestNow(Carbon::parse("{$moment}T00:05:00", 'Europe/Budapest'));
        expect($this->run->execute(Carbon::now()))->toBe(0);
    }

    expect(DB::table('billing_documents')->count())->toBe(0);

    // Visszatéréskor a periódus a szünet hosszával tolódik, és a leszolgált
    // márciusi napok nem vesznek el.
    Carbon::setTestNow(Carbon::parse('2026-06-10T00:00:00', 'Europe/Budapest'));
    $resumed = $this->subscriptions->transition($this->subscription->id, SubscriptionState::Active, 'vissza');

    expect($resumed->currentPeriodStart->equalTo(Carbon::parse('2026-03-01T00:00:00', 'Europe/Budapest')))
        ->toBeTrue()
        // Március 10-től június 10-ig 92 nap: április 1 + 92 nap = július 2.
        ->and($resumed->currentPeriodEnd->equalTo(Carbon::parse('2026-07-02T00:00:00', 'Europe/Budapest')))
        ->toBeTrue();
});

it('a próbaidő alatt szüneteltetett előfizetés próbaidőbe tér vissza, nem aktívba', function () {
    // A hívó nem dönthet arról, amit a szünet már rögzített. „Aktív" itt azt
    // állítaná, hogy elindult egy fizetős periódus, miközben még ingyenes
    // napokkal tartozunk — és a `subscriptions_billable_period_after_trial`
    // kényszer ezt a sort vissza is utasítja.
    Carbon::setTestNow(Carbon::parse('2026-04-01T00:00:00', 'Europe/Budapest'));

    $trial = $this->subscriptions->create($this->customerId, $this->version, 'HUF', trialDays: 14);

    Carbon::setTestNow(Carbon::parse('2026-04-05T00:00:00', 'Europe/Budapest'));
    $this->subscriptions->transition($trial->id, SubscriptionState::Paused, 'szünet');

    Carbon::setTestNow(Carbon::parse('2026-04-10T00:00:00', 'Europe/Budapest'));

    expect(fn () => $this->subscriptions->transition($trial->id, SubscriptionState::Active, 'vissza'))
        ->toThrow(ForbiddenTransition::class);

    // És az elutasítás előtt semmit nem írt: a szünet változatlan.
    /** @var object{state: string, paused_at: ?string} $row */
    $row = DB::table('subscriptions')->where('id', $trial->id)->first();

    expect($row->state)->toBe('paused')
        ->and($row->paused_at)->not->toBeNull();

    $resumed = $this->subscriptions->transition($trial->id, SubscriptionState::Trialing, 'vissza');

    expect($resumed->state)->toBe(SubscriptionState::Trialing)
        ->and($resumed->trialEnd?->copy()->setTimezone('Europe/Budapest')->toDateTimeString())
        // Öt nap szünet: az öt hátralévő ingyenes nap megmarad.
        ->toBe('2026-04-20 00:00:00');
});

it('a szünetből lemondani lehet, és az nem hagy hátra szünetet', function () {
    // A lemondás az egyetlen kivétel a „oda térj vissza, ahonnan jöttél" alól:
    // a vevő nem a szolgáltatáshoz tér vissza, hanem elmegy. A szünet nyomát
    // ugyanabban az írásban töröljük — ha ott maradna, a kényszer utasítaná el
    // a sort, és a szüneteltető vevő soha nem tudna lemondani.
    Carbon::setTestNow(Carbon::parse('2026-03-10T00:00:00', 'Europe/Budapest'));
    $this->subscriptions->transition($this->subscription->id, SubscriptionState::Paused, 'szünet');

    Carbon::setTestNow(Carbon::parse('2026-03-20T00:00:00', 'Europe/Budapest'));
    $canceled = $this->subscriptions->cancel($this->subscription->id, immediately: true, reason: 'nem kell tovább');

    expect($canceled->state)->toBe(SubscriptionState::Canceled);

    /** @var object{paused_at: ?string, paused_from: ?string} $row */
    $row = DB::table('subscriptions')->where('id', $this->subscription->id)->first();

    expect($row->paused_at)->toBeNull()
        ->and($row->paused_from)->toBeNull();
});

it('a kitolást a KÖVETKEZŐ fordulónap sem veszi vissza', function () {
    // A periódus vége és a horgony együtt mozdul. Csak a véget tolni annyi,
    // mint a szünetet a következő hónapban teljes áras rövid hónapként
    // visszavenni: 04-11 → 05-01 húsz napért 31 000 Ft, tehát két hónap alatt
    // 62 000 Ft ötvenegy leszolgált napért — pontosan annyi, amennyit a régi
    // szabály szerint fizetett volna.
    Carbon::setTestNow(Carbon::parse('2026-03-10T00:00:00', 'Europe/Budapest'));
    $this->subscriptions->transition($this->subscription->id, SubscriptionState::Paused, 'szünet');

    Carbon::setTestNow(Carbon::parse('2026-03-20T00:00:00', 'Europe/Budapest'));
    $this->subscriptions->transition($this->subscription->id, SubscriptionState::Active, 'vissza');

    Carbon::setTestNow(Carbon::parse('2026-04-11T00:05:00', 'Europe/Budapest'));
    expect($this->run->execute(Carbon::now()))->toBe(1);

    // A következő periódus teljes hónap, nem húsz nap.
    $rolled = $this->subscriptions->find($this->subscription->id);

    expect($rolled->currentPeriodStart->copy()->setTimezone('Europe/Budapest')->toDateTimeString())
        ->toBe('2026-04-11 00:00:00')
        ->and($rolled->currentPeriodEnd->copy()->setTimezone('Europe/Budapest')->toDateTimeString())
        ->toBe('2026-05-11 00:00:00');

    // És fél év múlva is a 11-e a fordulónap, nem az 1-je.
    foreach (['2026-05-11', '2026-06-11', '2026-07-11'] as $boundary) {
        Carbon::setTestNow(Carbon::parse("{$boundary}T00:05:00", 'Europe/Budapest'));
        expect($this->run->execute(Carbon::now()))->toBe(1);
    }

    // Négy periódus, négy teljes havi díj — se több, se kevesebb.
    expect((int) DB::table('billing_documents')
        ->where('subscription_id', $this->subscription->id)
        ->sum('total_minor'))->toBe(4 * 31_000);
});

it('az éjfélen átnyúló, perces szünet nem ér egy napot', function () {
    // Naptári napokban mérve két perc kiesés egy egész napot ért volna, és a
    // szüneteltetés gyakoriságát semmi nem korlátozza: minden éjjel egy perc,
    // és a fordulónap soha nem érkezik meg. Ezért a szünet hossza a TÉNYLEGES
    // eltelt idő egész napokra lefelé kerekítve — a maradék a szolgáltató
    // javára esik, mert ez az egyetlen irány, amit nem lehet termelni.
    foreach (['2026-03-10', '2026-03-11', '2026-03-12'] as $day) {
        Carbon::setTestNow(Carbon::parse("{$day}T23:59:00", 'Europe/Budapest'));
        $this->subscriptions->transition($this->subscription->id, SubscriptionState::Paused, 'éjféli szünet');

        Carbon::setTestNow(Carbon::parse($day, 'Europe/Budapest')->addDay()->setTime(0, 1));
        $this->subscriptions->transition($this->subscription->id, SubscriptionState::Active, 'vissza');
    }

    expect($this->subscriptions->find($this->subscription->id)
        ->currentPeriodEnd->copy()->setTimezone('Europe/Budapest')->toDateTimeString())
        ->toBe('2026-04-01 00:00:00');

    Carbon::setTestNow(Carbon::parse('2026-04-01T00:05:00', 'Europe/Budapest'));
    expect($this->run->execute(Carbon::now()))->toBe(1);
});

it('a majdnem kétnapos szünet egy napot ér — a maradék nem számít', function () {
    // Az egész napokra lefelé kerekítés kimondva, összeggel nem mérhető
    // méretben: a szünet napjai a TÉNYLEGESEN eltelt időből jönnek.
    Carbon::setTestNow(Carbon::parse('2026-03-10T00:01:00', 'Europe/Budapest'));
    $this->subscriptions->transition($this->subscription->id, SubscriptionState::Paused, 'szünet');

    // 1 nap 23 óra 58 perc → egy nap, nem kettő.
    Carbon::setTestNow(Carbon::parse('2026-03-11T23:59:00', 'Europe/Budapest'));
    $this->subscriptions->transition($this->subscription->id, SubscriptionState::Active, 'vissza');

    expect($this->subscriptions->find($this->subscription->id)
        ->currentPeriodEnd->copy()->setTimezone('Europe/Budapest')->toDateTimeString())
        ->toBe('2026-04-02 00:00:00');
});

it('visszafelé járó óra nem rövidíti a periódust', function () {
    // Két worker órája eltérhet, a tenant zónája megváltozhat a szünet alatt:
    // a `paused_at` a visszatérés pillanatánál KÉSŐBB is állhat. Negatív
    // „eltelt idő" a periódust rövidítené — szélsőséges esetben a kezdete alá,
    // ami nyers 500-at adna a rendezettségi kényszeren.
    Carbon::setTestNow(Carbon::parse('2026-03-10T12:00:00', 'Europe/Budapest'));
    $this->subscriptions->transition($this->subscription->id, SubscriptionState::Paused, 'szünet');

    // Az elsiető worker órája szerint a szünet két nappal később kezdődött.
    DB::table('subscriptions')->where('id', $this->subscription->id)->update([
        'paused_at' => Carbon::parse('2026-03-12T12:00:00', 'Europe/Budapest'),
    ]);

    Carbon::setTestNow(Carbon::parse('2026-03-11T12:00:00', 'Europe/Budapest'));
    $resumed = $this->subscriptions->transition($this->subscription->id, SubscriptionState::Active, 'vissza');

    expect($resumed->currentPeriodEnd->copy()->setTimezone('Europe/Budapest')->toDateTimeString())
        ->toBe('2026-04-01 00:00:00');
});

it('a lejárt, de még fel nem takarított próbaidő szüneteltetése nem számláz vissza hónapokat', function () {
    // A próbaidő-seprés óránként fut, tehát van egy óra, amikor a `trial_end`
    // már elmúlt, de az előfizetés még `trialing`. Ha a szünet ebben az
    // ablakban indul, a régi `trial_end`-ről újrahorgonyzott periódus a szünet
    // minden hónapját visszamenőleg kiszámlázta.
    Carbon::setTestNow(Carbon::parse('2026-04-01T00:00:00', 'Europe/Budapest'));
    $trial = $this->subscriptions->create($this->customerId, $this->version, 'HUF', trialDays: 14);

    Carbon::setTestNow(Carbon::parse('2026-04-15T00:30:00', 'Europe/Budapest'));
    $this->subscriptions->transition($trial->id, SubscriptionState::Paused, 'szünet');

    // A próbaidő lejárt, tehát nem próbaidőből szünetel, hanem aktívból.
    expect(DB::table('subscriptions')->where('id', $trial->id)->value('paused_from'))->toBe('active');

    Carbon::setTestNow(Carbon::parse('2026-10-15T00:30:00', 'Europe/Budapest'));
    $this->subscriptions->transition($trial->id, SubscriptionState::Active, 'vissza');

    // A szünet hónapjaira egyetlen bizonylat sem születik. (A futás a tenant
    // másik előfizetését is viszi, ezért a bizonylatot számoljuk, nem a futás
    // méretét.)
    foreach (['2026-05-16', '2026-07-16', '2026-10-16'] as $day) {
        Carbon::setTestNow(Carbon::parse("{$day}T00:05:00", 'Europe/Budapest'));
        $this->run->execute(Carbon::now());
    }

    expect(DB::table('billing_documents')->where('subscription_id', $trial->id)->count())->toBe(0);
});

it('a periódusvégi lemondás mellett is vissza lehet térni a szünetből', function () {
    // A lemondás a periódus határára szól, és a határ a szünettel mozdul. A
    // visszatérés elutasítása azt jelentette volna, hogy aki felmondott és
    // szüneteltet, az a szolgáltatásához többé nem fér hozzá — miközben a
    // hónapját kifizette.
    $this->subscriptions->cancel($this->subscription->id, immediately: false, reason: 'felmondás');

    Carbon::setTestNow(Carbon::parse('2026-03-10T00:00:00', 'Europe/Budapest'));
    $this->subscriptions->transition($this->subscription->id, SubscriptionState::Paused, 'szünet');

    Carbon::setTestNow(Carbon::parse('2026-03-20T00:00:00', 'Europe/Budapest'));
    $resumed = $this->subscriptions->transition($this->subscription->id, SubscriptionState::Active, 'vissza');

    expect($resumed->state)->toBe(SubscriptionState::Active)
        ->and($resumed->currentPeriodEnd->copy()->setTimezone('Europe/Budapest')->toDateTimeString())
        ->toBe('2026-04-11 00:00:00');

    // Az eredeti határon még nem jár le a felmondás.
    Carbon::setTestNow(Carbon::parse('2026-04-01T00:05:00', 'Europe/Budapest'));
    expect($this->subscriptions->endDueCancellations())->toBe(0);

    // A kitolt határon viszont igen, és a hónap ki is számlázódik.
    Carbon::setTestNow(Carbon::parse('2026-04-11T00:05:00', 'Europe/Budapest'));
    expect($this->run->execute(Carbon::now()))->toBe(1);
    expect($this->subscriptions->endDueCancellations())->toBe(1);

    expect((int) DB::table('billing_documents')
        ->where('subscription_id', $this->subscription->id)
        ->sum('total_minor'))->toBe(31_000);
});

it('szünet alatt nem jár le a periódusvégi lemondás', function () {
    // A megállított óra az egész előfizetésre vonatkozik. A be nem fagyasztott
    // határon lemondani annyi, mint a kifizetett napokat elvenni.
    $this->subscriptions->cancel($this->subscription->id, immediately: false, reason: 'felmondás');

    Carbon::setTestNow(Carbon::parse('2026-03-10T00:00:00', 'Europe/Budapest'));
    $this->subscriptions->transition($this->subscription->id, SubscriptionState::Paused, 'szünet');

    Carbon::setTestNow(Carbon::parse('2026-04-01T00:05:00', 'Europe/Budapest'));

    expect($this->subscriptions->endDueCancellations())->toBe(0)
        ->and($this->subscriptions->find($this->subscription->id)->state)->toBe(SubscriptionState::Paused);
});

it('a szünet alatt esedékessé váló ütemezett váltást a szünet is elhalasztja', function () {
    // Az ütemezett váltás a periódus határára szól, és a határ a szünettel
    // mozdul. Szünet alatt alkalmazni azt jelentette, hogy a vevő egy olyan
    // terven áll, amit nem használ, a fázis pedig `prorates = false` lesz —
    // tehát a különbözetet soha senki nem számolja ki.
    $expensive = app(Catalogue::class);
    $plan = $expensive->createPlan('ventstudio', 'enterprise', 'Enterprise');
    $version = $expensive->draftVersion($plan->id);
    $expensive->addPrice($version->id, new Currency('HUF', 0), 'month', PricingModel::Flat, Money::of(62_000, new Currency('HUF', 0)));
    $expensive->publish($version->id);

    Carbon::setTestNow(Carbon::parse('2026-03-05T00:00:00', 'Europe/Budapest'));
    $this->subscriptions->scheduleChange($this->subscription->id, $version->id);

    Carbon::setTestNow(Carbon::parse('2026-03-10T00:00:00', 'Europe/Budapest'));
    $this->subscriptions->transition($this->subscription->id, SubscriptionState::Paused, 'szünet');

    // Az eredeti határon a seprés nem alkalmazza: az óra áll.
    Carbon::setTestNow(Carbon::parse('2026-04-01T00:05:00', 'Europe/Budapest'));
    expect($this->subscriptions->applyDueSchedules())->toBe(0);

    Carbon::setTestNow(Carbon::parse('2026-03-10T00:00:00', 'Europe/Budapest')->addDays(10));
    $this->subscriptions->transition($this->subscription->id, SubscriptionState::Active, 'vissza');

    // A váltás a kitolt határra került.
    expect(Carbon::parse((string) DB::table('subscription_schedules')
        ->where('subscription_id', $this->subscription->id)
        ->value('effective_at'))->setTimezone('Europe/Budapest')->toDateTimeString())
        ->toBe('2026-04-11 00:00:00');

    Carbon::setTestNow(Carbon::parse('2026-04-11T00:05:00', 'Europe/Budapest'));
    expect($this->run->execute(Carbon::now()))->toBe(1);
    expect($this->subscriptions->applyDueSchedules())->toBe(1);

    // A lezárt hónap a RÉGI áron, a következő az újon — nem egy hetven napos,
    // 31 000-es hónap.
    expect((int) DB::table('billing_documents')
        ->where('subscription_id', $this->subscription->id)
        ->sum('total_minor'))->toBe(31_000);

    Carbon::setTestNow(Carbon::parse('2026-05-11T00:05:00', 'Europe/Budapest'));
    expect($this->run->execute(Carbon::now()))->toBe(1);

    expect((int) DB::table('billing_documents')
        ->where('subscription_id', $this->subscription->id)
        ->sum('total_minor'))->toBe(31_000 + 62_000);
});

it('a szünetből lemondó vevő a szünet ELŐTTI leszolgált napjait kifizeti', function () {
    // A megállított óra nem tünteti el a már leszolgált napokat. Aki 03-10-én
    // szüneteltet és 03-31-én lemond, tíz napot kapott — azt ki kell
    // számlázni. Bizonylat nélkül hagyni havonta ismételhető ingyen hónap.
    Carbon::setTestNow(Carbon::parse('2026-03-11T00:00:00', 'Europe/Budapest'));
    $this->subscriptions->transition($this->subscription->id, SubscriptionState::Paused, 'szünet');

    Carbon::setTestNow(Carbon::parse('2026-03-31T00:00:00', 'Europe/Budapest'));
    $this->subscriptions->cancel($this->subscription->id, immediately: true, reason: 'elmegyek');

    Carbon::setTestNow(Carbon::parse('2026-04-01T00:05:00', 'Europe/Budapest'));
    expect($this->run->execute(Carbon::now()))->toBe(1);

    // Tíz leszolgált nap a harmincegyből: 31 000 × 10 / 31 = 10 000.
    expect((int) DB::table('billing_documents')
        ->where('subscription_id', $this->subscription->id)
        ->sum('total_minor'))->toBe(10_000);

    // És a következő futás már nem veszi fel újra.
    Carbon::setTestNow(Carbon::parse('2026-05-01T00:05:00', 'Europe/Budapest'));
    expect($this->run->execute(Carbon::now()))->toBe(0);
});

it('a hónapokig szünetelő előfizetést a futás nem teszi minden órában sorba', function () {
    // A futásnapló `subscription_id`-vel kulcsozott személyes adat, és egy
    // szünetelő előfizetés óránként egy sort hagyna benne, a végtelenségig.
    Carbon::setTestNow(Carbon::parse('2026-03-10T00:00:00', 'Europe/Budapest'));
    $this->subscriptions->transition($this->subscription->id, SubscriptionState::Paused, 'szünet');

    foreach (['2026-04-01', '2026-04-02', '2026-04-03'] as $day) {
        Carbon::setTestNow(Carbon::parse("{$day}T00:05:00", 'Europe/Budapest'));
        $this->run->execute(Carbon::now());
    }

    expect(DB::table('billing_run_items')
        ->where('subscription_id', $this->subscription->id)
        ->count())->toBe(0);
});

it('a visszatérés auditsora megmondja, hány nappal tolódott a határ', function () {
    // „Miért 11-e a fordulónapom" fél év múlva is megválaszolható kell legyen,
    // és a `paused_at` ugyanabban az írásban törlődik.
    Carbon::setTestNow(Carbon::parse('2026-03-10T00:00:00', 'Europe/Budapest'));
    $this->subscriptions->transition($this->subscription->id, SubscriptionState::Paused, 'szünet');

    Carbon::setTestNow(Carbon::parse('2026-03-20T00:00:00', 'Europe/Budapest'));
    $this->subscriptions->transition($this->subscription->id, SubscriptionState::Active, 'vissza');

    /** @var object{changes: string} $audit */
    $audit = DB::table('audit_logs')
        ->where('resource_id', $this->subscription->id)
        ->where('action', 'subscription.resumed')
        ->first();

    expect($audit)->not->toBeNull();

    $changes = json_decode($audit->changes, true);

    expect($changes['paused_days'])->toBe(10)
        ->and($changes['resumed_to'])->toBe('active');
});

it('a döntés és az írás közé csúszó periódusgörgetés nem íródik felül némán', function () {
    // A visszatérés a kitolt határt egy zár nélküli olvasásból számolja. Ha
    // közben a futás továbbgördíti a periódust, a `régi_vég + szünet` érték a
    // friss periódusra íródna: teljes havi díj egy végig szüneteltetett
    // ablakra, nulla hosszúságú periódus esetén pedig nyers 500.
    Carbon::setTestNow(Carbon::parse('2026-04-05T00:00:00', 'Europe/Budapest'));
    $this->subscriptions->transition($this->subscription->id, SubscriptionState::Paused, 'szünet a lejárat után');

    Carbon::setTestNow(Carbon::parse('2026-04-10T00:00:00', 'Europe/Budapest'));

    $raced = false;

    DB::beforeExecuting(function (string $query) use (&$raced): void {
        if ($raced || ! str_contains($query, 'update "subscriptions"')) {
            return;
        }

        $raced = true;

        DB::table('subscriptions')->where('id', $this->subscription->id)->update([
            'current_period_start' => Carbon::parse('2026-04-01T00:00:00', 'Europe/Budapest'),
            'current_period_end' => Carbon::parse('2026-05-01T00:00:00', 'Europe/Budapest'),
        ]);
    });

    expect(fn () => $this->subscriptions->transition($this->subscription->id, SubscriptionState::Active, 'vissza'))
        ->toThrow(ConcurrentStateChange::class);

    expect($raced)->toBeTrue();
});

it('a paused_from szótára és az állapotgép nem térhet el', function () {
    // Ha a gép megenged egy új úton szünetet, de a CHECK nem ismeri az
    // állapotot, az előfizetés a szünetből soha nem tud visszatérni — minden
    // visszatérési út a `paused_from`-hoz méri magát.
    $machine = new SubscriptionStateMachine;

    $canPause = array_values(array_map(
        fn (SubscriptionState $state): string => $state->value,
        array_filter(
            SubscriptionState::cases(),
            fn (SubscriptionState $state): bool => $state !== SubscriptionState::Paused
                && $machine->allows($state, SubscriptionState::Paused),
        ),
    ));

    // Nem a kényszer szövegét olvassuk — a Postgres `ANY (ARRAY[…::varchar])`
    // alakban is renderelheti —, hanem megkérdezzük: melyik állapotot fogadja
    // el, és melyiket nem.
    $accepted = array_values(array_map(
        fn (SubscriptionState $state): string => $state->value,
        array_filter(
            SubscriptionState::cases(),
            fn (SubscriptionState $state): bool => accepts_paused_from($state->value),
        ),
    ));

    sort($canPause);
    sort($accepted);

    expect($accepted)->toBe($canPause);
});

it('egy hónapos szünet után a következő periódus egy hónap, nem kettő', function () {
    // A horgonyt napokkal tolni annyi, mint azt hinni, hogy a hónapok
    // egyformák. Ha a horgony és a periódusvég hónapnapja szétválik, a
    // `PeriodCalculator` a horgony napjából méri a következő határt: 30 napos
    // szünet után 60 napos periódus egy havi díjért.
    Carbon::setTestNow(Carbon::parse('2026-03-02T00:00:00', 'Europe/Budapest'));
    $this->subscriptions->transition($this->subscription->id, SubscriptionState::Paused, 'szünet');

    Carbon::setTestNow(Carbon::parse('2026-04-01T00:00:00', 'Europe/Budapest'));
    $resumed = $this->subscriptions->transition($this->subscription->id, SubscriptionState::Active, 'vissza');

    expect($resumed->currentPeriodEnd->copy()->setTimezone('Europe/Budapest')->toDateTimeString())
        ->toBe('2026-05-01 00:00:00');

    Carbon::setTestNow(Carbon::parse('2026-05-01T00:05:00', 'Europe/Budapest'));
    expect($this->run->execute(Carbon::now()))->toBe(1);

    $rolled = $this->subscriptions->find($this->subscription->id);

    expect($rolled->currentPeriodStart->copy()->setTimezone('Europe/Budapest')->toDateTimeString())
        ->toBe('2026-05-01 00:00:00')
        ->and($rolled->currentPeriodEnd->copy()->setTimezone('Europe/Budapest')->toDateTimeString())
        ->toBe('2026-06-01 00:00:00');
});

it('hónap végi fordulónapnál sem lesz egynapos periódus teljes havi díjért', function () {
    // A 31-ei horgony a szünet pillanatában úgyis elveszett: a határ lelökte
    // róla. Ami utána számít, az hogy a következő periódus egy hónap legyen.
    Carbon::setTestNow(Carbon::parse('2026-05-31T00:00:00', 'Europe/Budapest'));
    $late = $this->subscriptions->create($this->customerId, $this->version, 'HUF');
    $this->subscriptions->transition($late->id, SubscriptionState::Active, 'fizetve');

    Carbon::setTestNow(Carbon::parse('2026-06-01T00:00:00', 'Europe/Budapest'));
    $this->subscriptions->transition($late->id, SubscriptionState::Paused, 'szünet');

    // Huszonöt nap, hogy az új határ NE essen vissza véletlenül a 31-ére:
    // különben a teszt akkor is átmenne, ha a horgony a régi napon maradt.
    Carbon::setTestNow(Carbon::parse('2026-06-26T00:00:00', 'Europe/Budapest'));
    $resumed = $this->subscriptions->transition($late->id, SubscriptionState::Active, 'vissza');

    // 06-30 + 25 nap = 07-25.
    expect($resumed->currentPeriodEnd->copy()->setTimezone('Europe/Budapest')->toDateTimeString())
        ->toBe('2026-07-25 00:00:00');

    Carbon::setTestNow(Carbon::parse('2026-07-25T00:05:00', 'Europe/Budapest'));
    $this->run->execute(Carbon::now());

    $rolled = $this->subscriptions->find($late->id);

    // Egy hónap a 25-étől, nem egy nap a 31-éig.
    expect($rolled->currentPeriodEnd->copy()->setTimezone('Europe/Budapest')->toDateTimeString())
        ->toBe('2026-08-25 00:00:00');

    // Egy hónap szolgálat, egy havi díj — nem egy nap teljes áron.
    expect((int) DB::table('billing_documents')->where('subscription_id', $late->id)->sum('total_minor'))
        ->toBe(31_000);
});

it('a visszatérés EGY olvasásból dönt, és azt mondja újra a feltételes írás', function () {
    // A védelem csak akkor fedi a valódi ablakot, ha a döntés és a WHERE
    // ugyanabból az olvasásból származik. Amíg az írás újraolvasta a sort, a
    // feltétel a szűkebb rést őrizte, és a döntés és az újraolvasás közé
    // csúszó görgetésre `régi_vég + szünet` íródott a friss periódusra: öt
    // napos periódus teljes havi díjért, és véglegesen elmozdult horgony.
    Carbon::setTestNow(Carbon::parse('2026-04-05T00:00:00', 'Europe/Budapest'));
    $this->subscriptions->transition($this->subscription->id, SubscriptionState::Paused, 'szünet a lejárat után');

    Carbon::setTestNow(Carbon::parse('2026-04-10T00:00:00', 'Europe/Budapest'));

    $reads = 0;
    $written = false;

    DB::beforeExecuting(function (string $query) use (&$reads, &$written): void {
        // Az írás UTÁNI olvasás a friss állapot visszaadása, az rendben van.
        if (str_contains($query, 'update "subscriptions"')) {
            $written = true;
        }

        if (! $written && str_contains($query, 'select * from "subscriptions" where "id" =')) {
            $reads++;
        }
    });

    $this->subscriptions->transition($this->subscription->id, SubscriptionState::Active, 'vissza');

    expect($reads)->toBe(1);
});

it('a szünetből lemondott előfizetést a futás egyszer veszi fel, nem minden órában', function () {
    // A rövidített ablak a bizonylaté, nem a számlázási frontieré. Ha a
    // frontier a szünet pillanatán marad, a kiválasztás feltétele soha nem
    // fordul hamisra, és a `billing_run_items` óránként nő — egy LEMONDOTT
    // vevő azonosítójával, ami a törlési útra váró személyes adat.
    Carbon::setTestNow(Carbon::parse('2026-03-11T00:00:00', 'Europe/Budapest'));
    $this->subscriptions->transition($this->subscription->id, SubscriptionState::Paused, 'szünet');

    Carbon::setTestNow(Carbon::parse('2026-03-31T00:00:00', 'Europe/Budapest'));
    $this->subscriptions->cancel($this->subscription->id, immediately: true, reason: 'elmegyek');

    foreach (['2026-04-01', '2026-04-02', '2026-04-03', '2026-04-04'] as $day) {
        Carbon::setTestNow(Carbon::parse("{$day}T00:05:00", 'Europe/Budapest'));
        $this->run->execute(Carbon::now());
    }

    expect(DB::table('billing_run_items')
        ->where('subscription_id', $this->subscription->id)
        ->count())->toBe(1);

    expect((int) DB::table('billing_documents')
        ->where('subscription_id', $this->subscription->id)
        ->sum('total_minor'))->toBe(10_000);
});

it('a határ UTÁN szüneteltető felmondása lejár, nem ragad bent örökre', function () {
    // A két seprés ugyanarról a sorról ellentéteset mondott: a futás szerint a
    // határ megérkezett és számlázandó, a lemondás-seprés szerint nem. A vevő
    // felmondott, kifizette a hónapot, és nem tudott elmenni — se `ended_at`,
    // se `subscription.canceled` esemény, se törlési út.
    $this->subscriptions->cancel($this->subscription->id, immediately: false, reason: 'felmondás');

    Carbon::setTestNow(Carbon::parse('2026-04-01T00:10:00', 'Europe/Budapest'));
    $this->subscriptions->transition($this->subscription->id, SubscriptionState::Paused, 'szünet a határ után');

    Carbon::setTestNow(Carbon::parse('2026-04-01T01:00:00', 'Europe/Budapest'));
    expect($this->run->execute(Carbon::now()))->toBe(1);
    expect($this->subscriptions->endDueCancellations())->toBe(1);

    $ended = $this->subscriptions->find($this->subscription->id);

    expect($ended->state)->toBe(SubscriptionState::Canceled)
        ->and($ended->endedAt)->not->toBeNull();

    expect((int) DB::table('billing_documents')
        ->where('subscription_id', $this->subscription->id)
        ->sum('total_minor'))->toBe(31_000);
});

it('a kerekítés maradéka nem vész el a következő szünetnél', function () {
    // Egy szünetre legfeljebb egy nap a veszteség — de a szüneteltetés
    // gyakoriságát semmi nem korlátozza. Harminc darab 1 nap 23:59-es szünet
    // hatvan nap távollét, és napokban mérve csak harmincat adna vissza. A
    // maradék másodpercek átvitele ezt pontossá teszi, és nem termelhető:
    // legfeljebb annyit ad vissza, amennyit a vevő tényleg elvesztett.
    $day = Carbon::parse('2026-03-02T00:00:00', 'Europe/Budapest');

    for ($i = 0; $i < 4; $i++) {
        Carbon::setTestNow($day->copy());
        $this->subscriptions->transition($this->subscription->id, SubscriptionState::Paused, 'szünet');

        $day = $day->copy()->addDays(1)->addHours(23)->addMinutes(59);
        Carbon::setTestNow($day->copy());
        $this->subscriptions->transition($this->subscription->id, SubscriptionState::Active, 'vissza');

        $day = $day->copy()->addMinute();
    }

    // Négyszer 1 nap 23 óra 59 perc ≈ 7 nap 23 óra 56 perc távollét → hét nap.
    expect($this->subscriptions->find($this->subscription->id)
        ->currentPeriodEnd->copy()->setTimezone('Europe/Budapest')->toDateTimeString())
        ->toBe('2026-04-08 00:00:00');
});

/**
 * Whether the database accepts this value in `paused_from`.
 *
 * Asked of the database rather than read out of the constraint's rendered
 * text: Postgres is free to print `in (…)` as `ANY (ARRAY[…::varchar])`, and a
 * test that parses the rendering breaks on a formatting change while missing a
 * real one.
 */
function accepts_paused_from(string $value): bool
{
    try {
        DB::transaction(function () use ($value): void {
            DB::table('subscriptions')
                ->where('id', test()->subscription->id)
                ->update(['paused_from' => $value, 'paused_at' => now(), 'state' => 'paused']);

            throw new DomainException('rollback');
        });

        return true;
    } catch (DomainException) {
        return true;
    } catch (Throwable) {
        return false;
    }
}

it('a szünet hosszát egyszer olvassuk az óráról, nem kétszer', function () {
    // A határt és az ütemezést külön `now()`-ból számolva egy közéjük eső
    // éjfél szétviszi a kettőt: a határ N nappal, a váltás N+1 nappal tolódik,
    // tehát a váltás a határ UTÁN, periódus közben válik esedékessé — ott már
    // arányosítva, olyan pillanatban, amit a vevőnek nem így ígértek.
    $catalogue = app(Catalogue::class);
    $plan = $catalogue->createPlan('ventstudio', 'enterprise', 'Enterprise');
    $version = $catalogue->draftVersion($plan->id);
    $catalogue->addPrice(
        $version->id, new Currency('HUF', 0), 'month', PricingModel::Flat, Money::of(62_000, new Currency('HUF', 0))
    );
    $catalogue->publish($version->id);

    $this->subscriptions->scheduleChange($this->subscription->id, $version->id);

    Carbon::setTestNow(Carbon::parse('2026-03-10T00:00:00', 'Europe/Budapest'));
    $this->subscriptions->transition($this->subscription->id, SubscriptionState::Paused, 'szünet');

    // Tíz nap és 23 óra 59 perc távollét — tíz nap, a maradék átvitelre kerül.
    Carbon::setTestNow(Carbon::parse('2026-03-20T23:59:00', 'Europe/Budapest'));

    $moved = false;

    DB::beforeExecuting(function (string $query) use (&$moved): void {
        if ($moved || ! str_contains($query, 'update "subscriptions"')) {
            return;
        }

        $moved = true;
        // Az írás közben átlépjük az éjfelet.
        Carbon::setTestNow(Carbon::parse('2026-03-21T00:01:00', 'Europe/Budapest'));
    });

    $resumed = $this->subscriptions->transition($this->subscription->id, SubscriptionState::Active, 'vissza');

    expect($moved)->toBeTrue()
        ->and($resumed->currentPeriodEnd->copy()->setTimezone('Europe/Budapest')->toDateTimeString())
        ->toBe('2026-04-11 00:00:00');

    // Az ütemezés ugyanazzal a tíz nappal mozdult, nem tizeneggyel.
    expect(Carbon::parse((string) DB::table('subscription_schedules')
        ->where('subscription_id', $this->subscription->id)
        ->value('effective_at'))->setTimezone('Europe/Budapest')->toDateTimeString())
        ->toBe('2026-04-11 00:00:00');
});

it('a nulla napos szünet nem rontja el a hónap végi fordulónapot', function () {
    // A maradék-átvitel miatt az egy napnál rövidebb szünet `away = 0`: a
    // határ nem mozdul. A horgonyt mégis a határra állítva a 31-ei fordulónapú
    // vevő fordulónapja véglegesen a 28-ára kerül — havonta három nap
    // kifizetett szolgáltatás, és soha nem tér vissza.
    Carbon::setTestNow(Carbon::parse('2026-01-31T00:00:00', 'Europe/Budapest'));
    $late = $this->subscriptions->create($this->customerId, $this->version, 'HUF');
    $this->subscriptions->transition($late->id, SubscriptionState::Active, 'fizetve');

    Carbon::setTestNow(Carbon::parse('2026-02-10T10:00:00', 'Europe/Budapest'));
    $this->subscriptions->transition($late->id, SubscriptionState::Paused, 'két óra');

    Carbon::setTestNow(Carbon::parse('2026-02-10T12:00:00', 'Europe/Budapest'));
    $resumed = $this->subscriptions->transition($late->id, SubscriptionState::Active, 'vissza');

    expect($resumed->currentPeriodEnd->copy()->setTimezone('Europe/Budapest')->toDateTimeString())
        ->toBe('2026-02-28 00:00:00');

    Carbon::setTestNow(Carbon::parse('2026-02-28T00:05:00', 'Europe/Budapest'));
    $this->run->execute(Carbon::now());

    // Vissza a 31-ére, nem beragadva a 28-ára.
    expect($this->subscriptions->find($late->id)
        ->currentPeriodEnd->copy()->setTimezone('Europe/Budapest')->toDateTimeString())
        ->toBe('2026-03-31 00:00:00');

    Carbon::setTestNow(Carbon::parse('2026-03-31T00:05:00', 'Europe/Budapest'));
    $this->run->execute(Carbon::now());

    expect($this->subscriptions->find($late->id)
        ->currentPeriodEnd->copy()->setTimezone('Europe/Budapest')->toDateTimeString())
        ->toBe('2026-04-30 00:00:00');
});

it('a határ UTÁN szüneteltető ütemezett váltása a friss periódus ELEJÉN nyílik', function () {
    // Ha a periódus a szünet alatt legördült, az ütemezés a friss periódus
    // KEZDETÉRE mutat — és utólagos számlázás lévén az még nincs kiszámlázva.
    // Ott alkalmazva a teljes friss periódus az új terven fut, arányosítási sor
    // nélkül: pontosan az, amiben a vevő megállapodott. A következő határra
    // tolva a váltás egy TELJES periódust csúszik, és fordulónaponként egy nap
    // szünettel örökre tolható.
    $catalogue = app(Catalogue::class);
    $plan = $catalogue->createPlan('ventstudio', 'enterprise', 'Enterprise');
    $version = $catalogue->draftVersion($plan->id);
    $catalogue->addPrice(
        $version->id, new Currency('HUF', 0), 'month', PricingModel::Flat, Money::of(62_000, new Currency('HUF', 0))
    );
    $catalogue->publish($version->id);

    $this->subscriptions->scheduleChange($this->subscription->id, $version->id);

    // Szünet öt perccel a fordulónap UTÁN: a futás még leszámlázza és görgeti.
    Carbon::setTestNow(Carbon::parse('2026-04-01T00:05:00', 'Europe/Budapest'));
    $this->subscriptions->transition($this->subscription->id, SubscriptionState::Paused, 'szünet a határ után');

    Carbon::setTestNow(Carbon::parse('2026-04-01T00:10:00', 'Europe/Budapest'));
    expect($this->run->execute(Carbon::now()))->toBe(1);

    Carbon::setTestNow(Carbon::parse('2026-04-11T00:10:00', 'Europe/Budapest'));
    $resumed = $this->subscriptions->transition($this->subscription->id, SubscriptionState::Active, 'vissza');

    // Az ütemezés a friss periódus kezdetén áll, nem egy periódussal később.
    expect(Carbon::parse((string) DB::table('subscription_schedules')
        ->where('subscription_id', $this->subscription->id)
        ->value('effective_at'))->setTimezone('Europe/Budapest')->toDateTimeString())
        ->toBe($resumed->currentPeriodStart->copy()->setTimezone('Europe/Budapest')->toDateTimeString());

    // A visszatérés utáni első seprés alkalmazza: a szünet-kizárás megszűnt.
    expect($this->subscriptions->applyDueSchedules())->toBe(1);

    Carbon::setTestNow($resumed->currentPeriodEnd->copy()->addMinutes(5));
    expect($this->run->execute(Carbon::now()))->toBe(1);

    // A teljes ablak a DRÁGA terven, arányosítási sor nélkül.
    $second = DB::table('billing_documents')
        ->where('subscription_id', $this->subscription->id)
        ->orderByDesc('period_start')
        ->first();

    expect((int) $second->total_minor)->toBe(62_000)
        ->and(DB::table('billing_document_lines')->where('billing_document_id', $second->id)->count())->toBe(1);
});

it('a fordulónaponkénti egynapos szünet nem tolja el örökre az ütemezett váltást', function () {
    // Ugyanaz az alak, mint a korábbi „percenként a fordulónap után szünetelve
    // ingyen hónap": ha az ütemezés minden körben egy periódust csúszik, a
    // váltás soha nem történik meg, és a különbözet örökre elvész.
    $catalogue = app(Catalogue::class);
    $plan = $catalogue->createPlan('ventstudio', 'enterprise', 'Enterprise');
    $version = $catalogue->draftVersion($plan->id);
    $catalogue->addPrice(
        $version->id, new Currency('HUF', 0), 'month', PricingModel::Flat, Money::of(62_000, new Currency('HUF', 0))
    );
    $catalogue->publish($version->id);

    $this->subscriptions->scheduleChange($this->subscription->id, $version->id);

    $boundary = Carbon::parse('2026-04-01T00:00:00', 'Europe/Budapest');

    Carbon::setTestNow($boundary->copy()->addMinutes(5));
    $this->subscriptions->transition($this->subscription->id, SubscriptionState::Paused, 'szünet');

    Carbon::setTestNow($boundary->copy()->addMinutes(10));
    $this->run->execute(Carbon::now());

    Carbon::setTestNow($boundary->copy()->addDay()->addMinutes(5));
    $this->subscriptions->transition($this->subscription->id, SubscriptionState::Active, 'vissza');

    // Egy seprés, és a váltás megtörtént — nem csúszik tovább.
    expect($this->subscriptions->applyDueSchedules())->toBe(1);

    expect(DB::table('subscription_schedules')
        ->where('subscription_id', $this->subscription->id)
        ->whereNull('applied_at')
        ->count())->toBe(0);
});

it('a lefokozás sem csúszik egy periódust — az túlszámlázás volna', function () {
    // A drágáról olcsóra váltás ugyanezen az úton a VEVŐ kárára fordul: egy
    // véglegesített bizonylat a régi, magasabb áron, amit már csak sztornóval
    // lehet javítani.
    $catalogue = app(Catalogue::class);
    $plan = $catalogue->createPlan('ventstudio', 'starter', 'Starter');
    $version = $catalogue->draftVersion($plan->id);
    $catalogue->addPrice(
        $version->id, new Currency('HUF', 0), 'month', PricingModel::Flat, Money::of(9_000, new Currency('HUF', 0))
    );
    $catalogue->publish($version->id);

    $this->subscriptions->scheduleChange($this->subscription->id, $version->id);

    Carbon::setTestNow(Carbon::parse('2026-04-01T00:05:00', 'Europe/Budapest'));
    $this->subscriptions->transition($this->subscription->id, SubscriptionState::Paused, 'szünet');

    Carbon::setTestNow(Carbon::parse('2026-04-01T00:10:00', 'Europe/Budapest'));
    $this->run->execute(Carbon::now());

    Carbon::setTestNow(Carbon::parse('2026-04-11T00:10:00', 'Europe/Budapest'));
    $resumed = $this->subscriptions->transition($this->subscription->id, SubscriptionState::Active, 'vissza');

    expect($this->subscriptions->applyDueSchedules())->toBe(1);

    Carbon::setTestNow($resumed->currentPeriodEnd->copy()->addMinutes(5));
    $this->run->execute(Carbon::now());

    expect((int) DB::table('billing_documents')
        ->where('subscription_id', $this->subscription->id)
        ->orderByDesc('period_start')
        ->value('total_minor'))->toBe(9_000);
});

it('a nulla napos szünet is hagy auditnyomot a felhalmozott maradékról', function () {
    // A maradék később egy egész napnyi periódust vásárol. „Miért mozdult a
    // fordulónapom egy nappal" hat hónap múlva nem válaszolható meg az
    // események visszajátszásával.
    Carbon::setTestNow(Carbon::parse('2026-03-10T10:00:00', 'Europe/Budapest'));
    $this->subscriptions->transition($this->subscription->id, SubscriptionState::Paused, 'két óra');

    Carbon::setTestNow(Carbon::parse('2026-03-10T12:00:00', 'Europe/Budapest'));
    $this->subscriptions->transition($this->subscription->id, SubscriptionState::Active, 'vissza');

    /** @var object{changes: string} $audit */
    $audit = DB::table('audit_logs')
        ->where('resource_id', $this->subscription->id)
        ->where('action', 'subscription.resumed')
        ->first();

    expect($audit)->not->toBeNull();

    $changes = json_decode($audit->changes, true);

    expect($changes['paused_days'])->toBe(0)
        ->and($changes['pause_remainder_seconds'])->toBe(7_200);
});

it('az elavult szünetre hozott döntés nulla nap esetén sem íródik felül némán', function () {
    // A védelem a periódusoszlopokhoz volt kötve, nulla napnál viszont azok nem
    // mozdulnak — és a friss szünet plusz a felhalmozott maradék (max. egy
    // napnyi periódus-hosszabbítás) némán eltűnt.
    Carbon::setTestNow(Carbon::parse('2026-03-10T10:00:00', 'Europe/Budapest'));
    $this->subscriptions->transition($this->subscription->id, SubscriptionState::Paused, 'két óra');

    Carbon::setTestNow(Carbon::parse('2026-03-10T12:00:00', 'Europe/Budapest'));

    $raced = false;

    DB::beforeExecuting(function (string $query) use (&$raced): void {
        if ($raced || ! str_contains($query, 'update "subscriptions"')) {
            return;
        }

        $raced = true;

        // Közben visszatért és újra szünetel — friss `paused_at`, más maradék.
        DB::table('subscriptions')->where('id', $this->subscription->id)->update([
            'paused_at' => Carbon::parse('2026-03-10T11:30:00', 'Europe/Budapest'),
            'pause_remainder_seconds' => 80_000,
        ]);
    });

    expect(fn () => $this->subscriptions->transition($this->subscription->id, SubscriptionState::Active, 'vissza'))
        ->toThrow(ConcurrentStateChange::class);

    // A beékelt írás a visszagördülő tranzakcióval együtt tűnik el; ami
    // számít, hogy az elavult döntés NEM íródott a sorra.
    expect($raced)->toBeTrue()
        ->and(DB::table('subscriptions')->where('id', $this->subscription->id)->value('state'))
        ->toBe('paused');
});

it('a semmit nem szolgált szünetelő sem kerül minden órában sorba', function () {
    // A frontiert három helyen írjuk; ha csak az egyik kapja a periódus végét,
    // a másik kettő ugyanúgy örökre sorban tartja a sort.
    Carbon::setTestNow(Carbon::parse('2026-03-01T00:00:00', 'Europe/Budapest'));
    $edge = $this->subscriptions->create($this->customerId, $this->version, 'HUF');
    $this->subscriptions->transition($edge->id, SubscriptionState::Active, 'fizetve');
    $this->subscriptions->transition($edge->id, SubscriptionState::Paused, 'azonnal szünet');

    Carbon::setTestNow(Carbon::parse('2026-03-10T00:00:00', 'Europe/Budapest'));
    $this->subscriptions->cancel($edge->id, immediately: true, reason: 'elmegyek');

    foreach (['2026-04-01', '2026-04-02', '2026-04-03'] as $day) {
        Carbon::setTestNow(Carbon::parse("{$day}T00:05:00", 'Europe/Budapest'));
        $this->run->execute(Carbon::now());
    }

    expect(DB::table('billing_run_items')->where('subscription_id', $edge->id)->count())
        ->toBeLessThanOrEqual(1);
});

it('szünet alatt nem lehet csomagot váltani — sem élesben, sem previewben', function () {
    // A `Paused => false` arányosítási szabály indoklása („azért szünetel,
    // hogy ne számlázzunk") az álló óra mellett HAMIS: a szünetet tartalmazó
    // periódus ki lesz számlázva, teljes áron, csak később. A szünet alatt
    // rögzített váltás viszont `prorates = false` fázist nyit, tehát a
    // különbözetet soha senki nem árazza be:
    //
    //   felfokozás 31 000 → 62 000: 53 000 helyett 31 000 — a tenant 22 000-et veszít
    //   lefokozás  31 000 →  9 000: 15 387 helyett 31 000 — a vevő 15 613-at,
    //                               egy VÉGLEGESÍTETT bizonylaton
    //
    // Kétórás szünettel körbevéve a váltást a határ meg sem mozdul, tehát a
    // trükk a vevőnek semmibe nem kerül, és periódusonként ismételhető.
    $catalogue = app(Catalogue::class);
    $plan = $catalogue->createPlan('ventstudio', 'enterprise', 'Enterprise');
    $version = $catalogue->draftVersion($plan->id);
    $catalogue->addPrice(
        $version->id, new Currency('HUF', 0), 'month', PricingModel::Flat, Money::of(62_000, new Currency('HUF', 0))
    );
    $catalogue->publish($version->id);

    Carbon::setTestNow(Carbon::parse('2026-03-10T10:00:00', 'Europe/Budapest'));
    $this->subscriptions->transition($this->subscription->id, SubscriptionState::Paused, 'szünet');

    Carbon::setTestNow(Carbon::parse('2026-03-10T10:01:00', 'Europe/Budapest'));

    expect(fn () => $this->subscriptions->changeNow(
        $this->subscription->id, $version->id, ChangeReason::Upgrade
    ))->toThrow(SubscriptionPaused::class);

    // És a preview ugyanazt mondja, nem ingyenez.
    expect(fn () => app(ProrationPlanner::class)->preview($this->subscription->id, $version->id))
        ->toThrow(SubscriptionPaused::class);

    // Az elutasítás előtt semmit nem írt — és ezt mindhárom nyomon mérjük,
    // nem csak a fázisokon.
    $events = DB::table('subscription_events')->where('subscription_id', $this->subscription->id)->count();
    $outbox = DB::table('outbox_events')->count();

    expect(DB::table('subscription_phases')->where('subscription_id', $this->subscription->id)->count())
        ->toBe(1)
        ->and(DB::table('audit_logs')->where('action', 'subscription.changed')->count())->toBe(0);

    // A visszatérés eseménye az egyetlen, ami ezután születik.
    Carbon::setTestNow(Carbon::parse('2026-03-10T12:00:00', 'Europe/Budapest'));
    $this->subscriptions->transition($this->subscription->id, SubscriptionState::Active, 'vissza');

    // A visszatérés egy eseményt és egy outbox sort tett hozzá, az elutasított
    // váltás nullát.
    expect(DB::table('subscription_events')->where('subscription_id', $this->subscription->id)->count())
        ->toBe($events + 1)
        ->and(DB::table('outbox_events')->count())->toBe($outbox + 1);

    $this->subscriptions->changeNow($this->subscription->id, $version->id, ChangeReason::Upgrade);

    Carbon::setTestNow(Carbon::parse('2026-04-01T00:05:00', 'Europe/Budapest'));
    expect($this->run->execute(Carbon::now()))->toBe(1);

    // 31 000 alapdíj − 22 000 jóváírás + 44 000 terhelés = 53 000.
    expect((int) DB::table('billing_documents')
        ->where('subscription_id', $this->subscription->id)
        ->sum('total_minor'))->toBe(53_000);
});

it('a kiválasztás és az alkalmazás közé csúszó szünet nem ír fázist a szünet alá', function () {
    // A seprés SELECT-je kizárja a szünetelőt, a tranzakció viszont csak a
    // végállapotot mondta újra. A közben érkező szünet így átcsúszott: a
    // fázistörténet azt állította, hogy a vevő a szünet alatt már az új
    // terven volt. A pénz ma nem mozdul tőle — az elment határ úgyis a
    // periódus elejére kerül —, de a rekord hamis, és a rekordból dolgozik
    // minden későbbi arányosítás.
    $catalogue = app(Catalogue::class);
    $plan = $catalogue->createPlan('ventstudio', 'enterprise', 'Enterprise');
    $version = $catalogue->draftVersion($plan->id);
    $catalogue->addPrice(
        $version->id, new Currency('HUF', 0), 'month', PricingModel::Flat, Money::of(62_000, new Currency('HUF', 0))
    );
    $catalogue->publish($version->id);

    $this->subscriptions->scheduleChange($this->subscription->id, $version->id);

    Carbon::setTestNow(Carbon::parse('2026-04-01T00:05:00', 'Europe/Budapest'));

    $raced = false;

    DB::beforeExecuting(function (string $query) use (&$raced): void {
        if ($raced || ! str_contains($query, 'for update')) {
            return;
        }

        $raced = true;

        DB::table('subscriptions')->where('id', $this->subscription->id)->update([
            'state' => 'paused',
            'paused_at' => Carbon::now(),
            'paused_from' => 'active',
        ]);
    });

    // Nem hiba: a seprés nem alkalmazza, és nem is bukik el rajta.
    expect($this->subscriptions->applyDueSchedules())->toBe(0)
        ->and($raced)->toBeTrue();

    // Az ütemezés él tovább — nem „applied", és nem is visszavont.
    /** @var object{applied_at: ?string, revoked_at: ?string} $schedule */
    $schedule = DB::table('subscription_schedules')
        ->where('subscription_id', $this->subscription->id)
        ->first();

    expect($schedule->applied_at)->toBeNull()
        ->and($schedule->revoked_at)->toBeNull();

    // És a szünet alá nem nyílt fázis.
    expect(DB::table('subscription_phases')->where('subscription_id', $this->subscription->id)->count())
        ->toBe(1);
});
