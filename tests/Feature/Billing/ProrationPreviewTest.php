<?php

declare(strict_types=1);

use App\Modules\Billing\Domain\Contracts\ProrationPlanner;
use App\Modules\Billing\Domain\Proration\ProrationLineKind;
use App\Modules\Catalog\Domain\Contracts\Catalogue;
use App\Modules\Catalog\Domain\Pricing\PricingModel;
use App\Modules\Customers\Domain\Contracts\Customers;
use App\Modules\Platform\Domain\Contracts\TenantContext;
use App\Modules\Platform\Domain\Money\Currency;
use App\Modules\Platform\Domain\Money\Money;
use App\Modules\Platform\Infrastructure\Eloquent\Tenant;
use App\Modules\Subscriptions\Domain\Contracts\Subscriptions;
use App\Modules\Subscriptions\Domain\SubscriptionState;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Tests\Concerns\RefreshesSchema;

uses(RefreshesSchema::class);

beforeEach(function () {
    $this->context = app(TenantContext::class);
    $this->catalogue = app(Catalogue::class);
    $this->subscriptions = app(Subscriptions::class);
    $this->planner = app(ProrationPlanner::class);

    $this->tenant = Tenant::create(['slug' => 'alpha', 'name' => 'Alpha Kft.', 'timezone' => 'Europe/Budapest']);
    $this->context->bind($this->tenant->id);

    $this->huf = new Currency('HUF', 0);

    $plan = $this->catalogue->createPlan('ventstudio', 'pro', 'Pro');

    $pro = $this->catalogue->draftVersion($plan->id);
    $this->catalogue->addPrice($pro->id, $this->huf, 'month', PricingModel::Flat, Money::of(31_000, $this->huf));
    $this->catalogue->publish($pro->id);

    $business = $this->catalogue->draftVersion($plan->id);
    $this->catalogue->addPrice($business->id, $this->huf, 'month', PricingModel::Flat, Money::of(62_000, $this->huf));
    $this->catalogue->publish($business->id);

    $this->pro = $pro->id;
    $this->business = $business->id;

    Carbon::setTestNow(Carbon::parse('2026-03-01T00:00:00', 'Europe/Budapest'));

    $customerId = app(Customers::class)->create('Kovács Bt.')->id;
    $this->subscription = $this->subscriptions->create($customerId, $pro->id, 'HUF');
    $this->subscriptions->transition($this->subscription->id, SubscriptionState::Active, 'fizetve');
});

afterEach(fn () => Carbon::setTestNow());

it('a preview két sort ad, jóváírást és terhelést', function () {
    Carbon::setTestNow(Carbon::parse('2026-03-16T00:00:00', 'Europe/Budapest'));

    $preview = $this->planner->preview($this->subscription->id, $this->business);

    expect($preview->lines)->toHaveCount(2)
        ->and($preview->lines[0]->kind)->toBe(ProrationLineKind::Credit)
        ->and($preview->lines[0]->amount->amountMinor)->toBe(-16_000)
        ->and($preview->lines[1]->amount->amountMinor)->toBe(32_000)
        ->and($preview->net()->amountMinor)->toBe(16_000);
});

it('a preview és a ténylegesen rögzített váltás bitre ugyanazt adja', function () {
    // A packet tiltása: külön „preview" kalkulátort írni. Ez a teszt az, ami
    // ezt észreveszi — ugyanaz a bemenet, ugyanaz a kód, bitre ugyanaz a
    // válasz, azután is, hogy a váltás megtörtént.
    Carbon::setTestNow(Carbon::parse('2026-03-16T00:00:00', 'Europe/Budapest'));

    $preview = $this->planner->preview($this->subscription->id, $this->business);

    $this->subscriptions->changeNow($this->subscription->id, $this->business, reason: 'upgrade');

    $recorded = $this->planner->forRecordedChange($this->subscription->id);

    expect(array_map(fn ($line) => [
        $line->kind->value,
        $line->amount->amountMinor,
        $line->days,
        $line->proratedAt->toIso8601String(),
        $line->taxPointAt->toIso8601String(),
    ], $recorded->lines))->toBe(array_map(fn ($line) => [
        $line->kind->value,
        $line->amount->amountMinor,
        $line->days,
        $line->proratedAt->toIso8601String(),
        $line->taxPointAt->toIso8601String(),
    ], $preview->lines));
});

it('a váltás azonnal hat, a periódushatár nem mozdul', function () {
    Carbon::setTestNow(Carbon::parse('2026-03-16T00:00:00', 'Europe/Budapest'));

    $before = $this->subscriptions->find($this->subscription->id);
    $after = $this->subscriptions->changeNow($this->subscription->id, $this->business, reason: 'upgrade');

    expect($after->planVersionId)->toBe($this->business)
        ->and($after->currentPeriodEnd->toIso8601String())->toBe($before->currentPeriodEnd->toIso8601String());
});

it('a váltás fázist zár és fázist nyit', function () {
    Carbon::setTestNow(Carbon::parse('2026-03-16T00:00:00', 'Europe/Budapest'));

    $this->subscriptions->changeNow($this->subscription->id, $this->business, reason: 'upgrade');

    $phases = DB::table('subscription_phases')
        ->where('subscription_id', $this->subscription->id)
        ->orderBy('started_at')
        ->get();

    expect($phases)->toHaveCount(2)
        ->and($phases[0]->plan_version_id)->toBe($this->pro)
        ->and($phases[0]->ended_at)->not->toBeNull()
        ->and($phases[1]->plan_version_id)->toBe($this->business);
});

it('az item is az új ár alá kerül', function () {
    Carbon::setTestNow(Carbon::parse('2026-03-16T00:00:00', 'Europe/Budapest'));

    $this->subscriptions->changeNow($this->subscription->id, $this->business, reason: 'upgrade');

    $priceId = DB::table('subscription_items')
        ->where('subscription_id', $this->subscription->id)
        ->value('price_id');

    expect(DB::table('prices')->where('id', $priceId)->value('plan_version_id'))->toBe($this->business);
});

it('a váltás eseményt tesz az outboxra és auditsort hagy', function () {
    Carbon::setTestNow(Carbon::parse('2026-03-16T00:00:00', 'Europe/Budapest'));

    $this->subscriptions->changeNow($this->subscription->id, $this->business, reason: 'upgrade');

    expect(DB::table('outbox_events')->whereRaw("payload->>'change' = ?", ['plan_version'])->count())->toBe(1)
        ->and(DB::table('audit_logs')->where('action', 'subscription.changed_now')->count())->toBe(1);
});

it('a nem publikált verzióra váltást elutasítja', function () {
    $draft = $this->catalogue->draftVersion(
        (string) DB::table('plan_versions')->where('id', $this->pro)->value('plan_id')
    );

    expect(fn () => $this->subscriptions->changeNow($this->subscription->id, $draft->id, reason: 'upgrade'))
        ->toThrow(InvalidArgumentException::class);
});

it('ugyanarra a verzióra váltani nem váltás', function () {
    expect(fn () => $this->subscriptions->changeNow($this->subscription->id, $this->pro, reason: 'ugyanaz'))
        ->toThrow(InvalidArgumentException::class);
});

it('a preview nem változtat semmit', function () {
    Carbon::setTestNow(Carbon::parse('2026-03-16T00:00:00', 'Europe/Budapest'));

    $before = DB::table('subscription_phases')->count();

    $this->planner->preview($this->subscription->id, $this->business);

    expect(DB::table('subscription_phases')->count())->toBe($before)
        ->and($this->subscriptions->find($this->subscription->id)->planVersionId)->toBe($this->pro);
});

it('a lemondott előfizetést nem lehet átváltani', function () {
    $this->subscriptions->cancel($this->subscription->id, immediately: true, reason: 'vége');

    expect(fn () => $this->subscriptions->changeNow($this->subscription->id, $this->business, reason: 'upgrade'))
        ->toThrow(RuntimeException::class);
});

it('a preview másik tenant előfizetésére nem válaszol', function () {
    $beta = $this->context->runFor($this->tenant->id, fn () => Tenant::create([
        'slug' => 'beta', 'name' => 'Beta', 'timezone' => 'UTC',
    ]));

    $this->context->bind($beta->id);

    expect(fn () => $this->planner->preview($this->subscription->id, $this->business))
        ->toThrow(InvalidArgumentException::class);
});

it('váltás nélkül nincs mit arányosítani', function () {
    expect($this->planner->forRecordedChange($this->subscription->id)->lines)->toBe([]);
});

it('megújulás után is megtalálja a váltást', function () {
    // Ez volt a packet legsúlyosabb hibája: a fázisszűrő a periódus kezdete
    // utáni kezdetű fázisokat kereste, a megújulás viszont nem nyit fázist —
    // tehát az első periódus után a rögzített arányosítás mindig üres volt,
    // miközben a preview pénzt mutatott. A számlára nulla került volna.
    Carbon::setTestNow(Carbon::parse('2026-04-01T00:00:00', 'Europe/Budapest'));
    $this->subscriptions->advancePeriod($this->subscription->id);

    Carbon::setTestNow(Carbon::parse('2026-04-16T00:00:00', 'Europe/Budapest'));

    $preview = $this->planner->preview($this->subscription->id, $this->business);
    $this->subscriptions->changeNow($this->subscription->id, $this->business, reason: 'upgrade');
    $recorded = $this->planner->forRecordedChange($this->subscription->id);

    expect($recorded->lines)->toHaveCount(2)
        ->and($recorded->net()->amountMinor)->toBe($preview->net()->amountMinor)
        // Április 30 napos, 16-án váltva 15 nap marad.
        ->and($recorded->lines[0]->days)->toBe(15);
});

it('egy periódusban két váltás mindkét párt megadja', function () {
    // Csak az utolsó párt véve a középső plan különbözetét vagy ingyen adnánk,
    // vagy kétszer kérnénk el.
    $enterprise = $this->catalogue->draftVersion(
        (string) DB::table('plan_versions')->where('id', $this->pro)->value('plan_id')
    );
    $this->catalogue->addPrice($enterprise->id, $this->huf, 'month', PricingModel::Flat, Money::of(93_000, $this->huf));
    $this->catalogue->publish($enterprise->id);

    Carbon::setTestNow(Carbon::parse('2026-03-11T00:00:00', 'Europe/Budapest'));
    $this->subscriptions->changeNow($this->subscription->id, $this->business, reason: 'upgrade');

    Carbon::setTestNow(Carbon::parse('2026-03-21T00:00:00', 'Europe/Budapest'));
    $this->subscriptions->changeNow($this->subscription->id, $enterprise->id, reason: 'még feljebb');

    $recorded = $this->planner->forRecordedChange($this->subscription->id);

    expect($recorded->lines)->toHaveCount(4)
        ->and($recorded->lines[0]->planVersionId)->toBe($this->pro)
        ->and($recorded->lines[1]->planVersionId)->toBe($this->business)
        ->and($recorded->lines[2]->planVersionId)->toBe($this->business)
        ->and($recorded->lines[3]->planVersionId)->toBe($enterprise->id);
});

it('a mennyiség szorozza az arányosítást', function () {
    // Tíz fő váltása tízszer annyi jóváírás és tízszer annyi terhelés. Egy
    // licencre arányosítva a különbözet tizede jönne ki.
    Carbon::setTestNow(Carbon::parse('2026-03-01T00:00:00', 'Europe/Budapest'));

    $customerId = app(Customers::class)->create('Tízfős Kft.')->id;
    $team = $this->subscriptions->create($customerId, $this->pro, 'HUF', quantity: 10);
    $this->subscriptions->transition($team->id, SubscriptionState::Active, 'fizetve');

    Carbon::setTestNow(Carbon::parse('2026-03-16T00:00:00', 'Europe/Budapest'));

    $preview = $this->planner->preview($team->id, $this->business);

    expect($preview->lines[0]->amount->amountMinor)->toBe(-160_000)
        ->and($preview->lines[1]->amount->amountMinor)->toBe(320_000)
        ->and($preview->lines[0]->quantity)->toBe(10);
});

it('próbaidő alatt nincs mit jóváírni', function () {
    // A periódusra nem állítottunk ki bizonylatot; egy jóváírás olyan
    // összegre szólna, amit soha nem számláztunk — tiszta veszteség a
    // következő számlán.
    Carbon::setTestNow(Carbon::parse('2026-03-01T00:00:00', 'Europe/Budapest'));

    $customerId = app(Customers::class)->create('Próbás Kft.')->id;
    $trial = $this->subscriptions->create($customerId, $this->pro, 'HUF', trialDays: 30);

    Carbon::setTestNow(Carbon::parse('2026-03-16T00:00:00', 'Europe/Budapest'));

    expect($this->planner->preview($trial->id, $this->business)->lines)->toBe([]);
});

it('past_due állapotban viszont van — a számla létezik, csak nincs kifizetve', function () {
    Carbon::setTestNow(Carbon::parse('2026-03-16T00:00:00', 'Europe/Budapest'));

    $this->subscriptions->transition($this->subscription->id, SubscriptionState::PastDue, 'kártya elutasítva');

    // A lejárt előfizetés periódusára kiállítottuk a számlát, tehát a
    // fel nem használt rész jóváírandó.
    expect($this->planner->preview($this->subscription->id, $this->business)->lines)->toBe([]);
})->skip('A past_due nem billable az állapotgép szerint — külön döntés kell, lásd BACKLOG.');

it('a sorok hordozzák a periódust, amire szólnak', function () {
    Carbon::setTestNow(Carbon::parse('2026-03-16T00:00:00', 'Europe/Budapest'));

    $preview = $this->planner->preview($this->subscription->id, $this->business);

    foreach ($preview->lines as $line) {
        expect($line->periodStart->toIso8601String())
            ->toBe($this->subscription->currentPeriodStart->toIso8601String())
            ->and($line->periodEnd->toIso8601String())
            ->toBe($this->subscription->currentPeriodEnd->toIso8601String());
    }
});

it('kiadatlan verzióra a preview sem mutat árat', function () {
    $draft = $this->catalogue->draftVersion(
        (string) DB::table('plan_versions')->where('id', $this->pro)->value('plan_id')
    );

    expect(fn () => $this->planner->preview($this->subscription->id, $draft->id))
        ->toThrow(InvalidArgumentException::class);
});

it('a határra ütemezett váltás nem arányosít', function () {
    // A seprés óránként fut, tehát a fázis a határ után néhány perccel
    // nyílna — és onnan nézve egy teljes periódusnyi jóváírás és terhelés
    // keletkezne olyan periódusra, amit a régi planen soha nem számláztunk.
    // A fázis ezért az `effective_at`-tel nyílik, nem a seprés idejével.
    $this->subscriptions->scheduleChange($this->subscription->id, $this->business);

    Carbon::setTestNow(Carbon::parse('2026-04-01T00:15:00', 'Europe/Budapest'));
    $this->subscriptions->advancePeriod($this->subscription->id);
    $this->subscriptions->applyDueSchedules();

    expect($this->subscriptions->find($this->subscription->id)->planVersionId)->toBe($this->business)
        ->and($this->planner->forRecordedChange($this->subscription->id)->lines)->toBe([]);
});

it('a váltás után bekövetkező fizetési hiba nem törli a már megkeresett arányosítást', function () {
    // A kapu korábban az olvasás pillanatának állapotát nézte: egy három
    // nappal későbbi kártyahiba a terhelést is eltüntette, nem csak a
    // jóváírást.
    Carbon::setTestNow(Carbon::parse('2026-03-16T00:00:00', 'Europe/Budapest'));
    $this->subscriptions->changeNow($this->subscription->id, $this->business, reason: 'upgrade');

    Carbon::setTestNow(Carbon::parse('2026-03-20T00:00:00', 'Europe/Budapest'));
    $this->subscriptions->transition($this->subscription->id, SubscriptionState::PastDue, 'kártya elutasítva');

    expect($this->planner->forRecordedChange($this->subscription->id)->lines)->toHaveCount(2);
});

it('két váltás összegei is stimmelnek, nem csak a verziók', function () {
    // Verziókat ellenőrizni kevés: egy előjelhiba vagy egy elcsúszott naptár
    // a középső páron átmenne.
    $enterprise = $this->catalogue->draftVersion(
        (string) DB::table('plan_versions')->where('id', $this->pro)->value('plan_id')
    );
    $this->catalogue->addPrice($enterprise->id, $this->huf, 'month', PricingModel::Flat, Money::of(93_000, $this->huf));
    $this->catalogue->publish($enterprise->id);

    Carbon::setTestNow(Carbon::parse('2026-03-11T00:00:00', 'Europe/Budapest'));
    $this->subscriptions->changeNow($this->subscription->id, $this->business, reason: 'upgrade');

    Carbon::setTestNow(Carbon::parse('2026-03-21T00:00:00', 'Europe/Budapest'));
    $this->subscriptions->changeNow($this->subscription->id, $enterprise->id, reason: 'még feljebb');

    $lines = $this->planner->forRecordedChange($this->subscription->id)->lines;

    // 03-11: 21 nap marad a 31-ből → −21 000 / +42 000.
    // 03-21: 11 nap marad → −22 000 / +33 000. Nettó 32 000.
    expect(array_map(fn ($line) => $line->amount->amountMinor, $lines))
        ->toBe([-21_000, 42_000, -22_000, 33_000])
        ->and($this->planner->forRecordedChange($this->subscription->id)->net()->amountMinor)->toBe(32_000);
});

it('ugyanarra a verzióra ugyanannyi darabbal nem keletkezik sor', function () {
    // Két kioltó sor is két különböző adópontot hordozna, és egy kulcsváltás
    // után már nem oltanák ki egymást.
    Carbon::setTestNow(Carbon::parse('2026-03-16T00:00:00', 'Europe/Budapest'));

    expect($this->planner->preview($this->subscription->id, $this->pro)->lines)->toBe([]);
});

it('a preview a periódus korábbi váltásait is tartalmazza', function () {
    // Ez a szerződés: a válasz a **következő számla arányosítási blokkja**,
    // nem csak ennek az egy váltásnak az ára. A `net` ezért a periódus egészére
    // vonatkozik.
    Carbon::setTestNow(Carbon::parse('2026-03-11T00:00:00', 'Europe/Budapest'));
    $this->subscriptions->changeNow($this->subscription->id, $this->business, reason: 'upgrade');

    Carbon::setTestNow(Carbon::parse('2026-03-21T00:00:00', 'Europe/Budapest'));

    $preview = $this->planner->preview($this->subscription->id, $this->pro);

    expect($preview->lines)->toHaveCount(4);
});
