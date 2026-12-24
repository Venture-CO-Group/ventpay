<?php

declare(strict_types=1);

use App\Modules\Catalog\Domain\Contracts\Catalogue;
use App\Modules\Catalog\Domain\Pricing\PricingModel;
use App\Modules\Catalog\Domain\Pricing\QuantityRefused;
use App\Modules\Customers\Domain\Contracts\Customers;
use App\Modules\Platform\Domain\Contracts\TenantContext;
use App\Modules\Platform\Domain\Money\Currency;
use App\Modules\Platform\Domain\Money\Money;
use App\Modules\Platform\Domain\Tenancy\Mode;
use App\Modules\Platform\Infrastructure\Eloquent\Tenant;
use App\Modules\Subscriptions\Domain\ChangeReason;
use App\Modules\Subscriptions\Domain\Contracts\Subscriptions;
use App\Modules\Subscriptions\Domain\ForbiddenTransition;
use App\Modules\Subscriptions\Domain\SubscriptionState;
use Illuminate\Database\QueryException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Tests\Concerns\RefreshesSchema;

uses(RefreshesSchema::class);

/**
 * Spec 9.3: az ütemezett változás a periódushatáron aktiválódik, és addig
 * visszavonható.
 */
beforeEach(function () {
    $this->context = app(TenantContext::class);
    $this->catalogue = app(Catalogue::class);
    $this->subscriptions = app(Subscriptions::class);

    $this->tenant = Tenant::create(['slug' => 'alpha', 'name' => 'Alpha Kft.', 'timezone' => 'Europe/Budapest']);
    $this->context->bind($this->tenant->id, Mode::Test);

    $huf = new Currency('HUF', 0);
    $plan = $this->catalogue->createPlan('ventstudio', 'pro', 'Pro');

    $first = $this->catalogue->draftVersion($plan->id);
    $this->catalogue->addPrice($first->id, $huf, 'month', PricingModel::Flat, Money::of(11_900, $huf));
    $this->catalogue->publish($first->id);

    $second = $this->catalogue->draftVersion($plan->id);
    $this->catalogue->addPrice($second->id, $huf, 'month', PricingModel::Flat, Money::of(14_900, $huf));
    $this->catalogue->publish($second->id);

    $this->oldVersion = $first->id;
    $this->newVersion = $second->id;

    $customerId = app(Customers::class)->create('Kovács Bt.')->id;

    Carbon::setTestNow(Carbon::parse('2026-03-01T10:00:00Z'));

    $this->customerId = $customerId;
    $this->subscription = $this->subscriptions->create($customerId, $first->id, 'HUF');
    $this->subscriptions->transition($this->subscription->id, SubscriptionState::Active, 'fizetve');
});

afterEach(fn () => Carbon::setTestNow());

it('az ütemezett változás a periódushatárig nem hat', function () {
    $this->subscriptions->scheduleChange($this->subscription->id, $this->newVersion);

    expect($this->subscriptions->applyDueSchedules())->toBe(0)
        ->and($this->subscriptions->find($this->subscription->id)->planVersionId)->toBe($this->oldVersion);
});

it('a periódushatáron aktiválódik', function () {
    $this->subscriptions->scheduleChange($this->subscription->id, $this->newVersion);

    Carbon::setTestNow(Carbon::parse('2026-04-01T10:00:01Z'));

    expect($this->subscriptions->applyDueSchedules())->toBe(1)
        ->and($this->subscriptions->find($this->subscription->id)->planVersionId)->toBe($this->newVersion);
});

it('a végrehajtás fázist zár és fázist nyit', function () {
    // A fázisok adják meg, melyik verzió melyik időszakban volt érvényes — a
    // számlázási futás és minden utólagos kérdés ezt olvassa.
    $this->subscriptions->scheduleChange($this->subscription->id, $this->newVersion);

    Carbon::setTestNow(Carbon::parse('2026-04-01T10:00:01Z'));
    $this->subscriptions->applyDueSchedules();

    $phases = DB::table('subscription_phases')
        ->where('subscription_id', $this->subscription->id)
        ->orderBy('started_at')
        ->get();

    expect($phases)->toHaveCount(2)
        ->and($phases[0]->plan_version_id)->toBe($this->oldVersion)
        ->and($phases[0]->ended_at)->not->toBeNull()
        ->and($phases[1]->plan_version_id)->toBe($this->newVersion)
        ->and($phases[1]->ended_at)->toBeNull();
});

it('a végrehajtásig visszavonható', function () {
    $scheduleId = $this->subscriptions->scheduleChange($this->subscription->id, $this->newVersion);

    $this->subscriptions->revokeSchedule($scheduleId);

    Carbon::setTestNow(Carbon::parse('2026-04-01T10:00:01Z'));

    expect($this->subscriptions->applyDueSchedules())->toBe(0)
        ->and($this->subscriptions->find($this->subscription->id)->planVersionId)->toBe($this->oldVersion);
});

it('a végrehajtott változást nem lehet visszavonni', function () {
    $scheduleId = $this->subscriptions->scheduleChange($this->subscription->id, $this->newVersion);

    Carbon::setTestNow(Carbon::parse('2026-04-01T10:00:01Z'));
    $this->subscriptions->applyDueSchedules();

    expect(fn () => $this->subscriptions->revokeSchedule($scheduleId))
        ->toThrow(InvalidArgumentException::class);
});

it('egy előfizetésen egyszerre egy függő változás lehet', function () {
    // Kettő versenyezne a periódushatáron, és amelyik másodszor fut le, az
    // döntené el az árat.
    $this->subscriptions->scheduleChange($this->subscription->id, $this->newVersion);

    expect(fn () => $this->subscriptions->scheduleChange($this->subscription->id, $this->oldVersion))
        ->toThrow(QueryException::class);
});

it('a visszavont után újat lehet ütemezni', function () {
    $scheduleId = $this->subscriptions->scheduleChange($this->subscription->id, $this->newVersion);
    $this->subscriptions->revokeSchedule($scheduleId);

    expect($this->subscriptions->scheduleChange($this->subscription->id, $this->newVersion))->not->toBeEmpty();
});

it('a végrehajtás eseményt tesz az outboxra', function () {
    $this->subscriptions->scheduleChange($this->subscription->id, $this->newVersion);

    Carbon::setTestNow(Carbon::parse('2026-04-01T10:00:01Z'));
    $this->subscriptions->applyDueSchedules();

    $event = DB::table('outbox_events')->where('name', 'subscription.changed')->latest('created_at')->first();

    expect(json_decode((string) $event->payload, true)['plan_version_id'])->toBe($this->newVersion);
});

it('kiadatlan verzióra nem lehet váltást ütemezni', function () {
    $draft = $this->catalogue->draftVersion(
        (string) DB::table('plan_versions')->where('id', $this->oldVersion)->value('plan_id')
    );

    // A piszkozat ára még változhat; egy rá ütemezett váltás azt jelentené,
    // hogy az ügyfél olyasmiben állapodott meg, ami még nem áll.
    expect(fn () => $this->subscriptions->scheduleChange($this->subscription->id, $draft->id))
        ->toThrow(InvalidArgumentException::class);
});

it('a végrehajtás az itemet is átviszi az új ár alá', function () {
    // Enélkül az előfizetés azt mondja, hogy az új verzión van, az item
    // viszont a régi verzió árára mutat — és a számlázási futás attól függően
    // számláz 11 900-at vagy 14 900-at, melyik forrást olvassa.
    $this->subscriptions->scheduleChange($this->subscription->id, $this->newVersion);

    Carbon::setTestNow(Carbon::parse('2026-04-01T10:00:01Z'));
    $this->subscriptions->applyDueSchedules();

    $priceId = DB::table('subscription_items')
        ->where('subscription_id', $this->subscription->id)
        ->value('price_id');

    expect(DB::table('prices')->where('id', $priceId)->value('plan_version_id'))->toBe($this->newVersion)
        ->and((int) DB::table('prices')->where('id', $priceId)->value('amount_minor'))->toBe(14_900);
});

it('kétszer futtatva egyszer hajtja végre', function () {
    // A sweep óránként fut és megszakítható. Két párhuzamos futás egyébként
    // egymás fázisát zárná le, és kétszer küldené ki az eseményt.
    $this->subscriptions->scheduleChange($this->subscription->id, $this->newVersion);

    Carbon::setTestNow(Carbon::parse('2026-04-01T10:00:01Z'));

    expect($this->subscriptions->applyDueSchedules())->toBe(1)
        ->and($this->subscriptions->applyDueSchedules())->toBe(0)
        ->and(DB::table('subscription_phases')->where('subscription_id', $this->subscription->id)->count())
        ->toBe(2)
        // Csak a verzióváltás eseményét számoljuk: a `subscription.changed`
        // nevet az aktiválás is használja. A payload jsonb, tehát a
        // tartalmára kérdezünk, nem a szövegére.
        ->and(DB::table('outbox_events')
            ->where('name', 'subscription.changed')
            ->whereRaw("payload->>'change' = ?", ['plan_version'])
            ->count())->toBe(1);
});

it('egy hibás elem nem viszi el az egész sweepet', function () {
    // A kivétel korábban kibuborékolt a tenant-cikluson át, és az adott
    // órában minden soron következő tenant sweepje kimaradt — némán.
    $other = app(Customers::class)->create('Másik Kft.');

    $second = $this->subscriptions->create($other->id, $this->oldVersion, 'HUF');
    $this->subscriptions->transition($second->id, SubscriptionState::Active, 'fizetve');

    $this->subscriptions->scheduleChange($this->subscription->id, $this->newVersion);
    $this->subscriptions->scheduleChange($second->id, $this->newVersion);

    // Az egyik ütemezés alól kivesszük az árat: a katalógus nem tud árat
    // adni, tehát a végrehajtás elbukik rajta.
    DB::table('subscriptions')->where('id', $this->subscription->id)->update(['currency' => 'EUR']);

    Carbon::setTestNow(Carbon::parse('2026-04-01T10:00:01Z'));

    // A másik viszont lefut.
    expect($this->subscriptions->applyDueSchedules())->toBe(1)
        ->and($this->subscriptions->find($second->id)->planVersionId)->toBe($this->newVersion);
});

/**
 * Egy determinisztikusan, minden körben ugyanúgy elbukó seprés.
 *
 * Korábban egy HUF ár nélküli verzióra ütemeztünk, de a `scheduleChange()`
 * azóta az ütemezéskor megkérdezi az árat — ami helyes, csak épp a hibát a
 * seprés elől viszi el. A hiba itt a fázis írásánál keletkezik, tehát a
 * tranzakció visszagördül, ahogy egy valódi, javíthatatlan hibánál is.
 */
function make_sweep_fail(): void
{
    test()->sweepFails = true;

    DB::beforeExecuting(function (string $query): void {
        if (test()->sweepFails && str_contains($query, 'insert into "subscription_phases"')) {
            throw new RuntimeException('a fázis nem írható');
        }
    });
}

/** Ugyanaz a seprés, javítás után. */
function let_sweep_succeed(): void
{
    test()->sweepFails = false;
}

it('a sokadszor is hibázó ütemezés feladja, és nem némán', function () {
    // A seprés eddig elkapta a hibát, naplózott és továbbment — a rollback
    // viszont a claim-et is visszaadta, tehát a következő óra ugyanígy járt.
    // Örökre újrapróbálkozó, néma hiba: a váltás sosem történik meg, és
    // senki nem tud róla.
    // Egy publikált verzió, aminek nincs HUF ára: az ütemezés felvehető, de
    // az alkalmazás minden körben ugyanúgy elhasal rajta.
    $scheduleId = $this->subscriptions->scheduleChange($this->subscription->id, $this->newVersion);
    make_sweep_fail();

    Carbon::setTestNow($this->subscriptions->find($this->subscription->id)->currentPeriodEnd->copy()->addMinutes(5));

    $limit = (int) config('ventpay.subscriptions.max_schedule_attempts');

    for ($attempt = 0; $attempt < $limit + 2; $attempt++) {
        expect($this->subscriptions->applyDueSchedules())->toBe(0);
    }

    $schedule = DB::table('subscription_schedules')->where('id', $scheduleId)->first();

    // Pontosan a limitig próbálkozott, nem tovább.
    expect((int) $schedule->attempts)->toBe($limit)
        ->and($schedule->applied_at)->toBeNull()
        ->and($schedule->last_error)->not->toBeNull()
        // És a feladás nyomot hagy, amire riasztani lehet.
        ->and(DB::table('audit_logs')
            ->where('action', 'subscription.change_abandoned')
            ->where('resource_id', $this->subscription->id)
            ->count())->toBe(1);
});

it('a hibaoszlop csak a kivétel osztályát tárolja, üzenetet soha', function () {
    // Egy QueryException üzenete a lekérdezést hordozza a behelyettesített
    // paraméterekkel — ez az oszlop pedig emberi szemnek készül.
    $this->subscriptions->scheduleChange($this->subscription->id, $this->newVersion);
    make_sweep_fail();

    Carbon::setTestNow($this->subscriptions->find($this->subscription->id)->currentPeriodEnd->copy()->addMinutes(5));

    $this->subscriptions->applyDueSchedules();

    $error = (string) DB::table('subscription_schedules')
        ->where('subscription_id', $this->subscription->id)
        ->value('last_error');

    expect(class_exists($error) || interface_exists($error))->toBeTrue()
        ->and($error)->not->toContain(' ')
        ->and($error)->not->toContain('select');
});

it('a feladott ütemezés után lehet újat kérni, nem 500-at kap a vevő', function () {
    // A feladás eddig `applied_at IS NULL AND revoked_at IS NULL` állapotban
    // hagyta a sort, ami a részleges unique index szerint a subscription
    // egyetlen függő helyét foglalja — minden további `scheduleChange()`
    // nyers unique violationnel, 500-zal esett el.
    $this->subscriptions->scheduleChange($this->subscription->id, $this->newVersion);
    make_sweep_fail();

    Carbon::setTestNow($this->subscriptions->find($this->subscription->id)->currentPeriodEnd->copy()->addMinutes(5));

    $limit = (int) config('ventpay.subscriptions.max_schedule_attempts');

    for ($attempt = 0; $attempt < $limit; $attempt++) {
        $this->subscriptions->applyDueSchedules();
    }

    // A hiba okát megjavítják, és a vevő kér egy másik váltást.
    let_sweep_succeed();

    $second = $this->subscriptions->scheduleChange($this->subscription->id, $this->newVersion);

    expect(DB::table('subscription_schedules')->where('id', $second)->exists())->toBeTrue()
        ->and($this->subscriptions->applyDueSchedules())->toBe(1)
        ->and($this->subscriptions->find($this->subscription->id)->planVersionId)->toBe($this->newVersion);
});

it('lemondott előfizetésre nem lehet váltást ütemezni', function () {
    // Az ütemezés volt az egyetlen író állapot-ellenőrzés nélkül: egy
    // azonnal lemondott előfizetésre is sikeresen ütemezett, auditsort írt,
    // elfoglalta az egyetlen függő slotot — és a seprés alkalmazta is, tehát
    // a `plan_version_id` és az item átállt egy halott előfizetésen.
    $this->subscriptions->cancel($this->subscription->id, immediately: true, reason: 'a vevő felmondott');

    expect(fn () => $this->subscriptions->scheduleChange($this->subscription->id, $this->newVersion))
        ->toThrow(ForbiddenTransition::class);

    expect(DB::table('subscription_schedules')->where('subscription_id', $this->subscription->id)->count())->toBe(0);
});

it('a periódusvégén megszűnő előfizetésre sincs mit ütemezni', function () {
    // A határ, amire ütemeznénk, épp az a pillanat, amikor az előfizetés
    // véget ér. Ütemezni rá azt jelentené, hogy egy meg nem újuló
    // előfizetésen állítjuk át a csomagot.
    $this->subscriptions->cancel($this->subscription->id, immediately: false, reason: 'a vevő felmondott');

    expect(fn () => $this->subscriptions->scheduleChange($this->subscription->id, $this->newVersion))
        ->toThrow(InvalidArgumentException::class);
});

it('a fel nem sepert, próbaidő alatt lemondott előfizetésre a seprés sem nyit fázist', function () {
    // Az `applySchedule()` terminál-ellenőrzése a TÁROLT sorból dolgozott: egy
    // próbaidő alatt lemondott, fel nem sepert előfizetésnél a tárolt állapot
    // `trialing`, a `find()` szerint viszont `canceled` — az őr tehát nem
    // fogott, és fázis nyílt azon, amit minden olvasó halottnak lát.
    Carbon::setTestNow(Carbon::parse('2026-03-01T10:00:00Z'));

    $trial = $this->subscriptions->create($this->customerId, $this->oldVersion, 'HUF', trialDays: 14);
    $scheduleId = $this->subscriptions->scheduleChange($trial->id, $this->newVersion);

    $this->subscriptions->cancel($trial->id, immediately: false, reason: 'a vevő felmondott');

    // A próbaidő lejárt, a seprés még nem futott — az ütemezés viszont esedékes.
    DB::table('subscription_schedules')->where('id', $scheduleId)->update([
        'effective_at' => Carbon::parse('2026-03-15T10:00:00Z'),
        'revoked_at' => null,
    ]);

    Carbon::setTestNow(Carbon::parse('2026-03-15T10:30:00Z'));

    $this->subscriptions->applyDueSchedules();

    expect(DB::table('subscription_phases')
        ->where('subscription_id', $trial->id)
        ->where('plan_version_id', $this->newVersion)
        ->count())->toBe(0);
});

it('nulla férőhelyet a domain utasít el, nem csak a HTTP-validáció', function () {
    // A szabály eddig csak a kontroller validátorában élt: egy konzolszkript,
    // egy job vagy egy másik modul nulla férőhelyes fázist írhatott — semmit
    // nem számlázunk, semmit nem írunk jóvá, a vevő meg nulla licencet tart,
    // miközben az előfizetés aktívnak látszik.
    expect(fn () => $this->subscriptions->changeNow($this->subscription->id, $this->newVersion, ChangeReason::QuantityChange, 0))
        ->toThrow(InvalidArgumentException::class)
        ->and(fn () => $this->subscriptions->scheduleChange($this->subscription->id, $this->newVersion, 0))
        ->toThrow(InvalidArgumentException::class);
});

it('a nulla férőhelyet az adatbázis is elutasítja', function () {
    // És ez az, ami miatt egy migráció vagy egy adatjavítás sem tudja
    // megkerülni.
    DB::statement('savepoint before_zero');

    expect(fn () => DB::table('subscription_phases')
        ->where('subscription_id', $this->subscription->id)
        ->update(['quantity' => 0]))->toThrow(QueryException::class);

    DB::statement('rollback to savepoint before_zero');

    expect((int) DB::table('subscription_phases')
        ->where('subscription_id', $this->subscription->id)
        ->value('quantity'))->toBe(1);
});

it('a seprések csak a saját tenant előfizetéseit mozdítják', function () {
    // Három packet óta hordozott tétel: a seprések `tenant_id`-szűrés nélkül
    // kérdeznek, és az izolációt kizárólag az RLS tartja. Ez eddig állítás
    // volt, nem mérés — egy elrontott policy vagy egy BYPASSRLS-t kapó role
    // némán számlázna át tenantok között.
    $beta = $this->context->runFor($this->tenant->id, fn () => Tenant::create([
        'slug' => 'beta', 'name' => 'Beta Kft.', 'timezone' => 'Europe/Budapest',
    ]), Mode::Test);

    // A béta tenant saját katalógusa és próbaidős előfizetése.
    $this->context->bind($beta->id, Mode::Test);

    $huf = new Currency('HUF', 0);
    $betaPlan = $this->catalogue->createPlan('ventstudio', 'pro', 'Pro');
    $betaVersion = $this->catalogue->draftVersion($betaPlan->id);
    $this->catalogue->addPrice($betaVersion->id, $huf, 'month', PricingModel::Flat, Money::of(9_900, $huf));
    $this->catalogue->publish($betaVersion->id);

    Carbon::setTestNow(Carbon::parse('2026-03-01T10:00:00Z'));
    $betaCustomer = app(Customers::class)->create('Beta ügyfél')->id;
    $betaTrial = $this->subscriptions->create($betaCustomer, $betaVersion->id, 'HUF', trialDays: 14);
    $betaSchedule = $this->subscriptions->scheduleChange($betaTrial->id, $betaVersion->id);

    // Az alfa tenant is kap egy esedékes ütemezést és egy lejáró próbaidőt.
    $this->context->bind($this->tenant->id, Mode::Test);
    $alphaTrial = $this->subscriptions->create($this->customerId, $this->oldVersion, 'HUF', trialDays: 14);

    Carbon::setTestNow(Carbon::parse('2026-03-15T10:00:01Z'));

    // Az alfa kötésével futtatva egyetlen béta sor sem mozdulhat.
    expect($this->subscriptions->endExpiredTrials())->toBe(1)
        ->and($this->subscriptions->applyDueSchedules())->toBe(0);

    $this->context->bind($beta->id, Mode::Test);

    expect(DB::table('subscriptions')->where('id', $betaTrial->id)->value('state'))
        ->toBe(SubscriptionState::Trialing->value)
        ->and(DB::table('subscription_schedules')->where('id', $betaSchedule)->value('applied_at'))->toBeNull();
});

it('a határra ütemezett, azonos verziós férőhely-váltás megengedett', function () {
    // Azonos verzión, férőhelyes áron: a határon nincs mit arányosítani, a
    // következő periódus teljes áron, az új darabszámon számlázódik. (A
    // félidei férőhely-váltás a v1.33.0 óta arányosítva megengedett — lásd
    // SeatQuantityTest —; ez a teszt a határra ütemezett utat őrzi.)
    $huf = new Currency('HUF', 0);
    $seat = $this->catalogue->draftVersion((string) DB::table('plan_versions')->where('id', $this->oldVersion)->value('plan_id'));
    $this->catalogue->addPrice($seat->id, $huf, 'month', PricingModel::PerUnit, Money::of(11_900, $huf));
    $this->catalogue->publish($seat->id);

    $subscription = $this->subscriptions->create($this->customerId, $seat->id, 'HUF', quantity: 2);
    $this->subscriptions->transition($subscription->id, SubscriptionState::Active, 'fizetve');

    // Ugyanarra a verzióra, más darabszámmal.
    $scheduleId = $this->subscriptions->scheduleChange($subscription->id, $seat->id, 5);

    Carbon::setTestNow($this->subscriptions->find($subscription->id)->currentPeriodEnd->copy()->addMinutes(5));
    $this->subscriptions->advancePeriod($subscription->id);

    expect($this->subscriptions->applyDueSchedules())->toBe(1);

    expect((int) DB::table('subscription_phases')
        ->where('subscription_id', $subscription->id)
        ->whereNull('ended_at')
        ->value('quantity'))->toBe(5)
        ->and((int) DB::table('subscription_items')
            ->where('subscription_id', $subscription->id)
            ->value('quantity'))->toBe(5)
        ->and($this->subscriptions->find($subscription->id)->planVersionId)->toBe($seat->id)
        ->and(DB::table('subscription_schedules')->where('id', $scheduleId)->value('applied_at'))->not->toBeNull();
});

it('flat árra sem az ütemezés, sem a félidei váltás nem visz egynél több darabot (v1.34.1, HUMAN-QUEUE #172)', function () {
    expect(fn () => $this->subscriptions->scheduleChange($this->subscription->id, $this->oldVersion, 5))
        ->toThrow(QuantityRefused::class)
        ->and(fn () => $this->subscriptions->scheduleChange($this->subscription->id, $this->newVersion, 5))
        ->toThrow(QuantityRefused::class);

    Carbon::setTestNow(Carbon::parse('2026-03-16T10:00:00Z'));

    expect(fn () => $this->subscriptions->changeNow($this->subscription->id, $this->newVersion, ChangeReason::Upgrade, 9))
        ->toThrow(QuantityRefused::class)
        ->and(DB::table('subscription_schedules')->count())->toBe(0)
        ->and($this->subscriptions->find($this->subscription->id)->planVersionId)->toBe($this->oldVersion);
});
