<?php

declare(strict_types=1);

use App\Modules\Catalog\Domain\Contracts\Catalogue;
use App\Modules\Catalog\Domain\Pricing\PricingModel;
use App\Modules\Customers\Domain\Contracts\Customers;
use App\Modules\Platform\Domain\Contracts\TenantContext;
use App\Modules\Platform\Domain\Money\Currency;
use App\Modules\Platform\Domain\Money\Money;
use App\Modules\Platform\Domain\Tenancy\Mode;
use App\Modules\Platform\Infrastructure\Eloquent\Tenant;
use App\Modules\Subscriptions\Domain\Contracts\Subscriptions;
use App\Modules\Subscriptions\Domain\ForbiddenTransition;
use App\Modules\Subscriptions\Domain\SubscriptionState;
use Illuminate\Database\QueryException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Symfony\Component\Finder\Finder;
use Tests\Concerns\RefreshesSchema;

uses(RefreshesSchema::class);

afterEach(function () {
    // In the test body, a failing assertion leaks the frozen clock into every
    // test after it, and the failure shows up somewhere else entirely.
    Carbon::setTestNow();
});

beforeEach(function () {
    $this->context = app(TenantContext::class);
    $this->catalogue = app(Catalogue::class);
    $this->customers = app(Customers::class);
    $this->subscriptions = app(Subscriptions::class);

    $this->tenant = Tenant::create(['slug' => 'alpha', 'name' => 'Alpha Kft.', 'timezone' => 'Europe/Budapest']);
    $this->context->bind($this->tenant->id, Mode::Test);

    $this->huf = new Currency('HUF', 0);

    $plan = $this->catalogue->createPlan('ventstudio', 'pro', 'Pro');
    $version = $this->catalogue->draftVersion($plan->id);
    $this->catalogue->addPrice($version->id, $this->huf, 'month', PricingModel::Flat, Money::of(11_900, $this->huf));
    $this->catalogue->publish($version->id);

    $this->planId = $plan->id;
    $this->versionId = $version->id;

    $this->customerId = $this->customers->create(name: 'Kovács Bt.', email: 'szamla@kovacsbt.test')->id;
});

it('az előfizetés incomplete állapotban születik, entitlement nélkül', function () {
    // Az első fizetés még nem történt meg. Aki itt már jogosultságot ad,
    // ingyen szolgáltat annak, akinek a kártyája sosem terhelődött.
    $subscription = $this->subscriptions->create(
        customerId: $this->customerId,
        planVersionId: $this->versionId,
        currency: 'HUF',
    );

    expect($subscription->state)->toBe(SubscriptionState::Incomplete)
        ->and($subscription->state->grantsEntitlement())->toBeFalse();
});

it('próbaidővel trialing állapotban indul, teljes entitlementtel', function () {
    $subscription = $this->subscriptions->create(
        customerId: $this->customerId,
        planVersionId: $this->versionId,
        currency: 'HUF',
        trialDays: 14,
    );

    expect($subscription->state)->toBe(SubscriptionState::Trialing)
        ->and($subscription->state->grantsEntitlement())->toBeTrue()
        ->and($subscription->trialEnd)->not->toBeNull();
});

it('minden átmenet eseménysort ír, okkal', function () {
    $subscription = $this->subscriptions->create($this->customerId, $this->versionId, 'HUF');

    $this->subscriptions->transition($subscription->id, SubscriptionState::Active, 'első fizetés sikeres');
    $this->subscriptions->transition($subscription->id, SubscriptionState::PastDue, 'megújítás elutasítva');

    $events = DB::table('subscription_events')
        ->where('subscription_id', $subscription->id)
        ->orderBy('occurred_at')
        ->get();

    expect($events)->toHaveCount(3)
        ->and($events[0]->from_state)->toBeNull()
        ->and($events[0]->to_state)->toBe('incomplete')
        ->and($events[1]->to_state)->toBe('active')
        ->and($events[1]->reason)->toBe('első fizetés sikeres')
        ->and($events[2]->from_state)->toBe('active');
});

it('a tiltott átmenetet elutasítja, és nem ír eseményt', function () {
    $subscription = $this->subscriptions->create($this->customerId, $this->versionId, 'HUF');

    $this->subscriptions->transition($subscription->id, SubscriptionState::Active, 'fizetve');
    $this->subscriptions->transition($subscription->id, SubscriptionState::Canceled, 'ügyfél kérése');

    expect(fn () => $this->subscriptions->transition($subscription->id, SubscriptionState::Active, 'vissza'))
        ->toThrow(ForbiddenTransition::class);

    expect(DB::table('subscription_events')->where('subscription_id', $subscription->id)->count())->toBe(3);
});

it('az eseménysort nem lehet átírni', function () {
    // A jogosultság története vitában bizonyíték; ha szerkeszthető, semmit
    // nem bizonyít.
    $subscription = $this->subscriptions->create($this->customerId, $this->versionId, 'HUF');

    expect(fn () => DB::update('update subscription_events set reason = ? where subscription_id = ?', [
        'átírva', $subscription->id,
    ]))->toThrow(QueryException::class);
});

it('a nyolc állapoton kívül semmit nem tárol', function () {
    $subscription = $this->subscriptions->create($this->customerId, $this->versionId, 'HUF');

    expect(fn () => DB::update('update subscriptions set state = ? where id = ?', ['kitalalt', $subscription->id]))
        ->toThrow(QueryException::class);
});

it('az állapotot csak az állapotgépen át lehet írni', function () {
    // A CHECK a szókincset őrzi, ez a történetet: egy nyers
    // `update … set state = 'canceled'` tökéletesen érvényes állapot és
    // tökéletesen néma — se esemény, se indok, semmi, amivel az ügyfél
    // kérdésére válaszolni lehetne.
    $subscription = $this->subscriptions->create($this->customerId, $this->versionId, 'HUF');

    // A kényszer halasztott, hogy a szolgáltatás tetszőleges sorrendben
    // írhassa az eseményt és az állapotot; tesztben a külső tranzakció soha
    // nem commitol, ezért itt kell kikényszeríteni.
    expect(fn () => DB::transaction(function () use ($subscription): void {
        DB::update('update subscriptions set state = ? where id = ?', ['canceled', $subscription->id]);
        DB::statement('set constraints subscriptions_state_change_recorded immediate');
    }))->toThrow(QueryException::class);

    expect($this->subscriptions->find($subscription->id)->state)->toBe(SubscriptionState::Incomplete);
});

it('a periódusvégi lemondás a határon tényleg véget ér', function () {
    // A kapcsolót valakinek le kell futtatnia. Enélkül a lemondott
    // előfizetés aktív marad, jogosult marad, és a következő határon újra
    // kiszámlázzuk — a „lemondás" egy mező, amit senki nem olvas.
    Carbon::setTestNow(Carbon::parse('2026-03-01T10:00:00Z'));

    $subscription = $this->subscriptions->create($this->customerId, $this->versionId, 'HUF');
    $this->subscriptions->transition($subscription->id, SubscriptionState::Active, 'fizetve');
    $this->subscriptions->cancel($subscription->id, immediately: false, reason: 'ügyfél kérése');

    expect($this->subscriptions->endDueCancellations())->toBe(0)
        ->and($this->subscriptions->find($subscription->id)->state->grantsEntitlement())->toBeTrue();

    Carbon::setTestNow(Carbon::parse('2026-04-01T10:00:01Z'));

    expect($this->subscriptions->endDueCancellations())->toBe(1)
        ->and($this->subscriptions->find($subscription->id)->state)->toBe(SubscriptionState::Canceled)
        ->and($this->subscriptions->find($subscription->id)->state->grantsEntitlement())->toBeFalse();
});

it('a lemondásra váró előfizetést nem gördíti tovább', function () {
    $subscription = $this->subscriptions->create($this->customerId, $this->versionId, 'HUF');
    $this->subscriptions->transition($subscription->id, SubscriptionState::Active, 'fizetve');
    $this->subscriptions->cancel($subscription->id, immediately: false, reason: 'ügyfél kérése');

    expect(fn () => $this->subscriptions->advancePeriod($subscription->id))
        ->toThrow(InvalidArgumentException::class);
});

it('a lemondott előfizetés periódusát sem gördíti', function () {
    $subscription = $this->subscriptions->create($this->customerId, $this->versionId, 'HUF');
    $this->subscriptions->transition($subscription->id, SubscriptionState::Active, 'fizetve');
    $this->subscriptions->cancel($subscription->id, immediately: true, reason: 'vége');

    expect(fn () => $this->subscriptions->advancePeriod($subscription->id))
        ->toThrow(ForbiddenTransition::class);
});

it('a lemondás egyetlen tranzakcióban dől el', function () {
    // Korábban a `canceled_at` előbb commitolt, mint ahogy az állapotgép
    // megszólalt: egy incomplete előfizetésen a hívó 409-et kapott, a sorban
    // viszont ott maradt egy lemondási dátum, amit egy óra múlva a sweep
    // lejárttá tett.
    $subscription = $this->subscriptions->create($this->customerId, $this->versionId, 'HUF');

    expect(fn () => $this->subscriptions->cancel($subscription->id, immediately: true, reason: 'meggondolta'))
        ->toThrow(ForbiddenTransition::class);

    expect(DB::table('subscriptions')->where('id', $subscription->id)->value('canceled_at'))->toBeNull();
});

it('a periódus a tenant időzónája szerint számolódik', function () {
    Carbon::setTestNow(Carbon::parse('2026-01-31T12:00:00', 'Europe/Budapest'));

    $subscription = $this->subscriptions->create($this->customerId, $this->versionId, 'HUF');

    // Január 31-i kezdés: a periódus február 28-ig tart, de a horgony marad 31.
    expect(Carbon::parse($subscription->currentPeriodEnd)->setTimezone('Europe/Budapest')->toDateString())
        ->toBe('2026-02-28');
});

it('a megújítás visszatér a horgony napjára', function () {
    Carbon::setTestNow(Carbon::parse('2026-01-31T12:00:00', 'Europe/Budapest'));

    $subscription = $this->subscriptions->create($this->customerId, $this->versionId, 'HUF');
    $this->subscriptions->transition($subscription->id, SubscriptionState::Active, 'fizetve');

    $february = $this->subscriptions->advancePeriod($subscription->id);
    $march = $this->subscriptions->advancePeriod($subscription->id);

    expect(Carbon::parse($february->currentPeriodEnd)->setTimezone('Europe/Budapest')->toDateString())
        ->toBe('2026-03-31')
        ->and(Carbon::parse($march->currentPeriodEnd)->setTimezone('Europe/Budapest')->toDateString())
        ->toBe('2026-04-30');
});

it('a próbaidő végén magától aktívvá válik', function () {
    Carbon::setTestNow(Carbon::parse('2026-03-01T10:00:00Z'));

    $subscription = $this->subscriptions->create($this->customerId, $this->versionId, 'HUF', trialDays: 14);

    Carbon::setTestNow(Carbon::parse('2026-03-15T10:00:01Z'));

    $activated = $this->subscriptions->endExpiredTrials();

    expect($activated)->toBe(1)
        ->and($this->subscriptions->find($subscription->id)->state)->toBe(SubscriptionState::Active);
});

it('a le nem járt próbaidőt nem zárja le', function () {
    Carbon::setTestNow(Carbon::parse('2026-03-01T10:00:00Z'));

    $subscription = $this->subscriptions->create($this->customerId, $this->versionId, 'HUF', trialDays: 14);

    Carbon::setTestNow(Carbon::parse('2026-03-14T10:00:00Z'));

    expect($this->subscriptions->endExpiredTrials())->toBe(0)
        ->and($this->subscriptions->find($subscription->id)->state)->toBe(SubscriptionState::Trialing);
});

it('a 24 óránál régebbi incomplete lejár', function () {
    Carbon::setTestNow(Carbon::parse('2026-03-01T10:00:00Z'));

    $subscription = $this->subscriptions->create($this->customerId, $this->versionId, 'HUF');

    Carbon::setTestNow(Carbon::parse('2026-03-02T10:00:01Z'));

    expect($this->subscriptions->expireIncomplete())->toBe(1)
        ->and($this->subscriptions->find($subscription->id)->state)
        ->toBe(SubscriptionState::IncompleteExpired);
});

it('a 24 órán belüli incomplete érintetlen', function () {
    Carbon::setTestNow(Carbon::parse('2026-03-01T10:00:00Z'));

    $subscription = $this->subscriptions->create($this->customerId, $this->versionId, 'HUF');

    Carbon::setTestNow(Carbon::parse('2026-03-02T09:59:00Z'));

    expect($this->subscriptions->expireIncomplete())->toBe(0)
        ->and($this->subscriptions->find($subscription->id)->state)->toBe(SubscriptionState::Incomplete);
});

it('a periódus végére lemondás a periódus végéig jogosult marad', function () {
    $subscription = $this->subscriptions->create($this->customerId, $this->versionId, 'HUF');
    $this->subscriptions->transition($subscription->id, SubscriptionState::Active, 'fizetve');

    $canceled = $this->subscriptions->cancel($subscription->id, immediately: false, reason: 'ügyfél kérése');

    // Az állapot marad active — a jogosultság a periódus végéig él, és a
    // megújítás marad el, nem a szolgáltatás.
    expect($canceled->state)->toBe(SubscriptionState::Active)
        ->and($canceled->cancelAtPeriodEnd)->toBeTrue()
        ->and($canceled->state->grantsEntitlement())->toBeTrue();
});

it('az azonnali lemondás azonnal megszünteti a jogosultságot', function () {
    $subscription = $this->subscriptions->create($this->customerId, $this->versionId, 'HUF');
    $this->subscriptions->transition($subscription->id, SubscriptionState::Active, 'fizetve');

    $canceled = $this->subscriptions->cancel($subscription->id, immediately: true, reason: 'visszaélés');

    expect($canceled->state)->toBe(SubscriptionState::Canceled)
        ->and($canceled->state->grantsEntitlement())->toBeFalse()
        ->and($canceled->endedAt)->not->toBeNull();
});

it('az azonnali lemondás nem generál jóváírást, ha a kapcsoló hamis', function () {
    // `prorate_on_cancel` alapból false (spec 9.4): a jóváírás pénzmozgás,
    // és ez a modul pénzt nem mozgat.
    $subscription = $this->subscriptions->create($this->customerId, $this->versionId, 'HUF');
    $this->subscriptions->transition($subscription->id, SubscriptionState::Active, 'fizetve');

    $this->subscriptions->cancel($subscription->id, immediately: true, reason: 'visszaélés');

    expect(DB::table('billing_documents')->exists())->toBeFalse();
});

it('a visszavonás a periódus végéig lehetséges', function () {
    $subscription = $this->subscriptions->create($this->customerId, $this->versionId, 'HUF');
    $this->subscriptions->transition($subscription->id, SubscriptionState::Active, 'fizetve');
    $this->subscriptions->cancel($subscription->id, immediately: false, reason: 'meggondolta');

    $resumed = $this->subscriptions->resume($subscription->id, 'mégis marad');

    expect($resumed->cancelAtPeriodEnd)->toBeFalse()
        ->and($resumed->state)->toBe(SubscriptionState::Active);
});

it('a lemondott előfizetést nem lehet visszaállítani', function () {
    // Spec 9.4: a periódus után új előfizetés jön létre, nem feltámasztás —
    // különben az új megállapodás örökölné a régi kedvezményeit és horgonyát.
    $subscription = $this->subscriptions->create($this->customerId, $this->versionId, 'HUF');
    $this->subscriptions->transition($subscription->id, SubscriptionState::Active, 'fizetve');
    $this->subscriptions->cancel($subscription->id, immediately: true, reason: 'vége');

    expect(fn () => $this->subscriptions->resume($subscription->id, 'mégse'))
        ->toThrow(ForbiddenTransition::class);
});

it('a domain esemény az outboxon megy ki', function () {
    // Közvetlen dispatch esetén lenne olyan pillanat, amikor az esemény
    // elment, de az állapot nem — az outbox pont ezt zárja ki.
    $subscription = $this->subscriptions->create($this->customerId, $this->versionId, 'HUF');

    $event = DB::table('outbox_events')->where('name', 'subscription.created')->first();

    expect($event)->not->toBeNull()
        ->and(json_decode((string) $event->payload, true)['subscription_id'])->toBe($subscription->id);
});

it('a lemondás is eseményt tesz az outboxra', function () {
    $subscription = $this->subscriptions->create($this->customerId, $this->versionId, 'HUF');
    $this->subscriptions->transition($subscription->id, SubscriptionState::Active, 'fizetve');
    $this->subscriptions->cancel($subscription->id, immediately: true, reason: 'vége');

    expect(DB::table('outbox_events')->where('name', 'subscription.canceled')->count())->toBe(1);
});

it('másik tenant előfizetése nem látszik', function () {
    $subscription = $this->subscriptions->create($this->customerId, $this->versionId, 'HUF');

    $beta = $this->context->runFor($this->tenant->id, fn () => Tenant::create([
        'slug' => 'beta', 'name' => 'Beta', 'timezone' => 'UTC',
    ]), Mode::Test);

    $this->context->bind($beta->id, Mode::Test);

    expect(fn () => $this->subscriptions->find($subscription->id))->toThrow(InvalidArgumentException::class);
});

it('pénzt ez a modul nem mozgat', function () {
    // A packet tiltása. Egy ledger- vagy fizetés-hívás innen a modulhatárt is
    // átlépné, és a számlázási futás megkerülését jelentené.
    $offenders = [];
    $finder = (new Finder)->files()->in(base_path('app/Modules/Subscriptions'))->name('*.php');

    foreach ($finder as $file) {
        foreach (['Ledger', 'PaymentGateway', 'Invoicer', 'Mailer'] as $needle) {
            if (str_contains($file->getContents(), $needle)) {
                $offenders[] = $file->getRelativePathname().' → '.$needle;
            }
        }
    }

    expect($offenders)->toBe([]);
});

it('a próbaidő vége lesz az első fizetős periódus kezdete', function () {
    // Máskülönben az első számla olyan periódusra szól, ami két héttel
    // rövidebb, mint amit mond — és a `(subscription_id, period_start)` pár a
    // számlázási futás idempotencia-kulcsa, tehát az eltérés végleges.
    Carbon::setTestNow(Carbon::parse('2026-03-01T10:00:00Z'));

    $subscription = $this->subscriptions->create($this->customerId, $this->versionId, 'HUF', trialDays: 14);

    Carbon::setTestNow(Carbon::parse('2026-03-15T10:00:01Z'));
    $this->subscriptions->endExpiredTrials();

    $activated = $this->subscriptions->find($subscription->id);

    expect($activated->currentPeriodStart->toDateString())->toBe('2026-03-15')
        ->and($activated->currentPeriodEnd->toDateString())->toBe('2026-04-15')
        ->and($activated->anchorAt->toDateString())->toBe('2026-03-15');
});

it('a lemondás visszavonja a függő ütemezett váltást', function () {
    // A lemondás és a váltás ugyanarra a határra esik. Az ütemezés végrehajtása
    // egy halott előfizetésen nyitna fázist — és a fázisból az M1.4-ben
    // számlasor lesz.
    $subscription = $this->subscriptions->create($this->customerId, $this->versionId, 'HUF');
    $this->subscriptions->transition($subscription->id, SubscriptionState::Active, 'fizetve');

    $second = $this->catalogue->draftVersion($this->planId);
    $this->catalogue->addPrice($second->id, $this->huf, 'month', PricingModel::Flat, Money::of(14_900, $this->huf));
    $this->catalogue->publish($second->id);

    $scheduleId = $this->subscriptions->scheduleChange($subscription->id, $second->id);

    $this->subscriptions->cancel($subscription->id, immediately: true, reason: 'vége');

    expect(DB::table('subscription_schedules')->where('id', $scheduleId)->value('revoked_at'))->not->toBeNull()
        ->and($this->subscriptions->applyDueSchedules())->toBe(0);
});

it('az állapotot elavult ismeret alapján nem írja felül', function () {
    // Egy webhook-szál `active`-ként olvassa, közben az admin lemondja, és a
    // webhook ráírná a `past_due`-t: a végállapotból kilépett előfizetés
    // ügyfele visszakapná a hozzáférést — a trigger sem venné észre, mert az
    // eseménysor megszületik.
    $subscription = $this->subscriptions->create($this->customerId, $this->versionId, 'HUF');
    $this->subscriptions->transition($subscription->id, SubscriptionState::Active, 'fizetve');

    // A verseny szimulálva: a sor állapota megváltozik a döntés után.
    $this->subscriptions->cancel($subscription->id, immediately: true, reason: 'lemondás');

    expect(fn () => $this->subscriptions->transition($subscription->id, SubscriptionState::PastDue, 'késői webhook'))
        ->toThrow(ForbiddenTransition::class);

    expect($this->subscriptions->find($subscription->id)->state)->toBe(SubscriptionState::Canceled);
});

it('a próbaidő alatt lemondott előfizetés a próbaidő végén ér véget', function () {
    // A vevő azt mondta, ne újítsuk meg — a próbaidő vége pedig pont az a
    // pillanat, amikor a számlázás elkezdődne. Korábban aktívvá vált egy
    // olyan periódusra, ami az ingyenes próbanapokat is tartalmazta: azt a
    // számlázási futás teljes áron kiszámlázta volna, és az arányosítás úgy
    // árazta, mintha azokra a napokra is fizetett volna.
    Carbon::setTestNow(Carbon::parse('2026-03-01T09:00:00Z'));

    $subscription = $this->subscriptions->create($this->customerId, $this->versionId, 'HUF', trialDays: 14);
    $this->subscriptions->cancel($subscription->id, immediately: false, reason: 'meggondolta');

    Carbon::setTestNow(Carbon::parse('2026-03-15T09:00:01Z'));

    expect($this->subscriptions->endExpiredTrials())->toBe(1);

    $ended = $this->subscriptions->find($subscription->id);

    expect($ended->state)->toBe(SubscriptionState::Canceled)
        // És nincs fizetett periódus, amit ki lehetne számlázni.
        ->and($ended->endedAt)->not->toBeNull();

    // A lemondási seprésnek már nincs mit tennie vele.
    Carbon::setTestNow(Carbon::parse('2026-04-01T09:00:01Z'));

    expect($this->subscriptions->endDueCancellations())->toBe(0);
});

it('a próbaidő vége és az újrahorgonyzás egyetlen írás', function () {
    // Külön írásként egy elbukó újrahorgonyzás aktív előfizetést hagyna a
    // próbaidő periódusán — és a következő sweep soha nem találná meg, mert
    // már nem trialing.
    Carbon::setTestNow(Carbon::parse('2026-03-01T09:00:00Z'));

    $subscription = $this->subscriptions->create($this->customerId, $this->versionId, 'HUF', trialDays: 14);

    Carbon::setTestNow(Carbon::parse('2026-03-15T09:00:01Z'));

    $events = DB::table('subscription_events')->count();
    $this->subscriptions->endExpiredTrials();

    $activated = $this->subscriptions->find($subscription->id);

    expect(DB::table('subscription_events')->count())->toBe($events + 1)
        ->and($activated->anchorAt->toDateString())->toBe('2026-03-15')
        ->and($activated->state)->toBe(SubscriptionState::Active);
});

it('a past_due-ból visszatérő előfizetés periódusa nem mozdul', function () {
    // Az újrahorgonyzás CSAK a próbaidőből kivezető úton jár. Minden
    // `→ active` átmenetre alkalmazva egy régen lejárt próbaidővel bíró,
    // ciklus közepén lévő előfizetés periódusa visszaállt volna a próbaidő
    // utáni hónapra — a határ elmozdul a vevő alatt, és a következő számla
    // egy olyan periódusról szól, amiről nincs megállapodás.
    Carbon::setTestNow(Carbon::parse('2026-03-01T00:00:00', 'Europe/Budapest'));

    $trial = $this->subscriptions->create($this->customerId, $this->versionId, 'HUF', trialDays: 14);

    Carbon::setTestNow(Carbon::parse('2026-03-15T00:00:00', 'Europe/Budapest'));
    $this->subscriptions->endExpiredTrials();

    // Két periódussal később a kártya elbukik, majd sikerül.
    Carbon::setTestNow(Carbon::parse('2026-05-20T00:00:00', 'Europe/Budapest'));
    $this->subscriptions->advancePeriod($trial->id);
    $before = $this->subscriptions->find($trial->id);

    $this->subscriptions->transition($trial->id, SubscriptionState::PastDue, 'kártya elutasítva');
    $recovered = $this->subscriptions->transition($trial->id, SubscriptionState::Active, 'újrapróbálkozás sikerült');

    expect($recovered->currentPeriodStart->toIso8601String())->toBe($before->currentPeriodStart->toIso8601String())
        ->and($recovered->currentPeriodEnd->toIso8601String())->toBe($before->currentPeriodEnd->toIso8601String());
});

it('számlázható periódus nem kezdődhet a próbaidő vége előtt — a DB fogja', function () {
    // Az alkalmazás mindhárom próbaidőből kivezető úton újrahorgonyoz. Ez az
    // a kényszer, ami miatt egy negyedik utat nem lehet véletlenül megírni —
    // migrációval vagy konzolszkripttel sem. Az átfedő periódus nem rossz
    // szám, hanem néma: az arányosítás beárazza az ingyenes napokat is, és az
    // eredmény továbbra is számnak látszik.
    Carbon::setTestNow(Carbon::parse('2026-03-01T09:00:00Z'));

    $trial = $this->subscriptions->create($this->customerId, $this->versionId, 'HUF', trialDays: 14);

    Carbon::setTestNow(Carbon::parse('2026-03-15T09:00:01Z'));
    $this->subscriptions->endExpiredTrials();

    expect(DB::table('subscriptions')->where('id', $trial->id)->value('state'))
        ->toBe(SubscriptionState::Active->value);

    // Az aktív előfizetés periódusát visszatolni a próbaidő elé: elutasítva.
    // Mentőpontról, mert egy elbukó statement a tesztet körülvevő tranzakciót
    // is használhatatlanná teszi, és akkor a hiba onnan látszana, nem innen.
    DB::statement('savepoint before_violation');

    expect(fn () => DB::table('subscriptions')->where('id', $trial->id)->update([
        'current_period_start' => Carbon::parse('2026-03-01T09:00:00Z'),
    ]))->toThrow(QueryException::class);

    DB::statement('rollback to savepoint before_violation');

    // És a sor érintetlen maradt.
    expect(Carbon::parse((string) DB::table('subscriptions')->where('id', $trial->id)->value('current_period_start'))
        ->greaterThanOrEqualTo(Carbon::parse('2026-03-14T23:00:00Z')))->toBeTrue();
});

it('a próbaidős előfizetés szüneteltethető — a kényszer nem áll az állapotgép útjába', function () {
    // Az első CHECK a mentesített állapotokat sorolta fel, és kifelejtette a
    // `paused`-ot: a `trialing → paused` átmenet — amit az állapotgép enged —
    // minden próbaidős előfizetésen nyers 500 lett, versenyhelyzet nélkül,
    // mindig. A kényszer mostantól azt a két állapotot nevezi meg, amiről
    // valóban szól, nem azokat, amiket átenged.
    Carbon::setTestNow(Carbon::parse('2026-03-01T09:00:00Z'));

    $trial = $this->subscriptions->create($this->customerId, $this->versionId, 'HUF', trialDays: 14);

    $paused = $this->subscriptions->transition($trial->id, SubscriptionState::Paused, 'a vevő kérte');

    expect($paused->state)->toBe(SubscriptionState::Paused);
});

it('a lemondott próbaidőt nem lehet aktiválni — 409, nem adatbázishiba', function () {
    // A Payments útja: beérkezik egy fizetés, és a kontraktuson aktiválni
    // próbálja. Egy próbaidő alatt lemondott előfizetésnél ez korábban a
    // CHECK kényszeren hasalt el, azaz 500-zal — pedig ez tiszta
    // domain-szabály: a vevő azt mondta, ne újítsuk meg.
    Carbon::setTestNow(Carbon::parse('2026-03-01T09:00:00Z'));

    $trial = $this->subscriptions->create($this->customerId, $this->versionId, 'HUF', trialDays: 14);
    $this->subscriptions->cancel($trial->id, immediately: false, reason: 'meggondolta');

    expect(fn () => $this->subscriptions->transition($trial->id, SubscriptionState::Active, 'első fizetés'))
        ->toThrow(ForbiddenTransition::class);
});

it('a próbaidő lezárását a rendszer írja alá, bármelyik úton történik', function () {
    // Az ötödik kör SHOULD-ja a kódban megvolt, de semmi nem állt rajta: a
    // `AuditActor::system()` visszaírása a hívó aktorra zöld készletet hagyott.
    // Egy ember neve egy döntés mellett, amit az óra hozott, hat hónappal
    // később megválaszolhatatlan kérdés.
    Carbon::setTestNow(Carbon::parse('2026-03-01T09:00:00Z'));

    $swept = $this->subscriptions->create($this->customerId, $this->versionId, 'HUF', trialDays: 14);
    $inRequest = $this->subscriptions->create($this->customerId, $this->versionId, 'HUF', trialDays: 14);
    $cancelled = $this->subscriptions->create($this->customerId, $this->versionId, 'HUF', trialDays: 14);
    $this->subscriptions->cancel($cancelled->id, immediately: false, reason: 'meggondolta');

    Carbon::setTestNow(Carbon::parse('2026-03-15T09:00:01Z'));

    // 1. a seprés útján
    $this->subscriptions->endExpiredTrials();

    // 2. és a kérésben, a görgetés előtti felzárkóztatással
    $this->subscriptions->advancePeriod($inRequest->id);

    foreach ([$swept->id, $inRequest->id, $cancelled->id] as $id) {
        $event = DB::table('subscription_events')
            ->where('subscription_id', $id)
            ->whereIn('reason', ['trial ended', 'cancelled during the trial, so no paid period begins'])
            ->first();

        expect($event)->not->toBeNull()
            ->and($event->actor_type)->toBe('system');
    }
});

it('a lemondott próbaidő visszavonása a seprés előtt is elutasít', function () {
    // A `resume()` a TÁROLT állapotot olvasta: a lejárt, fel nem sepert
    // próbaidőnél a `find()` szerint már `canceled` volt, a `resume()` mégis
    // lefutott és aktívvá tette — a seprés után viszont ugyanaz a hívás
    // `ForbiddenTransition`. A válasz attól függött, futott-e már a seprés.
    Carbon::setTestNow(Carbon::parse('2026-03-01T09:00:00Z'));

    $trial = $this->subscriptions->create($this->customerId, $this->versionId, 'HUF', trialDays: 14);
    $this->subscriptions->cancel($trial->id, immediately: false, reason: 'meggondolta');

    // A próbaidő lejárt, a seprés még nem futott.
    Carbon::setTestNow(Carbon::parse('2026-03-15T09:30:00Z'));

    expect($this->subscriptions->find($trial->id)->state)->toBe(SubscriptionState::Canceled)
        ->and(fn () => $this->subscriptions->resume($trial->id, 'mégis maradok'))
        ->toThrow(ForbiddenTransition::class);

    // És a seprés után ugyanaz a válasz.
    Carbon::setTestNow(Carbon::parse('2026-03-15T10:00:00Z'));
    $this->subscriptions->endExpiredTrials();

    expect(fn () => $this->subscriptions->resume($trial->id, 'mégis maradok'))
        ->toThrow(ForbiddenTransition::class);
});

it('a próbaidő alatt szüneteltetett előfizetés a szünet hosszával kapja vissza a próbanapjait', function () {
    // Az újrahorgonyzás a „honnan jövünk" állapotra volt kötve, tehát a
    // `paused → active` visszaúton elmaradt — és az `active` írás a CHECK
    // kényszerbe ütközött. Nem versenyhelyzet: MINDEN próbaidő alatt
    // szüneteltetett előfizetésen, mindig. És véglegesen: a próbaidő-seprés
    // csak `trialing` sorokat keres, tehát a sor soha többé nem aktiválható.
    Carbon::setTestNow(Carbon::parse('2026-03-01T09:00:00Z'));

    $trial = $this->subscriptions->create($this->customerId, $this->versionId, 'HUF', trialDays: 14);

    Carbon::setTestNow(Carbon::parse('2026-03-05T09:00:00Z'));
    $this->subscriptions->transition($trial->id, SubscriptionState::Paused, 'a vevő kérte');

    // Fél évvel később tér vissza. Tulajdonosi döntés (2026-09-13): a
    // szüneteltetés megállítja az órát — a próbaidőét is. Aki a próbaidő
    // negyedik napján szüneteltet, nem veszíti el a hátralévő tíz napot.
    Carbon::setTestNow(Carbon::parse('2026-09-01T09:00:00Z'));
    // Próbaidőbe tér vissza, nem aktívba: a próbaidő még tart, csak állt.
    $resumed = $this->subscriptions->transition($trial->id, SubscriptionState::Trialing, 'visszatért');

    expect($resumed->state)->toBe(SubscriptionState::Trialing)
        // A próbaidő vége a szünet hosszával tolódott: 03-05-től 09-01-ig 180
        // nap, tehát 03-15 + 180 nap.
        // Naptári napok a tenant zónájában: a próbaidő vége helyi napszaka
        // marad meg, tehát UTC-ben az óraátállítás egy órát mozdít rajta.
        ->and($resumed->trialEnd?->copy()->setTimezone('Europe/Budapest')->toDateTimeString())
        ->toBe(Carbon::parse('2026-03-15T09:00:00Z')->setTimezone('Europe/Budapest')
            ->addDays(180)->toDateTimeString())
        // És a periódus kezdete nem mozdult: a szünet előtti napok megvoltak.
        ->and($resumed->currentPeriodStart->toIso8601String())
        ->toBe(Carbon::parse('2026-03-01T09:00:00Z')->toIso8601String());
});

it('a ciklus közepén szüneteltetett előfizetés periódusa a szünet hosszával tolódik', function () {
    // A másik oldal: egy régen lejárt próbaidejű, fizetett periódusban lévő
    // előfizetés visszatérésekor a határ marad, ahol volt. Az újrahorgonyzás
    // itt a vevő alól mozdítaná el a fordulónapot.
    Carbon::setTestNow(Carbon::parse('2026-03-01T09:00:00Z'));

    $trial = $this->subscriptions->create($this->customerId, $this->versionId, 'HUF', trialDays: 14);

    Carbon::setTestNow(Carbon::parse('2026-03-15T09:00:01Z'));
    $this->subscriptions->endExpiredTrials();

    Carbon::setTestNow(Carbon::parse('2026-03-20T09:00:00Z'));
    $before = $this->subscriptions->find($trial->id);
    $this->subscriptions->transition($trial->id, SubscriptionState::Paused, 'szünet');

    Carbon::setTestNow(Carbon::parse('2026-03-25T09:00:00Z'));
    $resumed = $this->subscriptions->transition($trial->id, SubscriptionState::Active, 'vissza');

    // A kezdete nem: azok a napok le lettek szolgálva. A vége igen, öt nappal.
    expect($resumed->currentPeriodStart->toIso8601String())->toBe($before->currentPeriodStart->toIso8601String())
        ->and($resumed->currentPeriodEnd->equalTo($before->currentPeriodEnd->copy()->addDays(5)))->toBeTrue();
});

it('a próbaidőn belül visszatérő előfizetés a szünet hosszával kapja vissza a napjait', function () {
    // A hetedik kör javítása a „fél éve visszatérő" esetet fedte le. Aki öt
    // nap múlva tér vissza — még a próbaidőn belül —, annál a „MOST kezd
    // fizetni" horgony a próbaidő ELÉ tette a periódust, amit a saját CHECK
    // kényszerünk elutasított: determinisztikus 500, és a sor a próbaidő
    // végéig beragadt, mert a próbaidő-seprés csak `trialing` sorokat keres.
    // A pénzügyi fele ugyanilyen valós: a vevő elvesztette volna a még meg
    // sem kezdett próbanapjait.
    Carbon::setTestNow(Carbon::parse('2026-03-01T09:00:00Z'));

    $trial = $this->subscriptions->create($this->customerId, $this->versionId, 'HUF', trialDays: 14);
    $trialEnd = $this->subscriptions->find($trial->id)->trialEnd;

    Carbon::setTestNow(Carbon::parse('2026-03-05T09:00:00Z'));
    $this->subscriptions->transition($trial->id, SubscriptionState::Paused, 'szünet');

    // Öt nap múlva, még a próbaidőn belül.
    Carbon::setTestNow(Carbon::parse('2026-03-10T09:00:00Z'));
    $resumed = $this->subscriptions->transition($trial->id, SubscriptionState::Trialing, 'vissza');

    // Öt nap szünet: a próbaidő vége öt nappal tolódik, tehát a hátralévő
    // napok tényleg megmaradnak, nem csak papíron.
    expect($resumed->state)->toBe(SubscriptionState::Trialing)
        ->and($resumed->trialEnd?->copy()->setTimezone('Europe/Budapest')->toDateTimeString())
        ->toBe($trialEnd->copy()->setTimezone('Europe/Budapest')->addDays(5)->toDateTimeString());
});

it('a ciklus közepén, fél éve szünetelő előfizetés a szünet hosszával tolt periódust kap', function () {
    // A `current_period_end` fél évvel a múltban maradt, és az
    // `advancePeriod()` egyesével végiggörgette volna a szünetelésben töltött
    // hónapokat — az M1.4-től mindegyik egy számlázható periódus. A
    // HUMAN-QUEUE #17 szerint a visszatérő előfizetés MOST kezd fizetni; ez
    // eddig csak a próbaidős ágon teljesült.
    Carbon::setTestNow(Carbon::parse('2026-03-01T09:00:00Z'));

    $subscription = $this->subscriptions->create($this->customerId, $this->versionId, 'HUF');
    $this->subscriptions->transition($subscription->id, SubscriptionState::Active, 'fizetve');

    Carbon::setTestNow(Carbon::parse('2026-03-10T09:00:00Z'));
    $this->subscriptions->transition($subscription->id, SubscriptionState::Paused, 'szünet');

    Carbon::setTestNow(Carbon::parse('2026-09-01T09:00:00Z'));
    $resumed = $this->subscriptions->transition($subscription->id, SubscriptionState::Active, 'vissza');

    // Nem friss periódus: a régi tolódik. A március 1–10 közötti napokat
    // leszolgáltuk, azokat nem adjuk vissza, de nem is számlázzuk kétszer.
    // 03-10-től 09-01-ig 175 nap.
    // A hosszabbítás naptári napokban történik a tenant zónájában, tehát a
    // fordulónap helyi napszaka marad meg az óraátállításon át — ugyanúgy,
    // ahogy minden más határnál. UTC-ben ez egy órás elmozdulásnak látszik,
    // és a naiv UTC-s várakozás itt a hibás, nem a kód.
    $local = fn (Carbon $moment): string => $moment->copy()->setTimezone('Europe/Budapest')->toDateTimeString();

    expect($resumed->currentPeriodStart->toIso8601String())
        ->toBe(Carbon::parse('2026-03-01T09:00:00Z')->toIso8601String())
        ->and($local($resumed->currentPeriodEnd))->toBe('2026-09-23 10:00:00')
        ->and($local(Carbon::parse('2026-04-01T09:00:00Z')))->toBe('2026-04-01 11:00:00');
});

it('a kódolt indoklás minden írónál azt mondja, ami történt', function () {
    // Öt helyen íródik `reason_code`, és eddig egyetlenegy volt mérve. A
    // többi négy mutációja — a létrehozás `migration`-nek, az átmenet
    // `correction`-nek, a periódusvégi lemondás `system`-nek — túlélte a
    // teljes készletet. Egy append-only táblában a hamis kód örökre hamis.
    Carbon::setTestNow(Carbon::parse('2026-03-01T09:00:00Z'));

    $subscription = $this->subscriptions->create($this->customerId, $this->versionId, 'HUF');

    expect(DB::table('subscription_events')->where('subscription_id', $subscription->id)->value('reason_code'))
        ->toBe('system');

    $this->subscriptions->transition($subscription->id, SubscriptionState::Active, 'fizetve');

    $activated = DB::table('subscription_events')
        ->where('subscription_id', $subscription->id)
        ->where('to_state', 'active')
        ->first();

    // A rendszer mozdította: a hívó egy saját literált adott, nem egy ember
    // szavait.
    expect($activated->reason_code)->toBe('system')
        ->and($activated->note)->toBeNull();

    // A vevő kérte — és a szavai a megjegyzésbe mennek, nem a megőrzés
    // nélküli oszlopba.
    $this->subscriptions->cancel($subscription->id, immediately: false, reason: 'Kovács Anna telefonon kérte');

    $cancelled = DB::table('subscription_events')
        ->where('subscription_id', $subscription->id)
        ->orderByDesc('sequence')
        ->first();

    expect($cancelled->reason_code)->toBe('customer_request')
        ->and($cancelled->note)->toBe('Kovács Anna telefonon kérte')
        ->and($cancelled->reason)->not->toContain('Kovács Anna');

    // És az azonnali lemondás ugyanígy — ez az az ág, ami eddig kimaradt.
    $other = $this->subscriptions->create($this->customerId, $this->versionId, 'HUF');
    $this->subscriptions->transition($other->id, SubscriptionState::Active, 'fizetve');
    $this->subscriptions->cancel($other->id, immediately: true, reason: 'Nagy Béla levélben mondta fel');

    $immediate = DB::table('subscription_events')
        ->where('subscription_id', $other->id)
        ->orderByDesc('sequence')
        ->first();

    expect($immediate->reason_code)->toBe('customer_request')
        ->and($immediate->note)->toBe('Nagy Béla levélben mondta fel')
        ->and($immediate->reason)->not->toContain('Nagy Béla');

    // Sem az outboxra, sem az auditba.
    foreach (DB::table('outbox_events')->pluck('payload') as $payload) {
        expect((string) $payload)->not->toContain('Nagy Béla')->not->toContain('Kovács Anna');
    }

    foreach (DB::table('audit_logs')->pluck('changes') as $changes) {
        expect((string) $changes)->not->toContain('Nagy Béla')->not->toContain('Kovács Anna');
    }
});
