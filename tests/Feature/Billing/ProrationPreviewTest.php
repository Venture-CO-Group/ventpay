<?php

declare(strict_types=1);

use App\Modules\Billing\Domain\Contracts\ProrationPlanner;
use App\Modules\Billing\Domain\Proration\PeriodNotOnBoundary;
use App\Modules\Billing\Domain\Proration\ProrationLineKind;
use App\Modules\Catalog\Domain\Contracts\Catalogue;
use App\Modules\Catalog\Domain\Pricing\NotProratableByDay;
use App\Modules\Catalog\Domain\Pricing\PriceDefinition;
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
use App\Modules\Subscriptions\Domain\Period;
use App\Modules\Subscriptions\Domain\PeriodNotCurrent;
use App\Modules\Subscriptions\Domain\SubscriptionState;
use Illuminate\Database\QueryException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Concerns\RefreshesSchema;

uses(RefreshesSchema::class);

beforeEach(function () {
    $this->context = app(TenantContext::class);
    $this->catalogue = app(Catalogue::class);
    $this->subscriptions = app(Subscriptions::class);
    $this->planner = app(ProrationPlanner::class);

    $this->tenant = Tenant::create(['slug' => 'alpha', 'name' => 'Alpha Kft.', 'timezone' => 'Europe/Budapest']);
    $this->context->bind($this->tenant->id, Mode::Test);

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

/**
 * Per-unit versions of the Pro and Business amounts (31 000 / 62 000 HUF a
 * seat), on the same plan: a flat price carries no seats since v1.34.1
 * (HUMAN-QUEUE #172), so the tests about seats multiplying proration run here.
 *
 * @return array{string, string}
 */
function seat_priced_versions(string $proVersionId): array
{
    $catalogue = app(Catalogue::class);
    $huf = new Currency('HUF', 0);
    $planId = (string) DB::table('plan_versions')->where('id', $proVersionId)->value('plan_id');
    $ids = [];

    foreach ([31_000, 62_000] as $amount) {
        $version = $catalogue->draftVersion($planId);
        $catalogue->addPrice($version->id, $huf, 'month', PricingModel::PerUnit, Money::of($amount, $huf));
        $catalogue->publish($version->id);
        $ids[] = $version->id;
    }

    return $ids;
}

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

    $this->subscriptions->changeNow($this->subscription->id, $this->business, reason: ChangeReason::Upgrade);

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
    $after = $this->subscriptions->changeNow($this->subscription->id, $this->business, reason: ChangeReason::Upgrade);

    expect($after->planVersionId)->toBe($this->business)
        ->and($after->currentPeriodEnd->toIso8601String())->toBe($before->currentPeriodEnd->toIso8601String());
});

it('a váltás fázist zár és fázist nyit', function () {
    Carbon::setTestNow(Carbon::parse('2026-03-16T00:00:00', 'Europe/Budapest'));

    $this->subscriptions->changeNow($this->subscription->id, $this->business, reason: ChangeReason::Upgrade);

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

    $this->subscriptions->changeNow($this->subscription->id, $this->business, reason: ChangeReason::Upgrade);

    $priceId = DB::table('subscription_items')
        ->where('subscription_id', $this->subscription->id)
        ->value('price_id');

    // Az összeget, a devizát és az intervallumot is: egy plan verzió több
    // árat hordozhat (deviza × intervallum), tehát a verzióazonosító
    // önmagában zöld maradna akkor is, ha a `priceFor()` egy éves árat
    // választana egy havi előfizetéshez.
    $price = DB::table('prices')->where('id', $priceId)->first();

    expect($price->plan_version_id)->toBe($this->business)
        ->and((int) $price->amount_minor)->toBe(62_000)
        ->and($price->currency)->toBe('HUF')
        ->and($price->billing_interval)->toBe('month')
        ->and((int) $price->interval_count)->toBe(1);
});

it('a váltás eseményt tesz az outboxra és auditsort hagy', function () {
    Carbon::setTestNow(Carbon::parse('2026-03-16T00:00:00', 'Europe/Budapest'));

    $this->subscriptions->changeNow($this->subscription->id, $this->business, reason: ChangeReason::Upgrade);

    expect(DB::table('outbox_events')->whereRaw("payload->>'change' = ?", ['plan_version'])->count())->toBe(1)
        ->and(DB::table('audit_logs')->where('action', 'subscription.changed_now')->count())->toBe(1);
});

it('a nem publikált verzióra váltást elutasítja', function () {
    $draft = $this->catalogue->draftVersion(
        (string) DB::table('plan_versions')->where('id', $this->pro)->value('plan_id')
    );

    expect(fn () => $this->subscriptions->changeNow($this->subscription->id, $draft->id, reason: ChangeReason::Upgrade))
        ->toThrow(InvalidArgumentException::class);
});

it('ugyanarra a verzióra váltani nem váltás', function () {
    expect(fn () => $this->subscriptions->changeNow($this->subscription->id, $this->pro, reason: ChangeReason::CustomerRequest))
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
    $this->subscriptions->cancel($this->subscription->id, immediately: true, reason: 'a vevő felmondott');

    expect(fn () => $this->subscriptions->changeNow($this->subscription->id, $this->business, reason: ChangeReason::Upgrade))
        ->toThrow(RuntimeException::class);
});

it('a preview másik tenant előfizetésére nem válaszol', function () {
    $beta = $this->context->runFor($this->tenant->id, fn () => Tenant::create([
        'slug' => 'beta', 'name' => 'Beta', 'timezone' => 'UTC',
    ]), Mode::Test);

    $this->context->bind($beta->id, Mode::Test);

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
    $this->subscriptions->changeNow($this->subscription->id, $this->business, reason: ChangeReason::Upgrade);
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
    $this->subscriptions->changeNow($this->subscription->id, $this->business, reason: ChangeReason::Upgrade);

    Carbon::setTestNow(Carbon::parse('2026-03-21T00:00:00', 'Europe/Budapest'));
    $this->subscriptions->changeNow($this->subscription->id, $enterprise->id, reason: ChangeReason::CustomerRequest);

    $recorded = $this->planner->forRecordedChange($this->subscription->id);

    expect($recorded->lines)->toHaveCount(4)
        ->and($recorded->lines[0]->planVersionId)->toBe($this->pro)
        ->and($recorded->lines[1]->planVersionId)->toBe($this->business)
        ->and($recorded->lines[2]->planVersionId)->toBe($this->business)
        ->and($recorded->lines[3]->planVersionId)->toBe($enterprise->id);
});

it('a mennyiség szorozza az arányosítást', function () {
    // Férőhelyes árakon (v1.34.1, HUMAN-QUEUE #172): flat ár nem hordoz
    // darabszámot, és a darabszám nem szorozza. Ugyanazok az összegek.
    [$seatPro, $seatBusiness] = seat_priced_versions($this->pro);

    // Tíz fő váltása tízszer annyi jóváírás és tízszer annyi terhelés. Egy
    // licencre arányosítva a különbözet tizede jönne ki.
    Carbon::setTestNow(Carbon::parse('2026-03-01T00:00:00', 'Europe/Budapest'));

    $customerId = app(Customers::class)->create('Tízfős Kft.')->id;
    $team = $this->subscriptions->create($customerId, $seatPro, 'HUF', quantity: 10);
    $this->subscriptions->transition($team->id, SubscriptionState::Active, 'fizetve');

    Carbon::setTestNow(Carbon::parse('2026-03-16T00:00:00', 'Europe/Budapest'));

    $preview = $this->planner->preview($team->id, $seatBusiness);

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
    // A kérdés az előző körben nyitva maradt, mert a kapu a `isBillable()`-t
    // olvasta, és a `past_due` az állapotgép szerint nem billable. A kapu
    // azóta nem az állapotot nézi, hanem azt, hogy a periódust számlázzuk-e —
    // és a `past_due` periódusára a bizonylat kiállt, csak nincs kifizetve.
    // Arányosítani tehát kell: különben egy lejárt kártya egyben azt is
    // jelentené, hogy a vevő ingyen marad a drágább planen.
    Carbon::setTestNow(Carbon::parse('2026-03-16T00:00:00', 'Europe/Budapest'));

    $this->subscriptions->transition($this->subscription->id, SubscriptionState::PastDue, 'kártya elutasítva');

    expect(array_map(
        fn ($line) => $line->amount->amountMinor,
        $this->planner->preview($this->subscription->id, $this->business)->lines
    ))->toBe([-16_000, 32_000]);
});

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
    $this->subscriptions->changeNow($this->subscription->id, $this->business, reason: ChangeReason::Upgrade);

    Carbon::setTestNow(Carbon::parse('2026-03-20T00:00:00', 'Europe/Budapest'));
    $this->subscriptions->transition($this->subscription->id, SubscriptionState::PastDue, 'kártya elutasítva');

    // Összeggel: a jóváírás a periódus hátralévő 12 napjára jár, a terhelés
    // ugyanannyira. Darabszámmal egy elcsúszott naptár is átmenne.
    expect(array_map(
        fn ($line) => $line->amount->amountMinor,
        $this->planner->forRecordedChange($this->subscription->id)->lines
    ))->toBe([-16_000, 32_000]);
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
    $this->subscriptions->changeNow($this->subscription->id, $this->business, reason: ChangeReason::Upgrade);

    Carbon::setTestNow(Carbon::parse('2026-03-21T00:00:00', 'Europe/Budapest'));
    $this->subscriptions->changeNow($this->subscription->id, $enterprise->id, reason: ChangeReason::CustomerRequest);

    $lines = $this->planner->forRecordedChange($this->subscription->id)->lines;

    // 03-11: 21 nap marad a 31-ből → −21 000 / +42 000.
    // 03-21: 11 nap marad → −22 000 / +33 000. Nettó 32 000.
    expect(array_map(fn ($line) => $line->amount->amountMinor, $lines))
        ->toBe([-21_000, 42_000, -22_000, 33_000])
        ->and($this->planner->forRecordedChange($this->subscription->id)->net()->amountMinor)->toBe(32_000);
});

it('ugyanarra a verzióra a preview elutasít, nem üres listát ad', function () {
    // Korábban üres listát adott — ami igaz volt (két kioltó sor két külön
    // adópontot hordozna, és egy kulcsváltás után már nem oltanák ki
    // egymást), de a `/change` ugyanerre 400-at ad. Egy 200-as üres válasz
    // „ez a váltás ingyen van"-ként olvasódik, miközben a váltás egyáltalán
    // nem hajtható végre.
    Carbon::setTestNow(Carbon::parse('2026-03-16T00:00:00', 'Europe/Budapest'));

    expect(fn () => $this->planner->preview($this->subscription->id, $this->pro))
        ->toThrow(InvalidArgumentException::class);
});

it('a preview a periódus korábbi váltásait is tartalmazza', function () {
    // Ez a szerződés: a válasz a **következő számla arányosítási blokkja**,
    // nem csak ennek az egy váltásnak az ára. A `net` ezért a periódus egészére
    // vonatkozik.
    Carbon::setTestNow(Carbon::parse('2026-03-11T00:00:00', 'Europe/Budapest'));
    $this->subscriptions->changeNow($this->subscription->id, $this->business, reason: ChangeReason::Upgrade);

    Carbon::setTestNow(Carbon::parse('2026-03-21T00:00:00', 'Europe/Budapest'));

    $preview = $this->planner->preview($this->subscription->id, $this->pro);

    // A szerződés lényege a nettó: a preview a periódus EGÉSZ arányosítási
    // blokkját adja, nem ennek az egy váltásnak az árát.
    expect(array_map(fn ($line) => $line->amount->amountMinor, $preview->lines))
        ->toBe([-21_000, 42_000, -22_000, 11_000])
        ->and($preview->net()->amountMinor)->toBe(10_000);
});

it('a saját váltás után felsepert ütemezés nem dátumozza vissza a fázisláncot', function () {
    // A vevő ütemez a határra, aztán a határ után maga is vált. A seprés egy
    // órával később fut, és a fázist az `effective_at`-tel nyitná — a vevő
    // saját, újabb fázisa MÖGÉ. Az eredmény visszafelé tartó intervallum: a
    // `phasesIn` átfedésszűrője kiejti, tehát az arányosítás némán nullát ad
    // arra a periódusra, amiben a vevő tényleg Enterprise-on volt.
    $enterprise = $this->catalogue->draftVersion(
        DB::table('plan_versions')->where('id', $this->pro)->value('plan_id')
    );
    $this->catalogue->addPrice($enterprise->id, $this->huf, 'month', PricingModel::Flat, Money::of(93_000, $this->huf));
    $this->catalogue->publish($enterprise->id);

    $this->subscriptions->scheduleChange($this->subscription->id, $this->business);

    Carbon::setTestNow(Carbon::parse('2026-04-01T00:00:00', 'Europe/Budapest'));
    $this->subscriptions->advancePeriod($this->subscription->id);

    // A vevő húsz perccel a határ után maga vált.
    Carbon::setTestNow(Carbon::parse('2026-04-01T00:20:00', 'Europe/Budapest'));
    $this->subscriptions->changeNow($this->subscription->id, $enterprise->id, ChangeReason::CustomerRequest);

    // A seprés csak ezután fut.
    Carbon::setTestNow(Carbon::parse('2026-04-01T01:00:00', 'Europe/Budapest'));
    $this->subscriptions->applyDueSchedules();

    $phases = DB::table('subscription_phases')
        ->where('subscription_id', $this->subscription->id)
        ->orderBy('ordinal')
        ->get();

    foreach ($phases as $phase) {
        expect($phase->ended_at === null || $phase->ended_at >= $phase->started_at)
            ->toBeTrue("a fázis {$phase->started_at} → {$phase->ended_at} visszafelé tart");
    }

    // A vevő saját, későbbi szándéka áll, és nem tűnik el némán.
    expect($this->subscriptions->find($this->subscription->id)->planVersionId)->toBe($enterprise->id)
        ->and(array_map(
            fn ($line) => $line->amount->amountMinor,
            $this->planner->forRecordedChange($this->subscription->id)->lines
            // A váltás a periódus első húsz percében történt, tehát teljes
            // periódusnyi jóváírás a Pro-ra és teljes terhelés az Enterprise-ra.
        ))->toBe([-31_000, 93_000]);
});

it('a próbaidő vége és a seprés közti váltás arányosítása nem vész el', function () {
    // A próbaidő 00:00-kor jár le, a seprés 01:00-kor fut. A vevő 00:30-kor
    // vált — akkor, amikor az állapot még `trialing` és a periódus is a
    // próbaidőé, pedig az a fél óra már a fizetett periódusba esik. A régi
    // kapu ezért `prorates = false`-szal írta a fázist, és a jóváírás örökre
    // elveszett: egy teljes hónap Pro díja egy Business-en töltött hónapért.
    Carbon::setTestNow(Carbon::parse('2026-03-01T00:00:00', 'Europe/Budapest'));

    $customerId = app(Customers::class)->create('Próbaidős Kft.')->id;
    $trial = $this->subscriptions->create($customerId, $this->pro, 'HUF', trialDays: 14);

    $trialEnd = $this->subscriptions->find($trial->id)->trialEnd;
    expect($trialEnd)->not->toBeNull();

    // Fél órával a próbaidő vége után — a seprés még nem futott.
    Carbon::setTestNow($trialEnd->copy()->addMinutes(30));
    // A premissza kimondva: a TÁROLT sor még próbaidős, a seprés nem futott.
    // Az olvasás viszont már nem az — különben minden pénzt számoló út egy
    // elavult periódusból számolna.
    expect(DB::table('subscriptions')->where('id', $trial->id)->value('state'))
        ->toBe(SubscriptionState::Trialing->value)
        ->and($this->subscriptions->find($trial->id)->state)->toBe(SubscriptionState::Active);

    $this->subscriptions->changeNow($trial->id, $this->business, ChangeReason::CustomerRequest);

    // És most fut a seprés, ahogy óránként szokott.
    Carbon::setTestNow($trialEnd->copy()->addHour());
    $this->subscriptions->endExpiredTrials();

    // Összeggel, nem darabszámmal: a váltás a fizetett periódus első
    // félórájában történt, tehát teljes periódusnyi jóváírás és terhelés jár.
    // Egy elcsúszott periódusablak — például a régi, próbaidős — ugyanígy két
    // sort adna, csak más összeggel.
    expect($this->subscriptions->find($trial->id)->state)->toBe(SubscriptionState::Active)
        ->and(array_map(
            fn ($line) => $line->amount->amountMinor,
            $this->planner->forRecordedChange($trial->id)->lines
        ))->toBe([-31_000, 62_000]);
});

it('a próbaidő alatti váltásra továbbra sincs jóváírás', function () {
    // A másik oldal: ami a próbaidőn BELÜL történik, arra soha nem küldtünk
    // számlát, tehát nincs mit jóváírni. Az előző teszt javítása nem moshatja
    // el ezt a határt.
    Carbon::setTestNow(Carbon::parse('2026-03-01T00:00:00', 'Europe/Budapest'));

    $customerId = app(Customers::class)->create('Próbaidős Kft.')->id;
    $trial = $this->subscriptions->create($customerId, $this->pro, 'HUF', trialDays: 14);

    Carbon::setTestNow(Carbon::parse('2026-03-07T12:00:00', 'Europe/Budapest'));
    $this->subscriptions->changeNow($trial->id, $this->business, ChangeReason::CustomerRequest);

    expect($this->planner->forRecordedChange($trial->id)->lines)->toBe([]);
});

it('a tranzakción belül lemondott előfizetésre nem nyílik fázis', function () {
    // Az `applySchedule()` a tranzakción belül újraolvas, de READ COMMITTED
    // alatt egy azután commitolt lemondást már nem lát: a feltétel nélküli
    // UPDATE átmegy, és fázis nyílik egy halott előfizetésen — amit a
    // számlázási futás olvas.
    $this->subscriptions->scheduleChange($this->subscription->id, $this->business);

    Carbon::setTestNow(Carbon::parse('2026-04-01T00:00:00', 'Europe/Budapest'));

    $cancelled = false;

    DB::beforeExecuting(function (string $query) use (&$cancelled): void {
        if ($cancelled || ! str_contains($query, 'update "subscriptions" set "plan_version_id"')) {
            return;
        }

        $cancelled = true;

        // A döntés és az írás közé érkező lemondás.
        DB::table('subscriptions')->where('id', $this->subscription->id)->update([
            'state' => 'canceled',
            'ended_at' => Carbon::now(),
        ]);
    });

    $this->subscriptions->applyDueSchedules();

    expect(DB::table('subscription_phases')
        ->where('subscription_id', $this->subscription->id)
        ->where('plan_version_id', $this->business)
        ->count())->toBe(0);
});

it('a visszafelé tartó fázisintervallumot az adatbázis utasítja el', function () {
    // Az alkalmazás két helyen is megtagadja, de a fázisokat a jövőben más is
    // írhatja — migráció, adatjavítás, egy következő váltási út. Az átfedés-
    // szűrő a fordított intervallumot némán kiejti, tehát a hiba nem hangos
    // lenne, hanem eltűnő.
    $phase = DB::table('subscription_phases')
        ->where('subscription_id', $this->subscription->id)
        ->first();

    expect(fn () => DB::table('subscription_phases')->where('id', $phase->id)->update([
        'ended_at' => Carbon::parse((string) $phase->started_at)->subDay(),
    ]))->toThrow(QueryException::class);
});

it('a saját váltás visszavonja a függő ütemezést, és megmondja miért', function () {
    // A vevő azt mondta, most vált. Ez felülírja, amit a határra kért — a
    // függő ütemezés állva hagyva a következő seprésnél visszamozgatná.
    $scheduleId = $this->subscriptions->scheduleChange($this->subscription->id, $this->business);

    Carbon::setTestNow(Carbon::parse('2026-03-10T00:00:00', 'Europe/Budapest'));
    $this->subscriptions->changeNow($this->subscription->id, $this->business, ChangeReason::CustomerRequest);

    $schedule = DB::table('subscription_schedules')->where('id', $scheduleId)->first();

    expect($schedule->revoked_at)->not->toBeNull()
        ->and($schedule->applied_at)->toBeNull();

    $audit = DB::table('audit_logs')
        ->where('action', 'subscription.change_revoked')
        ->where('resource_id', $this->subscription->id)
        ->first();

    expect($audit)->not->toBeNull()
        ->and($audit->changes)->toContain('superseded by an immediate change');
});

it('a fázis mögé eső ütemezést a seprés visszavonja, nem alkalmazza', function () {
    // A visszavonás és a seprés őre külön-külön is tart; ez az utóbbié. Egy
    // olyan ütemezés, aminek az ideje már egy megnyílt fázis MÖGÖTT van, nem
    // dátumozhatja vissza a láncot — visszavonás és auditsor jár neki.
    Carbon::setTestNow(Carbon::parse('2026-03-10T00:00:00', 'Europe/Budapest'));
    $this->subscriptions->changeNow($this->subscription->id, $this->business, ChangeReason::CustomerRequest);

    $openPhase = DB::table('subscription_phases')
        ->where('subscription_id', $this->subscription->id)
        ->whereNull('ended_at')
        ->first();

    // Egy ütemezés, aminek az ideje a nyitott fázis kezdete elé esik.
    $scheduleId = (string) Str::uuid();
    DB::table('subscription_schedules')->insert([
        'id' => $scheduleId,
        'tenant_id' => $this->tenant->id,
        'subscription_id' => $this->subscription->id,
        'plan_version_id' => $this->pro,
        'quantity' => 1,
        'effective_at' => Carbon::parse((string) $openPhase->started_at)->subHour(),
        'created_at' => Carbon::now(),
        'updated_at' => Carbon::now(),
    ]);

    $this->subscriptions->applyDueSchedules();

    $schedule = DB::table('subscription_schedules')->where('id', $scheduleId)->first();

    expect($schedule->revoked_at)->not->toBeNull()
        ->and($schedule->applied_at)->toBeNull()
        ->and($this->subscriptions->find($this->subscription->id)->planVersionId)->toBe($this->business)
        ->and(DB::table('audit_logs')
            ->where('action', 'subscription.change_revoked')
            ->where('resource_id', $this->subscription->id)
            ->value('changes'))->toContain('a later phase already began');
});

it('a záruló periódusra kérdezve a váltás arányosítását adja, nem a következőét', function () {
    // Ezért paraméter a periódus: a számlázási futás a ZÁRULÓ periódust
    // számlázza, de mire odaér, az előfizetés már átgördülhetett a
    // következőbe. Alapértelmezésből ilyenkor a rossz hónapról kapna választ,
    // és semmi nem mondaná meg neki.
    Carbon::setTestNow(Carbon::parse('2026-03-16T00:00:00', 'Europe/Budapest'));
    $this->subscriptions->changeNow($this->subscription->id, $this->business, ChangeReason::CustomerRequest);

    $closing = new Period(
        $this->subscriptions->find($this->subscription->id)->currentPeriodStart,
        $this->subscriptions->find($this->subscription->id)->currentPeriodEnd,
    );

    Carbon::setTestNow(Carbon::parse('2026-04-01T02:00:00', 'Europe/Budapest'));
    $this->subscriptions->advancePeriod($this->subscription->id);

    $closed = $this->planner->forRecordedChange($this->subscription->id, $closing);
    $current = $this->planner->forRecordedChange($this->subscription->id);

    expect(array_map(fn ($line) => $line->amount->amountMinor, $closed->lines))->toBe([-16_000, 32_000])
        // Az új periódusban nem történt váltás — a fázis a határ előtt nyílt.
        ->and($current->lines)->toBe([]);
});

it('kitalált periódusra nem ad hihető összeget, hanem elutasítja', function () {
    // A kalkulátor bármilyen ablakot kiszámol, és egy kitalált tíznapos
    // ablakra is hibátlannak látszó jóváírás és terhelés jön vissza. Mivel az
    // ablakot a hívó választja, egy elrontott periódus némán rossz összeget
    // számlázna.
    Carbon::setTestNow(Carbon::parse('2026-03-16T00:00:00', 'Europe/Budapest'));
    $this->subscriptions->changeNow($this->subscription->id, $this->business, ChangeReason::CustomerRequest);

    $invented = new Period(
        Carbon::parse('2026-03-10T00:00:00', 'Europe/Budapest'),
        Carbon::parse('2026-03-20T00:00:00', 'Europe/Budapest'),
    );

    expect(fn () => $this->planner->forRecordedChange($this->subscription->id, $invented))
        ->toThrow(PeriodNotOnBoundary::class);
});

it('a prorates szabálya egy helyen él — a ref és a leírt fázis nem térhet el', function () {
    // A preview egy képzeletbeli fázisból számol, a rögzített váltás egy
    // leírtból. Ha a kettő máshogy döntené el, hogy a periódust számlázzuk-e,
    // a preview és a számla eltérne — pontosan az a hiba, ami miatt az M1.3-nak
    // egyetlen kalkulátora van.
    Carbon::setTestNow(Carbon::parse('2026-03-01T00:00:00', 'Europe/Budapest'));

    $customerId = app(Customers::class)->create('Egyezés Kft.')->id;

    foreach ([null, 14] as $trialDays) {
        $sub = $this->subscriptions->create($customerId, $this->pro, 'HUF', trialDays: $trialDays);

        Carbon::setTestNow(Carbon::parse('2026-03-05T00:00:00', 'Europe/Budapest'));
        $this->subscriptions->changeNow($sub->id, $this->business, ChangeReason::CustomerRequest);

        $written = (bool) DB::table('subscription_phases')
            ->where('subscription_id', $sub->id)
            ->whereNull('ended_at')
            ->value('prorates');

        $ref = $this->subscriptions->find($sub->id);

        expect($written)->toBe($ref->proratesAt(Carbon::parse('2026-03-05T00:00:00', 'Europe/Budapest')));

        Carbon::setTestNow(Carbon::parse('2026-03-01T00:00:00', 'Europe/Budapest'));
    }
});

it('a rögzített váltás ára nem függ attól, mikor kérdezik — összegre', function () {
    // Ez a lényegi állítás, és darabszámmal nem mérhető. A seprés előtt az
    // előfizetés a próbaidő periódusát hordozta, utána a fizetettét — ugyanaz
    // az EGY leírt fázis így 17 000-et és 31 000-et is adott, és az API a
    // rosszabbikat mondta meg a vevőnek.
    Carbon::setTestNow(Carbon::parse('2026-03-01T00:00:00', 'Europe/Budapest'));

    $customerId = app(Customers::class)->create('Váltó Kft.')->id;
    $trial = $this->subscriptions->create($customerId, $this->pro, 'HUF', trialDays: 14);
    $trialEnd = $this->subscriptions->find($trial->id)->trialEnd;

    // Fél órával a próbaidő vége után, a seprés előtt.
    Carbon::setTestNow($trialEnd->copy()->addMinutes(30));
    $this->subscriptions->changeNow($trial->id, $this->business, ChangeReason::CustomerRequest);

    $before = array_map(
        fn ($line) => $line->amount->amountMinor,
        $this->planner->forRecordedChange($trial->id)->lines
    );

    // És most fut a seprés.
    Carbon::setTestNow($trialEnd->copy()->addHour());
    $this->subscriptions->endExpiredTrials();

    $after = array_map(fn ($line) => $line->amount->amountMinor, $this->planner->forRecordedChange($trial->id)->lines);

    expect($before)->toBe($after)
        // És az összeg a fizetett periódusé: a váltás a periódus legelején
        // történt, tehát a teljes periódus jóváírása és terhelése.
        ->and($after)->toBe([-31_000, 62_000]);
});

it('az arányosítás a periódus eleji fázis alapdíjához mér — ez az M1.4 szerződése', function () {
    // Az arányosítás önmagában értelmetlen: csak az alapsorral együtt adja ki
    // a helyes számlát. A modell az, hogy az alapsor a periódus ELEJI fázis
    // planjéé, és a váltásokat az arányosítás igazítja hozzá. Ha az M1.4 az
    // alapsort a mai planből venné, minden itteni összeg duplán számolna.
    //
    // A periódus legelején történt váltás ezért ad teljes periódusnyi
    // jóváírást és terhelést: 31 000 (alap, Pro) − 31 000 + 62 000 = 62 000,
    // azaz pontosan egy hónap Business. A számokat itt írjuk ki, hogy az
    // M1.4 ne térhessen el tőlük némán.
    Carbon::setTestNow(Carbon::parse('2026-03-16T00:00:00', 'Europe/Budapest'));
    $this->subscriptions->changeNow($this->subscription->id, $this->business, ChangeReason::CustomerRequest);

    $lines = $this->planner->forRecordedChange($this->subscription->id)->lines;
    $proration = array_sum(array_map(fn ($line) => $line->amount->amountMinor, $lines));

    // Március: 31 nap, a váltás a 16-án, tehát 16 nap marad.
    expect(array_map(fn ($line) => $line->amount->amountMinor, $lines))->toBe([-16_000, 32_000]);

    // Alapsor (Pro, a periódus eleji fázis) + arányosítás.
    expect(31_000 + $proration)->toBe(47_000);
});

it('az egy évre nyújtott ablakot is elutasítja, nem csak a rossz véget', function () {
    // Az őr korábban csak a periódus VÉGÉT nézte. Egy évre nyújtott ablak
    // ugyanoda ért véget, és hibátlannak látszó, tizedannyi pénzt adott:
    // -1 359 / +2 718 a helyes -16 000 / +32 000 helyett.
    Carbon::setTestNow(Carbon::parse('2026-03-16T00:00:00', 'Europe/Budapest'));
    $this->subscriptions->changeNow($this->subscription->id, $this->business, ChangeReason::CustomerRequest);

    $subscription = $this->subscriptions->find($this->subscription->id);

    Carbon::setTestNow(Carbon::parse('2026-04-01T02:00:00', 'Europe/Budapest'));
    $this->subscriptions->advancePeriod($this->subscription->id);

    $stretched = new Period(
        $subscription->currentPeriodStart->copy()->subYear(),
        $subscription->currentPeriodEnd,
    );

    expect(fn () => $this->planner->forRecordedChange($this->subscription->id, $stretched))
        ->toThrow(PeriodNotOnBoundary::class);
});

it('minden előfizetés-állapotra kimondott, összeggel mért döntés van', function (
    array $path,
    array $expected,
) {
    // A szabály korábban „nem végállapot" volt, és így két olyan állapot is
    // arányosított, amiről senki nem döntött: az `unpaid` (a dunning kimerült,
    // a számla leírás felé megy) és a `paused`. Minden ághoz összeg tartozik,
    // nem darabszám.
    //
    // A `paused` kikerült a készletből, és ez nem a kódhoz igazítás: az
    // indoklása („épp azért szünetel, hogy ne számlázzunk") a megállított óra
    // (M1.6) óta tényszerűen hamis, mert a szünetet tartalmazó periódus KI
    // LESZ számlázva, teljes áron. Az üres lista így azt jelentette volna,
    // hogy a váltás ingyen van egy kifizetett periódusban. A mai válasz:
    // elutasítás, `SubscriptionPaused` — lásd PauseClockTest, és HUMAN-QUEUE
    // #19, ahol a tulajdonos dönt arról, lehet-e egyáltalán szünet alatt
    // váltani.
    Carbon::setTestNow(Carbon::parse('2026-03-16T00:00:00', 'Europe/Budapest'));

    foreach ($path as $state) {
        $this->subscriptions->transition($this->subscription->id, $state, 'teszt');
    }

    $lines = $this->planner->preview($this->subscription->id, $this->business)->lines;

    expect(array_map(fn ($line) => $line->amount->amountMinor, $lines))->toBe($expected);
})->with([
    'active — kiszámlázva' => [[], [-16_000, 32_000]],
    'past_due — a bizonylat kiállt, csak nincs fizetve' => [
        [SubscriptionState::PastDue], [-16_000, 32_000],
    ],
    'unpaid — a dunning kimerült, leírás felé megy' => [
        [SubscriptionState::PastDue, SubscriptionState::Unpaid], [],
    ],
]);

it('az első fizetésre váró előfizetés leértékelése nem termel nettó jóváírást', function () {
    // A reviewer mérése: `incomplete` állapotban egy Business → Pro váltás
    // -32 000 / +16 000, azaz NETTÓ -16 000 jóváírás olyannak, aki egy
    // fillért sem fizetett. Az `expireIncomplete()` semmit nem vesz vissza,
    // tehát az adatban benne marad.
    Carbon::setTestNow(Carbon::parse('2026-03-01T00:00:00', 'Europe/Budapest'));

    $customerId = app(Customers::class)->create('Nem fizetett Kft.')->id;
    $pending = $this->subscriptions->create($customerId, $this->business, 'HUF');

    expect($this->subscriptions->find($pending->id)->state)->toBe(SubscriptionState::Incomplete);

    Carbon::setTestNow(Carbon::parse('2026-03-16T00:00:00', 'Europe/Budapest'));
    $this->subscriptions->changeNow($pending->id, $this->pro, ChangeReason::Downgrade);

    $lines = $this->planner->forRecordedChange($pending->id)->lines;

    expect(array_map(fn ($line) => $line->amount->amountMinor, $lines))->toBe([]);
});

it('lemondott előfizetésre a preview hibát ad, nem üres listát', function () {
    // Az üres sorlista 200-cal azt jelenti, hogy „ez a váltás ingyen van" —
    // a `/change` közben `ForbiddenTransition`-nel utasítja el. A kettő
    // eltérése épp a vevő felé látszik.
    Carbon::setTestNow(Carbon::parse('2026-03-16T00:00:00', 'Europe/Budapest'));
    $this->subscriptions->cancel($this->subscription->id, immediately: true, reason: 'a vevő felmondott');

    expect(fn () => $this->planner->preview($this->subscription->id, $this->business))
        ->toThrow(ForbiddenTransition::class);
});

it('a preview és a rögzített váltás ugyanabban a pillanatban ugyanazt mondja', function () {
    // A javítás korábban csak az ÍRÓ útra került. Az olvasó út az elavult
    // `trialing` sort látta, tehát a `/preview` 0 Ft-ot mutatott, a rá
    // következő `/change` pedig 31 000 Ft nettót rögzített — ugyanabban a
    // másodpercben, ugyanarra a váltásra.
    Carbon::setTestNow(Carbon::parse('2026-03-01T00:00:00', 'Europe/Budapest'));

    $customerId = app(Customers::class)->create('Egyező Kft.')->id;
    $trial = $this->subscriptions->create($customerId, $this->pro, 'HUF', trialDays: 14);

    Carbon::setTestNow($this->subscriptions->find($trial->id)->trialEnd->copy()->addMinutes(30));

    $previewed = array_map(
        fn ($line) => $line->amount->amountMinor,
        $this->planner->preview($trial->id, $this->business)->lines
    );

    $this->subscriptions->changeNow($trial->id, $this->business, ChangeReason::CustomerRequest);

    $recorded = array_map(
        fn ($line) => $line->amount->amountMinor,
        $this->planner->forRecordedChange($trial->id)->lines
    );

    expect($previewed)->toBe($recorded)
        ->and($recorded)->toBe([-31_000, 62_000]);
});

it('a kontraktuson aktivált előfizetés periódusa sem fedheti át a próbaidőt', function () {
    // A `transition($id, Active, …)` publikus, és épp ezt hívja a Payments
    // modul az első fizetéskor — de nem horgonyzott újra. A periódus így
    // átfedte az ingyenes próbaidőt, az arányosítás pedig azokra a napokra is
    // árat képzett: 31 000 − 16 000 + 32 000 = 47 000 egy olyan hónapra,
    // aminek az első fele ingyen volt. A helyes összeg ~33 000.
    Carbon::setTestNow(Carbon::parse('2026-03-01T00:00:00', 'Europe/Budapest'));

    $customerId = app(Customers::class)->create('Korán fizető Kft.')->id;
    $trial = $this->subscriptions->create($customerId, $this->pro, 'HUF', trialDays: 14);

    // Az első fizetés a próbaidő alatt érkezik meg.
    Carbon::setTestNow(Carbon::parse('2026-03-05T00:00:00', 'Europe/Budapest'));
    $activated = $this->subscriptions->transition($trial->id, SubscriptionState::Active, 'első fizetés');

    // Számlázható periódus nem kezdődhet a próbaidő vége előtt.
    expect($activated->currentPeriodStart->greaterThanOrEqualTo($activated->trialEnd))->toBeTrue(
        'a periódus átfedi a próbaidőt: '.$activated->currentPeriodStart->toIso8601String()
        .' < '.$activated->trialEnd->toIso8601String()
    );
});

it('az elutasított váltás nem zár le próbaidőt mellékhatásként', function () {
    // A próbaidő lezárása a validáció ELŐTT futott: egy 400-zal végződő kérés
    // is lezárta a próbaidőt, újrahorgonyzott és `subscription.changed`
    // eseményt tett az outboxra. Mellékhatás egy hibára futó kérésen.
    Carbon::setTestNow(Carbon::parse('2026-03-01T00:00:00', 'Europe/Budapest'));

    $customerId = app(Customers::class)->create('Elutasított Kft.')->id;
    $trial = $this->subscriptions->create($customerId, $this->pro, 'HUF', trialDays: 14);

    Carbon::setTestNow($this->subscriptions->find($trial->id)->trialEnd->copy()->addMinutes(30));

    $draft = $this->catalogue->draftVersion(
        DB::table('plan_versions')->where('id', $this->pro)->value('plan_id')
    );

    expect(fn () => $this->subscriptions->changeNow($trial->id, $draft->id, ChangeReason::CustomerRequest))
        ->toThrow(InvalidArgumentException::class);

    // A TÁROLT sor érintetlen: se állapot, se periódus nem mozdult.
    expect(DB::table('subscriptions')->where('id', $trial->id)->value('state'))
        ->toBe(SubscriptionState::Trialing->value)
        ->and(DB::table('subscription_events')->where('subscription_id', $trial->id)->count())->toBe(1);
});

it('a próbaidő lezárását a rendszer írja alá, nem a hívó tag', function () {
    // A kérésben lezárt próbaidő auditsora és eseménye korábban a hívót kapta
    // aktornak — egy ember neve egy döntés mellett, amit az óra hozott.
    Carbon::setTestNow(Carbon::parse('2026-03-01T00:00:00', 'Europe/Budapest'));

    $customerId = app(Customers::class)->create('Aláírás Kft.')->id;
    $trial = $this->subscriptions->create($customerId, $this->pro, 'HUF', trialDays: 14);

    Carbon::setTestNow($this->subscriptions->find($trial->id)->trialEnd->copy()->addMinutes(30));
    $this->subscriptions->changeNow($trial->id, $this->business, ChangeReason::CustomerRequest);

    $trialEvent = DB::table('subscription_events')
        ->where('subscription_id', $trial->id)
        ->where('reason', 'trial ended')
        ->first();

    expect($trialEvent)->not->toBeNull()
        ->and($trialEvent->actor_type)->toBe('system');
});

it('elavult periódusra a preview és a váltás egyaránt elutasít, nem az egyik ingyenez', function () {
    // Ha a megújítási seprés késik, a periódus vége már elmúlt. A `preview`
    // helyesen 409-et adott, a `changeNow()` viszont átment — és a fázis a
    // periódus vége UTÁN nyílt, amit az átfedésszűrő kiejt: a válasz
    // `period_net: 0`, azaz „ingyen". Két válasz ugyanarra a helyzetre, és a
    // vevő az ingyenesre lép.
    Carbon::setTestNow(Carbon::parse('2026-04-02T00:00:00', 'Europe/Budapest'));

    expect(fn () => $this->planner->preview($this->subscription->id, $this->business))
        ->toThrow(PeriodNotCurrent::class)
        ->and(fn () => $this->subscriptions->changeNow($this->subscription->id, $this->business, ChangeReason::CustomerRequest))
        ->toThrow(PeriodNotCurrent::class);
});

it('a határra ütemezett váltás a határon nyílik, nem a seprés idején — összeggel', function () {
    // Ez a packet pénzügyi ígérete, és eddig teszt nélkül állt: az
    // `effective_at` helyett `now()`-val nyitva a fázist a teljes készlet
    // zöld maradt. A határ után egy órával felseperve a fázis a periódus
    // belsejébe kerül, `used = 0`, tehát teljes periódusnyi jóváírás és
    // terhelés keletkezik a teljes periódus kiszámlázása MELLETT:
    // 93 000 HUF egy 62 000-es csomag egy hónapjáért.
    $this->subscriptions->scheduleChange($this->subscription->id, $this->business);

    Carbon::setTestNow(Carbon::parse('2026-04-01T01:00:00', 'Europe/Budapest'));
    $this->subscriptions->advancePeriod($this->subscription->id);
    $this->subscriptions->applyDueSchedules();

    $phase = DB::table('subscription_phases')
        ->where('subscription_id', $this->subscription->id)
        ->whereNull('ended_at')
        ->first();

    $period = $this->subscriptions->find($this->subscription->id);

    expect(Carbon::parse((string) $phase->started_at)->toIso8601String())
        ->toBe($period->currentPeriodStart->toIso8601String())
        ->and($period->planVersionId)->toBe($this->business)
        // És ezért nincs mit arányosítani: a periódus egészében Business.
        ->and(array_map(
            fn ($line) => $line->amount->amountMinor,
            $this->planner->forRecordedChange($this->subscription->id)->lines
        ))->toBe([]);
});

it('az ütemezés a levezetett határra szól, nem a felseperetlen periódus végére', function () {
    // A `scheduleChange()` a TÁROLT `current_period_end`-ből írta az
    // `effective_at`-et. Egy lejárt, még nem felsepert próbaidőnél ez két
    // héttel a NÉGY periódus belsejébe esett: a vevőnek azt mondtuk, a váltás
    // a fordulónapon történik és nem kerül külön semmibe, ehelyett korábban
    // átkerült a drágább csomagra, és arányosítva ki is számláztuk.
    Carbon::setTestNow(Carbon::parse('2026-03-01T00:00:00', 'Europe/Budapest'));

    $customerId = app(Customers::class)->create('Ütemező Kft.')->id;
    $trial = $this->subscriptions->create($customerId, $this->pro, 'HUF', trialDays: 14);

    // A próbaidő lejárt, a seprés még nem futott.
    Carbon::setTestNow($this->subscriptions->find($trial->id)->trialEnd->copy()->addMinutes(30));

    $this->subscriptions->scheduleChange($trial->id, $this->business);

    $effectiveAt = Carbon::parse(
        (string) DB::table('subscription_schedules')->where('subscription_id', $trial->id)->value('effective_at')
    );

    expect($effectiveAt->toIso8601String())
        ->toBe($this->subscriptions->find($trial->id)->currentPeriodEnd->toIso8601String());

    // És a határon alkalmazva semmibe nem kerül.
    Carbon::setTestNow($effectiveAt->copy()->addMinutes(5));
    $this->subscriptions->advancePeriod($trial->id);
    $this->subscriptions->applyDueSchedules();

    expect(array_map(
        fn ($line) => $line->amount->amountMinor,
        $this->planner->forRecordedChange($trial->id)->lines
    ))->toBe([]);
});

it('a periódusgörgetés nem hoz létre olyan ablakot, amit senki nem lát', function () {
    // Az `advancePeriod()` a tárolt sorból számolt. Lejárt, fel nem sepert
    // próbaidőnél ez egy olyan periódusra mozdította a sort, amit egyetlen
    // olvasó sem lát — és amit a próbaidő-seprés később VISSZAFELÉ mozgatott
    // volna. A `(subscription_id, period_start)` a számlázási futás
    // idempotencia-kulcsa: egy ilyen ablakra kiállított bizonylat kulcsa
    // utólag értelmezhetetlen.
    Carbon::setTestNow(Carbon::parse('2026-03-01T00:00:00', 'Europe/Budapest'));

    $customerId = app(Customers::class)->create('Görgető Kft.')->id;
    $trial = $this->subscriptions->create($customerId, $this->pro, 'HUF', trialDays: 14);

    $resolved = $this->subscriptions->find($trial->id);
    Carbon::setTestNow($resolved->trialEnd->copy()->addMinutes(30));

    $before = $this->subscriptions->find($trial->id);
    Carbon::setTestNow($before->currentPeriodEnd->copy()->addMinutes(5));

    $after = $this->subscriptions->advancePeriod($trial->id);

    // A tárolt és a levezetett periódus megegyezik, és a görgetés onnan indul,
    // ahol az előző véget ért.
    $stored = DB::table('subscriptions')->where('id', $trial->id)->first();

    expect(Carbon::parse((string) $stored->current_period_start)->toIso8601String())
        ->toBe($after->currentPeriodStart->toIso8601String())
        ->and($after->currentPeriodStart->toIso8601String())
        ->toBe($before->currentPeriodEnd->toIso8601String());
});

it('a próbaidő alatti váltásra a preview és a /change ugyanazt mondja, ha a próbaidő hosszabb a periódusnál', function () {
    // A `create()` nem korlátozza a próbaidőt az intervallumhoz képest, tehát
    // egy 40 napos próbaidő havi csomagon teljesen legális. A `changeNow()`
    // elavult-periódus őre a tárolt sorból dolgozott: a preview 200-at adott
    // üres listával („ingyen"), a `/change` 409-et — és a vevő a próbaidő
    // alatt nem tudott csomagot váltani.
    Carbon::setTestNow(Carbon::parse('2026-03-01T00:00:00', 'Europe/Budapest'));

    $customerId = app(Customers::class)->create('Hosszú próba Kft.')->id;
    $trial = $this->subscriptions->create($customerId, $this->pro, 'HUF', trialDays: 40);

    Carbon::setTestNow(Carbon::parse('2026-04-05T00:00:00', 'Europe/Budapest'));

    // A próbaidő még tart, a periódus vége viszont már elmúlt.
    $subscription = $this->subscriptions->find($trial->id);
    expect($subscription->state)->toBe(SubscriptionState::Trialing);

    $previewed = array_map(
        fn ($line) => $line->amount->amountMinor,
        $this->planner->preview($trial->id, $this->business)->lines
    );

    $this->subscriptions->changeNow($trial->id, $this->business, ChangeReason::CustomerRequest);

    expect($previewed)->toBe([])
        ->and(array_map(
            fn ($line) => $line->amount->amountMinor,
            $this->planner->forRecordedChange($trial->id)->lines
        ))->toBe([]);
});

it('az azonos másodpercben nyílt fázisok a sorszám szerint párosulnak — összeggel', function () {
    // A `started_at` másodperc pontosságú, és két váltás egy másodpercen
    // belül ugyanazt kapja. A sorokat itt szándékosan FORDÍTOTT fizikai
    // sorrendben írjuk: a később beszúrt sor kapja a kisebb sorszámot, tehát
    // a beszúrási sorrend szerint olvasva a lánc Pro→Enterprise és
    // Enterprise→Business párokat képezne — a rossz plan árát, némán.
    $enterprise = $this->catalogue->draftVersion(
        DB::table('plan_versions')->where('id', $this->pro)->value('plan_id')
    );
    $this->catalogue->addPrice($enterprise->id, $this->huf, 'month', PricingModel::Flat, Money::of(93_000, $this->huf));
    $this->catalogue->publish($enterprise->id);

    $at = Carbon::parse('2026-03-16T00:00:00', 'Europe/Budapest');
    Carbon::setTestNow($at);

    DB::table('subscription_phases')
        ->where('subscription_id', $this->subscription->id)
        ->update(['ended_at' => $at]);

    $write = function (string $planVersionId, int $ordinal) use ($at): void {
        DB::table('subscription_phases')->insert([
            'id' => (string) Str::uuid(),
            'tenant_id' => $this->tenant->id,
            'subscription_id' => $this->subscription->id,
            'plan_version_id' => $planVersionId,
            'quantity' => 1,
            'started_at' => $at,
            'ended_at' => $at,
            'prorates' => true,
            'ordinal' => $ordinal,
            'created_at' => $at,
            'updated_at' => $at,
        ]);
    };

    // Enterprise előbb a táblában, de nagyobb sorszámmal.
    $write($enterprise->id, 900);
    $write($this->business, 800);

    DB::table('subscription_phases')
        ->where('subscription_id', $this->subscription->id)
        ->where('plan_version_id', $enterprise->id)
        ->update(['ended_at' => null]);

    $phases = $this->subscriptions->phasesIn(
        $this->subscription->id,
        $this->subscription->currentPeriodStart,
        $this->subscription->currentPeriodEnd,
    );

    expect(array_map(fn ($phase) => $phase->planVersionId, $phases))
        ->toBe([$this->pro, $this->business, $enterprise->id]);

    // A sorrend a pénzben látszik: Pro→Business (−16 000 / +32 000), majd
    // Business→Enterprise (−32 000 / +48 000). Beszúrási sorrendben olvasva a
    // második pár az Enterprise-ról a Business-re szólna.
    expect(array_map(
        fn ($line) => $line->amount->amountMinor,
        $this->planner->forRecordedChange($this->subscription->id)->lines
    ))->toBe([-16_000, 32_000, -32_000, 48_000]);
});

it('a fázislekérdezés kimondja a sorszám szerinti rendezést', function () {
    // Az előző teszt a sorrendet állítja, de azt ma az index adja: a tervező
    // szabadon választhat szekvenciális olvasást, és akkor a sorrend a
    // beszúrásé. Rossz sorrendet tesztből nem lehet megbízhatóan előidézni —
    // a garancia maga a rendezés, tehát azt kell állítani.
    $statements = [];

    DB::listen(function ($query) use (&$statements): void {
        if (str_contains($query->sql, 'from "subscription_phases"')) {
            $statements[] = $query->sql;
        }
    });

    $this->subscriptions->phasesIn(
        $this->subscription->id,
        $this->subscription->currentPeriodStart,
        $this->subscription->currentPeriodEnd,
    );

    expect($statements)->not->toBeEmpty()
        ->and($statements[0])->toContain('order by "started_at" asc, "ordinal" asc');
});

it('a próbaidő alatt ütemezett váltás a próbaidő vége után is a határon nyílik', function () {
    // A `find()` határa próbaidő alatt a próbaidős periódusé, és a próbaidő
    // vége ezt a határt elmozdítja — az ütemezés `effective_at`-jét viszont
    // nem vitte magával. A váltás így két héttel korábban ütött be, a
    // periódus KÖZEPÉN: −14 000 / +28 000, azaz 14 000 HUF egy váltásért,
    // amiről azt mondtuk, megújuláskor történik és nem kerül semmibe.
    Carbon::setTestNow(Carbon::parse('2026-03-01T00:00:00', 'Europe/Budapest'));

    $customerId = app(Customers::class)->create('Próbás ütemező Kft.')->id;
    $trial = $this->subscriptions->create($customerId, $this->pro, 'HUF', trialDays: 14);

    // Ütemezés a próbaidő KÖZBEN.
    Carbon::setTestNow(Carbon::parse('2026-03-05T00:00:00', 'Europe/Budapest'));
    $scheduleId = $this->subscriptions->scheduleChange($trial->id, $this->business);

    // A próbaidő lejár, a periódus elmozdul.
    Carbon::setTestNow(Carbon::parse('2026-03-15T00:00:01', 'Europe/Budapest'));
    $this->subscriptions->endExpiredTrials();

    $subscription = $this->subscriptions->find($trial->id);
    $effectiveAt = Carbon::parse(
        (string) DB::table('subscription_schedules')->where('id', $scheduleId)->value('effective_at')
    );

    expect($effectiveAt->toIso8601String())->toBe($subscription->currentPeriodEnd->toIso8601String());

    // És a határon alkalmazva semmibe nem kerül.
    Carbon::setTestNow($effectiveAt->copy()->addMinutes(5));
    $this->subscriptions->advancePeriod($trial->id);
    $this->subscriptions->applyDueSchedules();

    expect(array_map(
        fn ($line) => $line->amount->amountMinor,
        $this->planner->forRecordedChange($trial->id)->lines
    ))->toBe([])
        // És az elmozdítás nyomot hagy: egy pillanat változott meg, amiben
        // megállapodtunk.
        ->and(DB::table('audit_logs')
            ->where('action', 'subscription.change_rescheduled')
            ->where('resource_id', $trial->id)
            ->count())->toBe(1);
});

it('a megadott darabszám a kontraktuson át is szorozza az arányosítást', function () {
    // Férőhelyes árakon (v1.34.1, HUMAN-QUEUE #172): flat ár nem hordoz
    // darabszámot, és a darabszám nem szorozza. Ugyanazok az összegek.
    [$seatPro, $seatBusiness] = seat_priced_versions($this->pro);

    // Az explicit `quantity` ág eddig NULLA lefedettségű volt: sem a
    // `changeNow()`, sem a `scheduleChange()` nem lett hívva darabszámmal.
    // A darabszám szorozza a pénzt, tehát a repó saját szabálya szerint
    // összeggel mért teszt jár neki.
    Carbon::setTestNow(Carbon::parse('2026-03-01T00:00:00', 'Europe/Budapest'));

    $customerId = app(Customers::class)->create('Csapat Kft.')->id;
    $subscription = $this->subscriptions->create($customerId, $seatPro, 'HUF', quantity: 3);
    $this->subscriptions->transition($subscription->id, SubscriptionState::Active, 'fizetve');

    Carbon::setTestNow(Carbon::parse('2026-03-16T00:00:00', 'Europe/Budapest'));

    // Háromról ötre, Pro-ról Business-re, a hónap felénél.
    $previewed = array_map(
        fn ($line) => $line->amount->amountMinor,
        $this->planner->preview($subscription->id, $seatBusiness, 5)->lines
    );

    $this->subscriptions->changeNow($subscription->id, $seatBusiness, ChangeReason::Upgrade, 5);

    $recorded = array_map(
        fn ($line) => $line->amount->amountMinor,
        $this->planner->forRecordedChange($subscription->id)->lines
    );

    // Jóváírás: 3 × 31 000 × 16/31 = 48 000. Terhelés: 5 × 62 000 × 16/31 = 160 000.
    expect($previewed)->toBe($recorded)
        ->toBe([-48_000, 160_000])
        ->and((int) DB::table('subscription_phases')
            ->where('subscription_id', $subscription->id)
            ->whereNull('ended_at')
            ->value('quantity'))->toBe(5);
});

it('az ütemezett váltás is viszi a megadott darabszámot', function () {
    // Férőhelyes árakon (v1.34.1, HUMAN-QUEUE #172): flat ár nem hordoz
    // darabszámot, és a darabszám nem szorozza. Ugyanazok az összegek.
    [$seatPro, $seatBusiness] = seat_priced_versions($this->pro);

    Carbon::setTestNow(Carbon::parse('2026-03-01T00:00:00', 'Europe/Budapest'));

    $customerId = app(Customers::class)->create('Ütemező csapat Kft.')->id;
    $subscription = $this->subscriptions->create($customerId, $seatPro, 'HUF', quantity: 3);
    $this->subscriptions->transition($subscription->id, SubscriptionState::Active, 'fizetve');

    $this->subscriptions->scheduleChange($subscription->id, $seatBusiness, 5);

    Carbon::setTestNow(Carbon::parse('2026-04-01T00:05:00', 'Europe/Budapest'));
    $this->subscriptions->advancePeriod($subscription->id);
    $this->subscriptions->applyDueSchedules();

    expect((int) DB::table('subscription_phases')
        ->where('subscription_id', $subscription->id)
        ->whereNull('ended_at')
        ->value('quantity'))->toBe(5)
        ->and((int) DB::table('subscription_items')
            ->where('subscription_id', $subscription->id)
            ->value('quantity'))->toBe(5)
        // A határon történt váltás nem arányosít.
        ->and($this->planner->forRecordedChange($subscription->id)->lines)->toBe([]);
});

it('használatalapú árra nem arányosít — sem a preview, sem a váltás, sem az ütemezés', function (
    PricingModel $model,
    int $unitAmount,
) {
    // A kapu korábban azt kérdezte, van-e tárolt összeg — ami csak a sávos
    // árat fogta meg. A `metered` és a `package` is tárol összeget, csak az
    // EGYSÉGÁR, nem havidíj. Naponta felosztva ez egy teljes havi flat díj
    // jóváírását adta huszonhat forint terhelés ellenében: nettó ~16 000 HUF
    // kifolyás egy olyan csomagra váltásért, aminek soha nem volt havidíja.
    $planId = DB::table('plan_versions')->where('id', $this->pro)->value('plan_id');

    $definition = $model === PricingModel::Metered
        ? PriceDefinition::metered(Money::of($unitAmount, $this->huf), 'api_calls')
        : PriceDefinition::package(Money::of($unitAmount, $this->huf), 100);

    $usage = $this->catalogue->draftVersion($planId);
    $this->catalogue->addPrice(
        $usage->id,
        $this->huf,
        'month',
        $model,
        Money::of($unitAmount, $this->huf),
        $definition,
    );
    $this->catalogue->publish($usage->id);

    Carbon::setTestNow(Carbon::parse('2026-03-16T00:00:00', 'Europe/Budapest'));

    $changedEvents = DB::table('outbox_events')->where('name', 'subscription.changed')->count();

    // A FÉLIDEI váltás az, ami arányosítást kívánna — azt utasítjuk el.
    expect(fn () => $this->planner->preview($this->subscription->id, $usage->id))
        ->toThrow(NotProratableByDay::class)
        ->and(fn () => $this->subscriptions->changeNow($this->subscription->id, $usage->id, ChangeReason::CustomerRequest))
        ->toThrow(NotProratableByDay::class);

    // És az elutasított váltás tényleg nem történt meg: se plan, se fázis,
    // se outbox esemény.
    expect($this->subscriptions->find($this->subscription->id)->planVersionId)->toBe($this->pro)
        ->and(DB::table('subscription_phases')->where('subscription_id', $this->subscription->id)->count())->toBe(1)
        ->and(DB::table('outbox_events')->where('name', 'subscription.changed')->count())
        ->toBe($changedEvents);

    // A HATÁRRA ütemezve viszont megengedett: ott nincs mit arányosítani,
    // mert a fázis ott nyílik, ahol a periódus. Ez az egyetlen út, amin egy
    // használatalapú csomagra váltás ma végigmehet.
    $scheduleId = $this->subscriptions->scheduleChange($this->subscription->id, $usage->id);

    expect(DB::table('subscription_schedules')->where('id', $scheduleId)->exists())->toBeTrue();
})->with([
    'metered — a használat a periódus végén derül ki' => [PricingModel::Metered, 50],
    'package — egységcsomagonkénti ár, nem havidíj' => [PricingModel::Package, 1_000],
]);

it('a férőhelyenkénti díj viszont arányosítható — az a periódus díja', function () {
    // A `per_unit` egy férőhely periódusonkénti díja: a darabszámmal szorozva
    // pontosan a periódus díja, tehát naponta felosztható. A kapunak ezt nem
    // szabad a használatalapúakkal együtt kitiltania.
    $planId = DB::table('plan_versions')->where('id', $this->pro)->value('plan_id');

    $perSeat = $this->catalogue->draftVersion($planId);
    $this->catalogue->addPrice($perSeat->id, $this->huf, 'month', PricingModel::PerUnit, Money::of(20_000, $this->huf));
    $this->catalogue->publish($perSeat->id);

    Carbon::setTestNow(Carbon::parse('2026-03-16T00:00:00', 'Europe/Budapest'));

    // Pro 31 000 → 20 000/fő, egy férőhelyen, a hónap 16 hátralévő napjára.
    expect(array_map(
        fn ($line) => $line->amount->amountMinor,
        $this->planner->preview($this->subscription->id, $perSeat->id)->lines
    ))->toBe([-16_000, 10_323]);
});

it('a periódushatár pillanatában a preview és a váltás ugyanúgy dönt', function () {
    // A kalkulátor `greaterThan(period->end)`-et néz, a `changeNow()`
    // `lessThanOrEqualTo(now)`-t: pontosan a határon a preview 200-at adott
    // üres listával („ingyen"), a `/change` 409-et. Éles órával majdnem
    // elérhetetlen, a befagyasztott órájú tesztek viszont pont ilyen
    // pillanatokat használnak.
    $end = $this->subscriptions->find($this->subscription->id)->currentPeriodEnd;

    Carbon::setTestNow($end);

    expect(fn () => $this->planner->preview($this->subscription->id, $this->business))
        ->toThrow(PeriodNotCurrent::class)
        ->and(fn () => $this->subscriptions->changeNow($this->subscription->id, $this->business, ChangeReason::CustomerRequest))
        ->toThrow(PeriodNotCurrent::class);
});

it('a jóváírás a RÉGI darabszámot hordozza, a terhelés az újat', function () {
    // Férőhelyes árakon (v1.34.1, HUMAN-QUEUE #172): flat ár nem hordoz
    // darabszámot, és a darabszám nem szorozza. Ugyanazok az összegek.
    [$seatPro, $seatBusiness] = seat_priced_versions($this->pro);

    // A sorok `quantity` mezőjét semmi nem mérte: a jóváírás „5 férőhely"
    // néven hordozhatott egy 3 férőhelyre számolt összeget, amiből az M1.4-ben
    // önmagában ellentmondó bizonylatsor lesz.
    Carbon::setTestNow(Carbon::parse('2026-03-01T00:00:00', 'Europe/Budapest'));

    $customerId = app(Customers::class)->create('Bővülő Kft.')->id;
    $subscription = $this->subscriptions->create($customerId, $seatPro, 'HUF', quantity: 3);
    $this->subscriptions->transition($subscription->id, SubscriptionState::Active, 'fizetve');

    Carbon::setTestNow(Carbon::parse('2026-03-16T00:00:00', 'Europe/Budapest'));
    $this->subscriptions->changeNow($subscription->id, $seatBusiness, ChangeReason::Upgrade, 5);

    $lines = $this->planner->forRecordedChange($subscription->id)->lines;

    expect($lines)->toHaveCount(2)
        // A jóváírás azt írja vissza, amit kiszámláztunk: három férőhelyet.
        ->and($lines[0]->quantity)->toBe(3)
        ->and($lines[0]->amount->amountMinor)->toBe(-48_000)
        // A terhelés az újat.
        ->and($lines[1]->quantity)->toBe(5)
        ->and($lines[1]->amount->amountMinor)->toBe(160_000);
});

it('az ütemezett fázis prorates jelzése a határ pillanatából dől el', function () {
    // Tárolt jelzés, amit az M1.4 tekintélyként olvas — `true`-ra írva ma
    // nem termel pénzt (a határon nyílt fázisnak nincs párja), tehát semmi
    // nem fogta. A próbaidőn belüli határra ütemezett váltásnál viszont
    // `false` a helyes: arra a periódusra nem állt ki bizonylat.
    Carbon::setTestNow(Carbon::parse('2026-03-01T00:00:00', 'Europe/Budapest'));

    $customerId = app(Customers::class)->create('Jelzés Kft.')->id;
    $trial = $this->subscriptions->create($customerId, $this->pro, 'HUF', trialDays: 40);

    // A periódus vége a próbaidőn BELÜL van, tehát az oda ütemezett váltás
    // egy nem számlázott periódusban nyílik.
    $this->subscriptions->scheduleChange($trial->id, $this->business);

    $boundary = $this->subscriptions->find($trial->id)->currentPeriodEnd;

    Carbon::setTestNow($boundary->copy()->addMinutes(5));
    $this->subscriptions->advancePeriod($trial->id);
    $this->subscriptions->applyDueSchedules();

    $phase = DB::table('subscription_phases')
        ->where('subscription_id', $trial->id)
        ->whereNull('ended_at')
        ->first();

    expect((bool) $phase->prorates)->toBeFalse();
});

it('használatalapú csomagRÓL sem arányosít, és a váltás nem történik meg', function () {
    // A kapu csak a CÉL csomag árát kérdezte. A jóváírás viszont a MEGELŐZŐ
    // fázis árából jön: egy metered csomagról flatre váltásnál a `/change`
    // végigírta a váltást — plan, item, fázis, outbox esemény —, és csak
    // utána, a visszaolvasásban utasított el 422-vel. Egy elutasított kérés,
    // ami megtörtént; és a rögzített fázispár utána örökre árazhatatlan,
    // tehát az M1.4 azt a periódust soha nem tudta volna kiszámlázni.
    $planId = DB::table('plan_versions')->where('id', $this->pro)->value('plan_id');

    $metered = $this->catalogue->draftVersion($planId);
    $this->catalogue->addPrice(
        $metered->id,
        $this->huf,
        'month',
        PricingModel::Metered,
        Money::of(50, $this->huf),
        PriceDefinition::metered(Money::of(50, $this->huf), 'api_calls'),
    );
    $this->catalogue->publish($metered->id);

    Carbon::setTestNow(Carbon::parse('2026-03-01T00:00:00', 'Europe/Budapest'));

    $customerId = app(Customers::class)->create('Használatalapú Kft.')->id;
    $subscription = $this->subscriptions->create($customerId, $metered->id, 'HUF');
    $this->subscriptions->transition($subscription->id, SubscriptionState::Active, 'fizetve');

    $changedEvents = DB::table('outbox_events')->where('name', 'subscription.changed')->count();

    Carbon::setTestNow(Carbon::parse('2026-03-16T00:00:00', 'Europe/Budapest'));

    expect(fn () => $this->planner->preview($subscription->id, $this->business))
        ->toThrow(NotProratableByDay::class)
        ->and(fn () => $this->subscriptions->changeNow($subscription->id, $this->business, ChangeReason::CustomerRequest))
        ->toThrow(NotProratableByDay::class);

    // Semmi nem történt meg.
    expect($this->subscriptions->find($subscription->id)->planVersionId)->toBe($metered->id)
        ->and(DB::table('subscription_phases')->where('subscription_id', $subscription->id)->count())->toBe(1)
        ->and((string) DB::table('subscription_items')
            ->where('subscription_id', $subscription->id)
            ->value('price_id'))
        ->toBe((string) DB::table('prices')->where('plan_version_id', $metered->id)->value('id'))
        ->and(DB::table('outbox_events')->where('name', 'subscription.changed')->count())
        ->toBe($changedEvents);

    // A határra ütemezve viszont megy, és ott nem is kell arányosítani.
    $this->subscriptions->scheduleChange($subscription->id, $this->business);

    $boundary = $this->subscriptions->find($subscription->id)->currentPeriodEnd;
    Carbon::setTestNow($boundary->copy()->addMinutes(5));
    $this->subscriptions->advancePeriod($subscription->id);
    $this->subscriptions->applyDueSchedules();

    expect($this->subscriptions->find($subscription->id)->planVersionId)->toBe($this->business)
        ->and($this->planner->forRecordedChange($subscription->id)->lines)->toBe([]);
});

it('az elutasított váltás nem zárja le a próbaidőt — a mennyiség és az árazás miatt sem', function () {
    // A komment azt ígérte, hogy a próbaidő lezárása MINDEN elutasítás után
    // fut — de az `assertQuantity()` és az `assertProratable()` alá került.
    // Egy elutasított kérés így is lezárta a próbaidőt, újrahorgonyzott,
    // eseményt írt és outboxra tett. A pénz nem romlott el tőle, de az
    // ígéret nem volt igaz.
    Carbon::setTestNow(Carbon::parse('2026-03-01T00:00:00', 'Europe/Budapest'));

    $customerId = app(Customers::class)->create('Elutasított próbás Kft.')->id;
    $trial = $this->subscriptions->create($customerId, $this->pro, 'HUF', trialDays: 14);

    Carbon::setTestNow($this->subscriptions->find($trial->id)->trialEnd->copy()->addMinutes(30));

    $events = DB::table('subscription_events')->where('subscription_id', $trial->id)->count();

    expect(fn () => $this->subscriptions->changeNow($trial->id, $this->business, ChangeReason::QuantityChange, 0))
        ->toThrow(InvalidArgumentException::class);

    expect(DB::table('subscriptions')->where('id', $trial->id)->value('state'))
        ->toBe(SubscriptionState::Trialing->value)
        ->and(DB::table('subscription_events')->where('subscription_id', $trial->id)->count())->toBe($events);
});

it('próbaidő alatt is ugyanaz a válasz: a preview nem ingyenez, ahol a váltás elutasít', function (
    bool $awayFromUsage,
) {
    // A preview árazás-ellenőrzését egyszer kivettem arra a mérésre, hogy a
    // kivétele egy tesztet sem mozdít. A mérés nem a kód halottságát mutatta,
    // hanem a teszt hiányát: az `amountOf()` csak azt a párt látja, ameddig a
    // ciklus eljut, és a ciklus a nem arányosító fázisnál — minden
    // próbaidőnél — korábban kilép. Próbaidőben a preview így 200-at adott
    // üres listával („ingyen"), a `/change` ugyanarra 422-t.
    $planId = DB::table('plan_versions')->where('id', $this->pro)->value('plan_id');

    $metered = $this->catalogue->draftVersion($planId);
    $this->catalogue->addPrice(
        $metered->id,
        $this->huf,
        'month',
        PricingModel::Metered,
        Money::of(50, $this->huf),
        PriceDefinition::metered(Money::of(50, $this->huf), 'api_calls'),
    );
    $this->catalogue->publish($metered->id);

    Carbon::setTestNow(Carbon::parse('2026-03-01T00:00:00', 'Europe/Budapest'));

    $customerId = app(Customers::class)->create('Próbás használatalapú Kft.')->id;

    [$from, $to] = $awayFromUsage ? [$metered->id, $this->business] : [$this->pro, $metered->id];

    $trial = $this->subscriptions->create($customerId, $from, 'HUF', trialDays: 14);

    expect($this->subscriptions->find($trial->id)->state)->toBe(SubscriptionState::Trialing);

    Carbon::setTestNow(Carbon::parse('2026-03-07T00:00:00', 'Europe/Budapest'));

    // Ugyanaz a kivétel mindkét végponton, egy állításban.
    expect(fn () => $this->planner->preview($trial->id, $to))
        ->toThrow(NotProratableByDay::class)
        ->and(fn () => $this->subscriptions->changeNow($trial->id, $to, ChangeReason::CustomerRequest))
        ->toThrow(NotProratableByDay::class);
})->with([
    'használatalapúRÓL' => [true],
    'használatalapúRA' => [false],
]);

it('a kontraktus a darabszám alsó korlátját a preview-n is kikényszeríti', function () {
    // A `ProrationPlanner` Domain-kontraktus, tehát kifejezetten a modulhatár:
    // egy konzolszkript vagy egy másik modul a HTTP-validátor nélkül éri el.
    // Nulla férőhelyre 16 000 jóváírást adott nulla terhelés ellenében,
    // negatívra 176 000 kitalált jóváírást.
    Carbon::setTestNow(Carbon::parse('2026-03-16T00:00:00', 'Europe/Budapest'));

    expect(fn () => $this->planner->preview($this->subscription->id, $this->business, 0))
        ->toThrow(InvalidArgumentException::class)
        ->and(fn () => $this->planner->preview($this->subscription->id, $this->business, -5))
        ->toThrow(InvalidArgumentException::class);
});

it('a próbaidőn belüli váltás nem arányosít, akkor sem, ha a fizetés korán beesett', function () {
    // A `proratesAt()` próbaidő-ága pénzt dönt el, és semmi nem mérte:
    // `return true`-ra cserélve a teljes készlet zöld maradt. Az ág elérhető —
    // az első fizetés a próbaidő harmadik napján beesik, tehát az állapot már
    // `active`, a `trial_end` viszont még a jövőben van.
    Carbon::setTestNow(Carbon::parse('2026-03-01T00:00:00', 'Europe/Budapest'));

    $customerId = app(Customers::class)->create('Korán fizető Kft.')->id;
    $trial = $this->subscriptions->create($customerId, $this->pro, 'HUF', trialDays: 14);

    // Az első fizetés a harmadik napon.
    Carbon::setTestNow(Carbon::parse('2026-03-04T00:00:00', 'Europe/Budapest'));
    $activated = $this->subscriptions->transition($trial->id, SubscriptionState::Active, 'első fizetés');

    expect($activated->state)->toBe(SubscriptionState::Active)
        ->and($activated->trialEnd->greaterThan(Carbon::now()))->toBeTrue();

    // Váltás az ötödik napon, még a próbaidőn belül.
    Carbon::setTestNow(Carbon::parse('2026-03-06T00:00:00', 'Europe/Budapest'));
    $this->subscriptions->changeNow($trial->id, $this->business, ChangeReason::CustomerRequest);

    $phase = DB::table('subscription_phases')
        ->where('subscription_id', $trial->id)
        ->whereNull('ended_at')
        ->first();

    // A jelzés a fázison, és a belőle következő üres sorlista: arra a
    // periódusra soha nem állt ki bizonylat.
    expect((bool) $phase->prorates)->toBeFalse()
        ->and($this->planner->forLastRecordedChange($trial->id)->lines)->toBe([]);
});

it('az előfizetés születése előtti ablakot nem fogadja el záruló periódusnak', function () {
    // A záruló periódus a horgonyból vezetődik le, a horgony viszont mozog: a
    // próbaidő vége a saját végére horgonyoz, tehát az „első fizetett periódus
    // előtti" ablak két hét, amit az előfizetés nem élt meg. A
    // `forLastRecordedChange()` erről az ablakról felelt, és az M1.4 futása
    // ezt kapta volna meg.
    Carbon::setTestNow(Carbon::parse('2026-03-01T00:00:00', 'Europe/Budapest'));

    $customerId = app(Customers::class)->create('Újszülött Kft.')->id;
    $trial = $this->subscriptions->create($customerId, $this->pro, 'HUF', trialDays: 14);

    Carbon::setTestNow(Carbon::parse('2026-03-15T00:00:01', 'Europe/Budapest'));
    $this->subscriptions->endExpiredTrials();

    $subscription = $this->subscriptions->find($trial->id);

    // A horgonyból levezetett „megelőző" ablak február közepe — az előfizetés
    // akkor még nem létezett.
    $beforeBirth = new Period(
        $subscription->currentPeriodStart->copy()->subMonth(),
        $subscription->currentPeriodStart,
    );

    // A születés előtti ablakot a planner utasítja el, nem egy külön őr: a
    // tárolt `previous_period_start` ilyen ablakot nem tud mondani.
    expect(fn () => $this->planner->forRecordedChange($trial->id, $beforeBirth))
        ->toThrow(PeriodNotOnBoundary::class);

    // És a visszaolvasás az aktuális periódusról felel, nem a nem létezőről.
    expect($this->planner->forLastRecordedChange($trial->id)->lines)->toBe([]);
});

it('használatalapú áron álló előfizetés a saját verziójára ugyanazt a hibát kapja mindkét végponton', function () {
    // A `preview()` az árazás-ellenőrzést a „már ezen a verzión van" elé
    // tette, a `changeNow()` fordítva: a preview 422-t adott („ez az ár nem
    // osztható fel, ütemezd a határra"), a `/change` 400-at („már ezen vagy").
    // Mindkettő elutasít, de a preview rossz tanácsot ad — és ez az állapot
    // valóságos, mert a határra ütemezett váltás használatalapú csomagra
    // kifejezetten megengedett.
    $planId = DB::table('plan_versions')->where('id', $this->pro)->value('plan_id');

    $metered = $this->catalogue->draftVersion($planId);
    $this->catalogue->addPrice(
        $metered->id,
        $this->huf,
        'month',
        PricingModel::Metered,
        Money::of(50, $this->huf),
        PriceDefinition::metered(Money::of(50, $this->huf), 'api_calls'),
    );
    $this->catalogue->publish($metered->id);

    Carbon::setTestNow(Carbon::parse('2026-03-01T00:00:00', 'Europe/Budapest'));

    $customerId = app(Customers::class)->create('Használaton álló Kft.')->id;
    $subscription = $this->subscriptions->create($customerId, $metered->id, 'HUF');
    $this->subscriptions->transition($subscription->id, SubscriptionState::Active, 'fizetve');

    Carbon::setTestNow(Carbon::parse('2026-03-16T00:00:00', 'Europe/Budapest'));

    $previewError = null;
    $changeError = null;

    try {
        $this->planner->preview($subscription->id, $metered->id);
    } catch (Throwable $e) {
        $previewError = $e::class;
    }

    try {
        $this->subscriptions->changeNow($subscription->id, $metered->id, ChangeReason::CustomerRequest);
    } catch (Throwable $e) {
        $changeError = $e::class;
    }

    expect($previewError)->not->toBeNull()
        ->and($previewError)->toBe($changeError);
});

it('a döntés és az írás közé érkező lemondásra a saját váltás sem nyit fázist', function () {
    // Az `applySchedule()` ugyanezt az őrt hordozza, és arra VAN teszt; a
    // `changeNow()`-éra nem volt — az állapot-tagot a feltételes UPDATE-ből
    // kivéve a teljes készlet zöld maradt. A két ág ugyanazt a veszélyt
    // védi: a terminál-ellenőrzés a tranzakción kívül olvasott soron fut, és
    // READ COMMITTED alatt egy azután commitolt lemondás láthatatlan.
    Carbon::setTestNow(Carbon::parse('2026-03-16T00:00:00', 'Europe/Budapest'));

    $cancelled = false;

    DB::beforeExecuting(function (string $query) use (&$cancelled): void {
        if ($cancelled || ! str_contains($query, 'update "subscriptions" set "plan_version_id"')) {
            return;
        }

        $cancelled = true;

        DB::table('subscriptions')->where('id', $this->subscription->id)->update([
            'state' => 'canceled',
            'ended_at' => Carbon::now(),
        ]);
    });

    expect(fn () => $this->subscriptions->changeNow($this->subscription->id, $this->business, ChangeReason::CustomerRequest))
        ->toThrow(ConcurrentStateChange::class);

    expect(DB::table('subscription_phases')
        ->where('subscription_id', $this->subscription->id)
        ->where('plan_version_id', $this->business)
        ->count())->toBe(0);
});
