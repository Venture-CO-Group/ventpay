<?php

declare(strict_types=1);

use App\Modules\Billing\Domain\Contracts\BillingDocuments;
use App\Modules\Billing\Domain\Contracts\BillingRun;
use App\Modules\Billing\Domain\Contracts\ProrationPlanner;
use App\Modules\Billing\Domain\Documents\DocumentStatus;
use App\Modules\Billing\Domain\Proration\PeriodNotOnBoundary;
use App\Modules\Catalog\Domain\Contracts\Catalogue;
use App\Modules\Catalog\Domain\Pricing\PricingModel;
use App\Modules\Customers\Domain\Contracts\Customers;
use App\Modules\Platform\Domain\Contracts\TenantContext;
use App\Modules\Platform\Domain\Money\Currency;
use App\Modules\Platform\Domain\Money\Money;
use App\Modules\Platform\Domain\Tenancy\Mode;
use App\Modules\Platform\Infrastructure\Eloquent\Tenant;
use App\Modules\Subscriptions\Domain\ChangeReason;
use App\Modules\Subscriptions\Domain\Contracts\Subscriptions;
use App\Modules\Subscriptions\Domain\Period;
use App\Modules\Subscriptions\Domain\SubscriptionState;
use Illuminate\Database\QueryException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Concerns\RefreshesSchema;

uses(RefreshesSchema::class);

/**
 * Spec 10: a számlázási futás minden lépése idempotens és folytatható.
 */
beforeEach(function () {
    $this->context = app(TenantContext::class);
    $this->catalogue = app(Catalogue::class);
    $this->subscriptions = app(Subscriptions::class);
    $this->run = app(BillingRun::class);
    $this->documents = app(BillingDocuments::class);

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

    $this->customerId = untaxed_customer(app(Customers::class)->create('Kovács Bt.')->id);
    $this->subscription = $this->subscriptions->create($this->customerId, $this->pro, 'HUF');
    $this->subscriptions->transition($this->subscription->id, SubscriptionState::Active, 'fizetve');
});

afterEach(fn () => Carbon::setTestNow());

/** A periódus végén futó seprés, ahogy az ütemező hívná. */
function sweep_at(string $moment): int
{
    Carbon::setTestNow(Carbon::parse($moment, 'Europe/Budapest'));

    return test()->run->execute(Carbon::now());
}

it('a záruló periódusra egyetlen draft dokumentumot állít ki, a periódus eleji plan díjával', function () {
    // Az M1.3 kimondott szerződése: az alapsor a periódus ELEJI fázis planjéé.
    expect(sweep_at('2026-04-01T00:05:00'))->toBe(1);

    $document = DB::table('billing_documents')->where('subscription_id', $this->subscription->id)->first();

    expect($document)->not->toBeNull()
        ->and($document->status)->toBe(DocumentStatus::Draft->value)
        ->and((int) $document->total_minor)->toBe(31_000)
        ->and($document->currency)->toBe('HUF');

    $lines = DB::table('billing_document_lines')
        ->where('billing_document_id', $document->id)
        ->orderBy('line_number')
        ->get();

    expect($lines)->toHaveCount(1)
        ->and($lines[0]->kind)->toBe('subscription')
        ->and((int) $lines[0]->amount_minor)->toBe(31_000)
        ->and((int) $lines[0]->unit_amount_minor)->toBe(31_000)
        ->and((int) $lines[0]->quantity)->toBe(1);
});

it('ugyanarra a periódusra kétszer futtatva EGY dokumentum marad', function () {
    // Az idempotencia gerince: a futás nap közben is biztonságosan
    // újraindítható.
    expect(sweep_at('2026-04-01T00:05:00'))->toBe(1);
    expect(sweep_at('2026-04-01T02:05:00'))->toBe(0);

    expect(DB::table('billing_documents')->where('subscription_id', $this->subscription->id)->count())->toBe(1);
});

it('a félidei váltás arányosítási sorai a bizonylatra kerülnek, és az összeg stimmel', function () {
    // 31 000 alap (Pro, a periódus eleji fázis) − 16 000 jóváírás
    // + 32 000 terhelés = 47 000.
    Carbon::setTestNow(Carbon::parse('2026-03-16T00:00:00', 'Europe/Budapest'));
    $this->subscriptions->changeNow($this->subscription->id, $this->business, ChangeReason::CustomerRequest);

    expect(sweep_at('2026-04-01T00:05:00'))->toBe(1);

    $document = DB::table('billing_documents')->where('subscription_id', $this->subscription->id)->first();

    $lines = DB::table('billing_document_lines')
        ->where('billing_document_id', $document->id)
        ->orderBy('line_number')
        ->get();

    expect(array_map(fn ($line): int => (int) $line->amount_minor, $lines->all()))
        ->toBe([31_000, -16_000, 32_000])
        ->and(array_map(fn ($line): string => $line->kind, $lines->all()))
        ->toBe(['subscription', 'proration_credit', 'proration_debit'])
        ->and((int) $document->total_minor)->toBe(47_000);
});

it('a megszakított futás folytatható: nem duplikál és nem hagy ki', function () {
    // A futás elemenként halad, és a felénél kilövik. Az újraindítás a
    // félbehagyottat fejezi be, a késznek nem esik neki még egyszer.
    $second = $this->subscriptions->create($this->customerId, $this->pro, 'HUF');
    $this->subscriptions->transition($second->id, SubscriptionState::Active, 'fizetve');

    $third = $this->subscriptions->create($this->customerId, $this->pro, 'HUF');
    $this->subscriptions->transition($third->id, SubscriptionState::Active, 'fizetve');

    Carbon::setTestNow(Carbon::parse('2026-04-01T00:05:00', 'Europe/Budapest'));

    $written = 0;

    DB::beforeExecuting(function (string $query) use (&$written): void {
        if (! str_contains($query, 'insert into "billing_documents"')) {
            return;
        }

        $written++;

        if ($written === 2) {
            throw new RuntimeException('a futást kilőtték');
        }
    });

    // Az első elem elkészül, a második elhasal, a harmadik folytatódik.
    $this->run->execute(Carbon::now());

    $documents = DB::table('billing_documents')->count();

    // Újraindítás: a hiányzót pótolja, a meglévőket nem duplikálja.
    $this->run->execute(Carbon::now());

    expect(DB::table('billing_documents')->count())->toBe(3)
        ->and($documents)->toBeLessThan(3)
        ->and(DB::table('billing_documents')->distinct()->count('subscription_id'))->toBe(3);
});

it('a véglegesített bizonylat összegei fagyottak, és sort sem lehet hozzáadni', function () {
    // Spec 10.2: az `open` dokumentum sorai nem módosíthatók, csak jóváíró
    // dokumentummal ellentételezhetők.
    expect(sweep_at('2026-04-01T00:05:00'))->toBe(1);

    $document = DB::table('billing_documents')->where('subscription_id', $this->subscription->id)->first();

    $this->documents->finalize($document->id);

    DB::statement('savepoint before_write');

    expect(fn () => DB::table('billing_document_lines')
        ->where('billing_document_id', $document->id)
        ->update(['amount_minor' => 1]))->toThrow(QueryException::class);

    DB::statement('rollback to savepoint before_write');

    expect(fn () => DB::table('billing_documents')
        ->where('id', $document->id)
        ->update(['total_minor' => 1]))->toThrow(QueryException::class);

    DB::statement('rollback to savepoint before_write');

    expect((int) DB::table('billing_documents')->where('id', $document->id)->value('total_minor'))
        ->toBe(31_000);
});

it('a sztornózás az eredetit érintetlenül hagyja, és ellentételezést kér', function () {
    // Spec 10.2: a `void` végállapot, és az eredeti sorai bitre ugyanazok
    // maradnak — a javítás ellentételező dokumentum, nem átírás.
    expect(sweep_at('2026-04-01T00:05:00'))->toBe(1);

    $document = DB::table('billing_documents')->where('subscription_id', $this->subscription->id)->first();
    $this->documents->finalize($document->id);

    $before = DB::table('billing_document_lines')
        ->where('billing_document_id', $document->id)
        ->orderBy('line_number')
        ->get()
        ->map(fn ($line): array => ['kind' => $line->kind, 'amount' => (int) $line->amount_minor])
        ->all();

    $this->documents->void($document->id, 'téves kiállítás');

    $after = DB::table('billing_document_lines')
        ->where('billing_document_id', $document->id)
        ->orderBy('line_number')
        ->get()
        ->map(fn ($line): array => ['kind' => $line->kind, 'amount' => (int) $line->amount_minor])
        ->all();

    expect($after)->toBe($before)
        ->and(DB::table('billing_documents')->where('id', $document->id)->value('status'))
        ->toBe(DocumentStatus::Void->value)
        ->and(DB::table('billing_documents')->where('id', $document->id)->value('voided_at'))->not->toBeNull()
        // A ledger ellentételezését esemény kéri, nem közvetlen hívás.
        ->and(DB::table('outbox_events')->where('name', 'billing_document.voided')->count())->toBe(1);
});

it('a draft dokumentumot nem lehet sztornózni — nincs mit ellentételezni', function () {
    expect(sweep_at('2026-04-01T00:05:00'))->toBe(1);

    $document = DB::table('billing_documents')->where('subscription_id', $this->subscription->id)->first();

    expect(fn () => $this->documents->void($document->id, 'korai'))
        ->toThrow(InvalidArgumentException::class);
});

it('ugyanarra a periódusra másodszor bizonylatot az adatbázis nem enged', function () {
    // Ez az a garancia, ami a párhuzamos futást biztonságossá teszi. Valódi
    // többfolyamatos versenyt itt nem tudunk futtatni — egy tranzakción
    // belüli injektálás nem verseny, mert ugyanaz a tranzakció gördíti
    // vissza —, tehát azt mérjük, amitől a verseny nem tud duplikálni: az
    // egyediségi index. Az alkalmazás a zárral tartott létezés-ellenőrzéssel
    // ide el sem jut; ez a hálója annak, ami a zárat megkerüli.
    expect(sweep_at('2026-04-01T00:05:00'))->toBe(1);

    $document = DB::table('billing_documents')->where('subscription_id', $this->subscription->id)->first();

    DB::statement('savepoint before_duplicate');

    expect(fn () => DB::table('billing_documents')->insert([
        'id' => (string) Str::uuid(),
        'tenant_id' => $this->tenant->id,
        'subscription_id' => $this->subscription->id,
        'customer_id' => $this->customerId,
        'status' => 'draft',
        'currency' => 'HUF',
        'period_start' => $document->period_start,
        'period_end' => $document->period_end,
        'total_minor' => 31_000,
        'created_at' => Carbon::now(),
        'updated_at' => Carbon::now(),
    ]))->toThrow(QueryException::class);

    DB::statement('rollback to savepoint before_duplicate');

    expect(DB::table('billing_documents')->where('subscription_id', $this->subscription->id)->count())->toBe(1);
});

it('nem számlázott periódusra nem állít ki bizonylatot', function () {
    // Próbaidő: ez az egyetlen periódus, amire soha nem küldünk számlát.
    Carbon::setTestNow(Carbon::parse('2026-03-01T00:00:00', 'Europe/Budapest'));

    $trial = $this->subscriptions->create($this->customerId, $this->pro, 'HUF', trialDays: 14);

    // Április 1-jén a fizetős előfizetés periódusa lezárul, a próbaidősé —
    // ami a próbaidő végére horgonyzott — még nem.
    expect(sweep_at('2026-04-01T00:05:00'))->toBe(1);

    expect(DB::table('billing_documents')->where('subscription_id', $trial->id)->count())->toBe(0)
        ->and(DB::table('billing_documents')->where('subscription_id', $this->subscription->id)->count())
        ->toBe(1);
});

it('a futás csak a saját tenant előfizetéseit számlázza', function () {
    $beta = $this->context->runFor($this->tenant->id, fn () => Tenant::create([
        'slug' => 'beta', 'name' => 'Beta Kft.', 'timezone' => 'Europe/Budapest',
    ]), Mode::Test);

    $this->context->bind($beta->id, Mode::Test);

    $betaPlan = $this->catalogue->createPlan('ventstudio', 'pro', 'Pro');
    $betaVersion = $this->catalogue->draftVersion($betaPlan->id);
    $this->catalogue->addPrice($betaVersion->id, $this->huf, 'month', PricingModel::Flat, Money::of(9_900, $this->huf));
    $this->catalogue->publish($betaVersion->id);

    Carbon::setTestNow(Carbon::parse('2026-03-01T00:00:00', 'Europe/Budapest'));
    $betaCustomer = untaxed_customer(app(Customers::class)->create('Beta ügyfél')->id);
    $betaSubscription = $this->subscriptions->create($betaCustomer, $betaVersion->id, 'HUF');
    $this->subscriptions->transition($betaSubscription->id, SubscriptionState::Active, 'fizetve');

    $this->context->bind($this->tenant->id, Mode::Test);

    expect(sweep_at('2026-04-01T00:05:00'))->toBe(1);

    $this->context->bind($beta->id, Mode::Test);

    expect(DB::table('billing_documents')->where('subscription_id', $betaSubscription->id)->count())->toBe(0);
});

it('a bizonylat és a görgetés közt kilőtt futás folytatásakor kihagy, nem duplikál', function () {
    // Ez a kihagyás valódi esete: a bizonylat megvan, a periódus még nem
    // gördült, tehát az előfizetés a következő futásnak is esedékes. Az index
    // itt csak a háló — ha a futás nem nézné meg a zárral a kezében, hogy van
    // már bizonylat, minden folytatás egyediségi ütközésbe futna, és
    // Postgresben az a saját könyvelését is megmérgezné.
    $killed = false;

    DB::beforeExecuting(function (string $query) use (&$killed): void {
        // Az oszlopok sorrendjétől független: a görgetés az, ami a periódus
        // kezdetét írja, akárhányadik oszlopként teszi.
        if ($killed
            || ! str_contains($query, 'update "subscriptions" set')
            || ! str_contains($query, '"current_period_start"')) {
            return;
        }

        $killed = true;

        throw new RuntimeException('a futást a görgetés előtt kilőtték');
    });

    expect(sweep_at('2026-04-01T00:05:00'))->toBe(0);

    // A bizonylat visszagördült a tranzakcióval, tehát még nincs.
    expect(DB::table('billing_documents')->count())->toBe(0)
        ->and(DB::table('billing_run_items')->where('status', 'failed')->count())->toBe(1);

    // A folytatás befejezi: egy bizonylat, gördült periódus.
    expect(sweep_at('2026-04-01T01:05:00'))->toBe(1);

    expect(DB::table('billing_documents')->where('subscription_id', $this->subscription->id)->count())->toBe(1)
        ->and($this->subscriptions->find($this->subscription->id)->currentPeriodStart->equalTo(
            Carbon::parse('2026-04-01T00:00:00', 'Europe/Budapest')
        ))->toBeTrue();
});

it('minden előfizetés-állapotra kimondott, összeggel mért számlázási döntés van', function (
    array $path,
    int $expectedDocuments,
    int $expectedTotal,
) {
    // A futás korábban a visszatekintő kérdést tette fel
    // (`hasDocumentForPeriod()`) a magáé helyett (`isBillable()`). A kettő a
    // `past_due`-n tér el: a márciusban elutasított kártyájú vevő májusban
    // kapott egy MÁSODIK bizonylatot, miközben a dunning még az elsőt
    // kergette. A mutáció mindkét irányban túlélte a készletet — tehát nem
    // rossz döntés született, hanem semmilyen.
    foreach ($path as $state) {
        $this->subscriptions->transition($this->subscription->id, $state, 'teszt');
    }

    expect(sweep_at('2026-04-01T00:05:00'))->toBe($expectedDocuments);

    $documents = DB::table('billing_documents')->where('subscription_id', $this->subscription->id);

    expect($documents->count())->toBe($expectedDocuments)
        ->and((int) $documents->sum('total_minor'))->toBe($expectedTotal);
})->with([
    'active — számlázunk' => [[], 1, 31_000],
    'past_due — a meglévőt kergetjük, nem adunk másikat' => [[SubscriptionState::PastDue], 0, 0],
    'unpaid — a dunning kimerült' => [[SubscriptionState::PastDue, SubscriptionState::Unpaid], 0, 0],
    'paused — épp azért szünetel' => [[SubscriptionState::Paused], 0, 0],
]);

it('a nem számlázott előfizetés periódusa nem gördül tovább', function () {
    // Az előfizetés akkor kap új periódust, ha az előzőt kiszámláztuk. Egy
    // past_due előfizetést továbbgörgetve ott maradna egy hónap, amit soha
    // senki nem számlázott ki — és utólag nem is tudna, mert a futás mindig
    // csak azt a periódust nézi, amiben az előfizetés éppen van.
    $before = $this->subscriptions->find($this->subscription->id);

    $this->subscriptions->transition($this->subscription->id, SubscriptionState::PastDue, 'kártya elutasítva');

    expect(sweep_at('2026-04-01T00:05:00'))->toBe(0);

    $after = $this->subscriptions->find($this->subscription->id);

    expect($after->currentPeriodStart->equalTo($before->currentPeriodStart))->toBeTrue()
        ->and($after->currentPeriodEnd->equalTo($before->currentPeriodEnd))->toBeTrue();

    // És amint kifizeti, a periódus kiszámlázódik — nem veszett el.
    $this->subscriptions->transition($this->subscription->id, SubscriptionState::Active, 'fizetés beérkezett');

    expect(sweep_at('2026-04-01T02:05:00'))->toBe(1)
        ->and((int) DB::table('billing_documents')
            ->where('subscription_id', $this->subscription->id)
            ->sum('total_minor'))->toBe(31_000);
});

it('a véglegesített bizonylatot nem lehet törölni — a jog sincs meg hozzá', function () {
    // A fagyasztó trigger UPDATE-re véd. Törlésre nem — és a soroké kaszkád,
    // tehát egy `delete` nyomtalanul eltüntetett volna egy kiállított
    // pénzügyi bizonylatot. A ledger, az auditnapló és az előfizetés-események
    // mind ugyanígy, a jog hiányával kapják a megváltoztathatatlanságot.
    foreach (['billing_documents', 'billing_document_lines'] as $table) {
        $granted = DB::selectOne(
            'select has_table_privilege(current_user, ?, ?) as granted',
            [$table, 'delete']
        );

        expect($granted->granted)->toBeFalse("{$table}: van törlési jog");
    }

    expect(sweep_at('2026-04-01T00:05:00'))->toBe(1);

    $document = DB::table('billing_documents')->where('subscription_id', $this->subscription->id)->first();
    $this->documents->finalize($document->id);

    DB::statement('savepoint before_delete');

    expect(fn () => DB::table('billing_documents')->where('id', $document->id)->delete())
        ->toThrow(QueryException::class);

    DB::statement('rollback to savepoint before_delete');

    expect(DB::table('billing_documents')->where('id', $document->id)->exists())->toBeTrue()
        ->and(DB::table('billing_document_lines')->where('billing_document_id', $document->id)->count())->toBe(1);
});

it('a státuszgráfot az adatbázis őrzi, nem csak a szolgáltatás', function (
    string $from,
    string $to,
    bool $allowed,
) {
    // A `void()` a `paid` bizonylatot is elfogadta, és kiment az
    // ellentételezési esemény ténylegesen beszedett pénzre. A DB-ben
    // ugyanakkor semmi nem zárta le a gráfot: nyers UPDATE-tel a `void → open`
    // vissza-sztornózás is átcsúszott.
    expect(sweep_at('2026-04-01T00:05:00'))->toBe(1);

    $document = DB::table('billing_documents')->where('subscription_id', $this->subscription->id)->first();

    if ($from !== 'draft') {
        $this->documents->finalize($document->id);
    }

    if ($from !== 'draft' && $from !== 'open') {
        DB::table('billing_documents')->where('id', $document->id)->update([
            'status' => $from,
            'voided_at' => $from === 'void' ? Carbon::now() : null,
            // A `written_off_at` a `voided_at` párja: a
            // `billing_documents_written_off_consistently` kényszer köti a
            // státuszhoz, és előbb szólal meg, mint a trigger. Nélküle nem a
            // gráfot mérnénk, hanem a kényszert.
            'written_off_at' => $from === 'uncollectible' ? Carbon::now() : null,
        ]);
    }

    DB::statement('savepoint before_move');

    // A `finalized_at`-et is állítjuk, mert a
    // `billing_documents_finalized_consistently` kényszer előbb fogna, mint a
    // trigger — és akkor nem azt mérnénk, amit hiszünk.
    $move = fn () => DB::table('billing_documents')->where('id', $document->id)->update([
        'status' => $to,
        'finalized_at' => $to === 'draft' ? null : Carbon::now(),
        'voided_at' => $to === 'void' ? Carbon::now() : null,
        'written_off_at' => $to === 'uncollectible' ? Carbon::now() : null,
    ]);

    if ($allowed) {
        $move();
        expect(DB::table('billing_documents')->where('id', $document->id)->value('status'))->toBe($to);
    } else {
        expect($move)->toThrow(QueryException::class);
    }

    DB::statement('rollback to savepoint before_move');
})->with([
    'draft → open' => ['draft', 'open', true],
    'draft → paid — kihagyja a kiállítást' => ['draft', 'paid', false],
    'open → paid' => ['open', 'paid', true],
    'open → uncollectible' => ['open', 'uncollectible', true],
    'paid → void — az beszedett pénz, az visszatérítés' => ['paid', 'void', false],
    'void → open — vissza-sztornózás' => ['void', 'open', false],
]);

it('kiállított bizonylatot csak nyitott állapotból lehet sztornózni', function () {
    expect(sweep_at('2026-04-01T00:05:00'))->toBe(1);

    $document = DB::table('billing_documents')->where('subscription_id', $this->subscription->id)->first();
    $this->documents->finalize($document->id);

    DB::table('billing_documents')->where('id', $document->id)->update(['status' => 'paid']);

    expect(fn () => $this->documents->void($document->id, 'mégsem'))
        ->toThrow(InvalidArgumentException::class);

    expect(DB::table('outbox_events')->where('name', 'billing_document.voided')->count())->toBe(0);
});

it('a bizonylat kiállítása auditsort hagy, az összeggel együtt', function () {
    expect(sweep_at('2026-04-01T00:05:00'))->toBe(1);

    $document = DB::table('billing_documents')->where('subscription_id', $this->subscription->id)->first();

    $audit = DB::table('audit_logs')
        ->where('action', 'billing_document.raised')
        ->where('resource_id', $document->id)
        ->first();

    expect($audit)->not->toBeNull()
        ->and($audit->changes)->toContain('31000')
        ->and($audit->changes)->toContain('HUF');
});

it('a véglegesítés elutasítja azt a bizonylatot, aminek a sorai nem adják ki a fejét', function () {
    // A fagyasztás azt zárja be, amit a FEJ állít — a sorok külön íródnak. Ez
    // az utolsó pillanat, amikor a kettő egy összeadás áráért egymáshoz
    // köthető, és az elutasítás itt még azt jelenti, hogy semmi nem történt.
    expect(sweep_at('2026-04-01T00:05:00'))->toBe(1);

    $document = DB::table('billing_documents')->where('subscription_id', $this->subscription->id)->first();

    // Egy sor eltűnik a draftból — amit a draft állapot megenged.
    DB::table('billing_document_lines')->where('billing_document_id', $document->id)->update([
        'unit_amount_minor' => 1,
        'amount_minor' => 1,
    ]);

    expect(fn () => $this->documents->finalize($document->id))
        ->toThrow(InvalidArgumentException::class);

    expect(DB::table('billing_documents')->where('id', $document->id)->value('status'))->toBe('draft')
        ->and(DB::table('billing_documents')->where('id', $document->id)->value('finalized_at'))->toBeNull();
});

it('a véglegesítés feltételes: közben megsztornózott bizonylatot nem nyit ki', function () {
    // A `where status = 'draft'` a döntés és az írás közé érkező sztornóra
    // való: nélküle a véglegesítés felülírná, és egy sztornózott bizonylat
    // visszatérne fizetendőnek.
    expect(sweep_at('2026-04-01T00:05:00'))->toBe(1);

    $document = DB::table('billing_documents')->where('subscription_id', $this->subscription->id)->first();

    $voided = false;

    DB::beforeExecuting(function (string $query) use (&$voided, $document): void {
        if ($voided || ! str_contains($query, 'update "billing_documents" set "status" = ?, "finalized_at"')) {
            return;
        }

        $voided = true;

        DB::table('billing_documents')->where('id', $document->id)->update([
            'status' => 'void',
            'voided_at' => Carbon::now(),
        ]);
    });

    expect(fn () => $this->documents->finalize($document->id))
        ->toThrow(InvalidArgumentException::class);

    // A bizonylat NEM nyílt ki. A beékelt sztornó maga is visszagördül a
    // tranzakcióval — ezért marad `draft` —, de épp ez a lényeg: a feltételes
    // UPDATE nélkül a véglegesítés felülírta volna, és minden más írása
    // (auditsor, outbox esemény) meg is maradt volna.
    expect(DB::table('billing_documents')->where('id', $document->id)->value('status'))->toBe('draft')
        ->and(DB::table('billing_documents')->where('id', $document->id)->value('finalized_at'))->toBeNull()
        ->and(DB::table('outbox_events')->where('name', 'billing_document.finalized')->count())->toBe(0);
});

it('a zár a lekérdezésben is ott van — a futás központi versenyvédelme', function () {
    // Valódi többfolyamatos versenyt egy tesztben nem lehet futtatni, tehát a
    // garanciát magára a kibocsátott lekérdezésre állítjuk. A `for update`
    // eltávolítása eddig egyetlen tesztet sem tört el, pedig ez az, ami miatt
    // két futás nem gördíti át ugyanazt a periódust.
    $statements = [];

    DB::listen(function ($query) use (&$statements): void {
        if (str_contains($query->sql, 'from "subscriptions"')) {
            $statements[] = $query->sql;
        }
    });

    $this->subscriptions->lockAndFind($this->subscription->id);

    expect(collect($statements)->contains(fn (string $sql): bool => str_contains($sql, 'for update')))
        ->toBeTrue();
});

it('a sor összege az egységár és a darabszám szorzata — a DB is ezt mondja', function () {
    // A számlázó az egységárat szorozza a darabszámmal. Egy sor, aminek az
    // összege nem ez a szorzat, olyan sor, amit valaki más aritmetikája
    // újraáraz — és az arányosítási sorok pont ilyenek voltak: a darabszámmal
    // már felszorzott, majd napokra vágott összeg mellett a `quantity` a
    // férőhelyszámot mondta.
    expect(sweep_at('2026-04-01T00:05:00'))->toBe(1);

    $document = DB::table('billing_documents')->where('subscription_id', $this->subscription->id)->first();

    DB::statement('savepoint before_bad_line');

    expect(fn () => DB::table('billing_document_lines')->insert([
        'id' => (string) Str::uuid(),
        'tenant_id' => $this->tenant->id,
        'billing_document_id' => $document->id,
        'line_number' => 99,
        'kind' => 'one_time',
        'quantity' => 5,
        'unit_amount_minor' => 1_000,
        // Ötezernek kellene lennie.
        'amount_minor' => 1_000,
        'currency' => 'HUF',
        'period_start' => $document->period_start,
        'period_end' => $document->period_end,
        'tax_point_at' => $document->period_start,
        'created_at' => Carbon::now(),
        'updated_at' => Carbon::now(),
    ]))->toThrow(QueryException::class);

    DB::statement('rollback to savepoint before_bad_line');

    // És a bizonylat feje is: total = subtotal + discount + tax.
    expect(fn () => DB::table('billing_documents')->where('id', $document->id)->update([
        'subtotal_minor' => 10_000,
    ]))->toThrow(QueryException::class);

    DB::statement('rollback to savepoint before_bad_line');

    // A sor pénzneme a bizonylaté, és ezt is a DB tartja.
    expect(fn () => DB::table('billing_document_lines')->insert([
        'id' => (string) Str::uuid(),
        'tenant_id' => $this->tenant->id,
        'billing_document_id' => $document->id,
        'line_number' => 98,
        'kind' => 'one_time',
        'quantity' => 1,
        'unit_amount_minor' => 1_000,
        'amount_minor' => 1_000,
        'currency' => 'EUR',
        'period_start' => $document->period_start,
        'period_end' => $document->period_end,
        'tax_point_at' => $document->period_start,
        'created_at' => Carbon::now(),
        'updated_at' => Carbon::now(),
    ]))->toThrow(QueryException::class);

    DB::statement('rollback to savepoint before_bad_line');
});

it('a periódusvégén lemondó vevő utolsó hónapját kiszámlázzuk — a futás megy előbb', function () {
    // A futás hátralékos: a bizonylat a ZÁRULÓ periódusra szól, tehát az a
    // hónap valódi, kiszolgált árbevétel. Eddig elveszett: a futás megírta a
    // bizonylatot, aztán a periódusgörgetés elutasított egy olyan
    // előfizetést, ami épp nem gördül — és a kész számlát visszavitte
    // magával. Minden órában, ugyanúgy, örökre.
    $this->subscriptions->cancel($this->subscription->id, immediately: false, reason: 'a vevő felmondott');

    expect(sweep_at('2026-04-01T00:05:00'))->toBe(1);

    expect((int) DB::table('billing_documents')
        ->where('subscription_id', $this->subscription->id)
        ->sum('total_minor'))->toBe(31_000);

    // És a lemondási seprés még mindig megtalálja a határon — a futás nem
    // gördítette el alóla a periódust.
    expect($this->subscriptions->endDueCancellations())->toBe(1)
        ->and($this->subscriptions->find($this->subscription->id)->state)->toBe(SubscriptionState::Canceled);

    // A másodszori futás már nem talál semmit.
    expect(sweep_at('2026-04-01T02:05:00'))->toBe(0)
        ->and(DB::table('billing_documents')->where('subscription_id', $this->subscription->id)->count())->toBe(1);
});

it('a periódusvégén lemondó vevő utolsó hónapját kiszámlázzuk — a seprés megy előbb', function () {
    // Ez a valóságos sorrend: a `routes/console.php` óránként hívja a
    // lemondási seprést. Utána az előfizetés végállapotú, és a kiválasztás
    // eddig az állapot alapján zárta ki — némán, véglegesen.
    $this->subscriptions->cancel($this->subscription->id, immediately: false, reason: 'a vevő felmondott');

    Carbon::setTestNow(Carbon::parse('2026-04-01T00:05:00', 'Europe/Budapest'));
    expect($this->subscriptions->endDueCancellations())->toBe(1);

    expect(sweep_at('2026-04-01T00:06:00'))->toBe(1);

    expect((int) DB::table('billing_documents')
        ->where('subscription_id', $this->subscription->id)
        ->sum('total_minor'))->toBe(31_000);

    expect(sweep_at('2026-04-01T02:05:00'))->toBe(0);
});

it('az azonnal lemondó vevő a leszolgált napokat fizeti, nem a teljes hónapot és nem nullát', function () {
    // Március 16-án mond fel: tizenöt nap szolgálat egy harmincegy naposból.
    // Eddig nulla bizonylat keletkezett, nyom nélkül.
    Carbon::setTestNow(Carbon::parse('2026-03-16T00:00:00', 'Europe/Budapest'));
    $this->subscriptions->cancel($this->subscription->id, immediately: true, reason: 'a vevő felmondott');

    expect(sweep_at('2026-03-16T01:00:00'))->toBe(1);

    $document = DB::table('billing_documents')->where('subscription_id', $this->subscription->id)->first();

    // 31 000 × 15/31 = 15 000.
    expect((int) $document->total_minor)->toBe(15_000)
        ->and(Carbon::parse((string) $document->period_end)->equalTo(
            Carbon::parse('2026-03-16T00:00:00', 'Europe/Budapest')
        ))->toBeTrue();

    $line = DB::table('billing_document_lines')->where('billing_document_id', $document->id)->first();

    expect($line->kind)->toBe('subscription')
        ->and((int) $line->amount_minor)->toBe(15_000)
        ->and((int) $line->unit_amount_minor)->toBe(15_000)
        ->and((int) $line->quantity)->toBe(1);

    // És nem számlázzuk újra.
    expect(sweep_at('2026-03-17T01:00:00'))->toBe(0);
});

it('a tízfős előfizetés a férőhelyek szorzatával számlázódik, nem egyáron', function () {
    // Az alapsor — a számla legnagyobb tétele — férőhelyszorzása sehol nem
    // volt mérve: a `times($opening->quantity)` → `times(1)` mutáció a teljes
    // készletet zölden hagyta, miközben egy tízfős előfizetés tizedáron
    // számlázódott volna.
    Carbon::setTestNow(Carbon::parse('2026-03-01T00:00:00', 'Europe/Budapest'));

    $team = $this->subscriptions->create($this->customerId, $this->pro, 'HUF', quantity: 10);
    $this->subscriptions->transition($team->id, SubscriptionState::Active, 'fizetve');

    expect(sweep_at('2026-04-01T00:05:00'))->toBe(2);

    $document = DB::table('billing_documents')->where('subscription_id', $team->id)->first();
    $line = DB::table('billing_document_lines')->where('billing_document_id', $document->id)->first();

    expect((int) $document->total_minor)->toBe(310_000)
        ->and((int) $line->quantity)->toBe(10)
        ->and((int) $line->unit_amount_minor)->toBe(31_000)
        ->and((int) $line->amount_minor)->toBe(310_000);
});

it('egymást követő periódusokat külön-külön számláz — egy ismétlődő motor ismétlődik', function () {
    // Egyetlen teszt sem számlázott két egymást követő periódust: a
    // `documentExists()` periódus-feltételét kivéve a készlet zöld maradt,
    // pedig akkor minden előfizetés az ÉLETÉBEN egyetlen számlát kapna.
    expect(sweep_at('2026-04-01T00:05:00'))->toBe(1);
    expect(sweep_at('2026-05-01T00:05:00'))->toBe(1);
    expect(sweep_at('2026-06-01T00:05:00'))->toBe(1);

    $documents = DB::table('billing_documents')
        ->where('subscription_id', $this->subscription->id)
        ->orderBy('period_start')
        ->get();

    expect($documents)->toHaveCount(3)
        ->and((int) $documents->sum('total_minor'))->toBe(93_000)
        ->and($documents->pluck('period_start')->unique())->toHaveCount(3);
});

it('a számlázhatatlan bizonylat hangos hiba, nem néma kihagyás', function () {
    // Nulla soros bizonylat helyett kivétel — de a `return null` mutáció
    // túlélte a készletet, tehát a különbség nem volt mérve. A néma kihagyás
    // ráadásul a periódust is továbbgörgette volna.
    Carbon::setTestNow(Carbon::parse('2026-03-01T00:00:00', 'Europe/Budapest'));

    $orphan = $this->subscriptions->create($this->customerId, $this->pro, 'HUF');
    $this->subscriptions->transition($orphan->id, SubscriptionState::Active, 'fizetve');

    // A fázisa eltűnik — ezt az alkalmazás nem teszi meg, de egy adatjavítás
    // igen, és a futásnak ilyenkor hangosnak kell lennie.
    DB::table('subscription_phases')->where('subscription_id', $orphan->id)->delete();

    expect(sweep_at('2026-04-01T00:05:00'))->toBe(1);

    $before = $this->subscriptions->find($orphan->id);

    expect(DB::table('billing_documents')->where('subscription_id', $orphan->id)->count())->toBe(0)
        ->and(DB::table('billing_run_items')->where('subscription_id', $orphan->id)->value('status'))
        ->toBe('failed')
        // És a periódus nem gördült el alóla: a hiba javítható, a hónap nem
        // veszett el.
        ->and($before->currentPeriodStart->equalTo(Carbon::parse('2026-03-01T00:00:00', 'Europe/Budapest')))
        ->toBeTrue()
        ->and($before->billedThrough)->toBeNull();
});

it('az arányosítási sor adópontját a kalkulátorból viszi, nem újraszámolja', function () {
    // A jóváírás adópontja a spec 9.2 szerint az EREDETI ügyleté, a terhelésé
    // a váltás napja — és az M3 pont ezt az oszlopot olvassa. A
    // `$line->taxPointAt` → `$closing->start` mutáció eddig zöld maradt.
    Carbon::setTestNow(Carbon::parse('2026-03-16T00:00:00', 'Europe/Budapest'));
    $this->subscriptions->changeNow($this->subscription->id, $this->business, ChangeReason::CustomerRequest);

    expect(sweep_at('2026-04-01T00:05:00'))->toBe(1);

    $document = DB::table('billing_documents')->where('subscription_id', $this->subscription->id)->first();

    $lines = DB::table('billing_document_lines')
        ->where('billing_document_id', $document->id)
        ->orderBy('line_number')
        ->get();

    $taxPoint = fn (int $index): Carbon => Carbon::parse((string) $lines[$index]->tax_point_at);

    // A gyűjtemény NULLA alapú: az alapsor a 0. A korábbi változat 1-től
    // indexelt, tehát az alapsor adópontját SOHA nem állította — és mivel a
    // jóváírásé történetesen szintén a periódus kezdete, a teszt igaznak
    // olvasódott. Az alapsor adópontját a `$closing->end`-re cserélve a teljes
    // készlet zöld maradt.
    //
    // Ez nem kozmetika: a `tax_point_at` dönti el, melyik adókulcs-érvényességi
    // ablak és melyik napi árfolyam vonatkozik a sorra, és a véglegesítéskor
    // befagy. Egy hónapnyi elcsúszás egy január 1-i kulcsváltásnál a decemberi
    // periódust januári kulcsra teszi.
    expect($taxPoint(0)->equalTo(Carbon::parse('2026-03-01T00:00:00', 'Europe/Budapest')))->toBeTrue()
        ->and($lines[0]->kind)->toBe('subscription')
        ->and($taxPoint(1)->equalTo(Carbon::parse('2026-03-01T00:00:00', 'Europe/Budapest')))->toBeTrue()
        ->and($taxPoint(2)->equalTo(Carbon::parse('2026-03-16T00:00:00', 'Europe/Budapest')))->toBeTrue()
        ->and($taxPoint(1)->equalTo($taxPoint(2)))->toBeFalse();
});

it('a véglegesítés a ténylegesen befagyott összeget küldi ki, nem a beolvasottat', function () {
    // A fej és a sorösszeg a tranzakción KÍVÜL olvasódott. Egy adósor — pont
    // az, amit az M3 a draftba ír — a beolvasás és az írás közé esve olyan
    // bizonylatot hagyott, ami 40 000-et fagyasztott be, miközben az M2
    // fizetési utasítása (outbox) és az auditsor 31 000-et mondott: pénz
    // rossz összeggel, és egy auditsor egy soha nem létezett számmal.
    expect(sweep_at('2026-04-01T00:05:00'))->toBe(1);

    $document = DB::table('billing_documents')->where('subscription_id', $this->subscription->id)->first();

    $injected = false;

    DB::beforeExecuting(function (string $query) use (&$injected, $document): void {
        if ($injected || ! str_contains($query, 'update "billing_documents" set "status" = ?, "finalized_at"')) {
            return;
        }

        $injected = true;

        // Az M3 adómeghatározása a draftba ír.
        DB::table('billing_document_lines')->insert([
            'id' => (string) Str::uuid(),
            'tenant_id' => $this->tenant->id,
            'billing_document_id' => $document->id,
            'line_number' => 50,
            'kind' => 'one_time',
            'quantity' => 1,
            'unit_amount_minor' => 9_000,
            'amount_minor' => 9_000,
            'currency' => 'HUF',
            'period_start' => $document->period_start,
            'period_end' => $document->period_end,
            'tax_point_at' => $document->period_start,
            'created_at' => Carbon::now(),
            'updated_at' => Carbon::now(),
        ]);

        DB::table('billing_documents')->where('id', $document->id)->update([
            'subtotal_minor' => 40_000,
            'total_minor' => 40_000,
        ]);
    });

    // A zár miatt a beékelés nem fér be: vagy nem történik meg, vagy a
    // véglegesítés elutasít — de a kifagyasztott összeg és a kiküldött
    // összeg SOHA nem térhet el.
    try {
        $this->documents->finalize($document->id);
    } catch (Throwable) {
        // Elutasítás is rendben van: az írás előtt keletkezik.
    }

    $frozen = DB::table('billing_documents')->where('id', $document->id)->first();
    $event = DB::table('outbox_events')->where('name', 'billing_document.finalized')->first();

    if ($frozen->status === 'open') {
        // A jsonb szóközzel tárol, tehát a számot dekódolva hasonlítjuk —
        // a nyers sztringillesztés itt a formátumot mérné, nem az összeget.
        expect($event)->not->toBeNull()
            ->and((int) json_decode((string) $event->payload, true)['total_minor'])
            ->toBe((int) $frozen->total_minor);

        $audit = DB::table('audit_logs')
            ->where('action', 'billing_document.finalized')
            ->where('resource_id', $document->id)
            ->first();

        expect((int) json_decode((string) $audit->changes, true)['total_minor'])
            ->toBe((int) $frozen->total_minor);
    } else {
        expect($event)->toBeNull();
    }
});

it('a próbaidő alatt lemondott előfizetést nem számlázzuk ki', function () {
    // Az előző kör javítása minden lemondott előfizetést számlázhatónak
    // mondott, függetlenül attól, milyen állapotban telt a leszolgált ablak.
    // A próbaidő alatt nemet mondó vevő így 14 000 Ft-os bizonylatot kapott
    // egy INGYENES próbaidőről — és a mechanizmus a lemondási seprés, tehát
    // tömegesen, minden órában. Alulszámlázásból túlszámlázás lett.
    Carbon::setTestNow(Carbon::parse('2026-03-01T00:00:00', 'Europe/Budapest'));

    $trial = $this->subscriptions->create($this->customerId, $this->pro, 'HUF', trialDays: 14);
    $this->subscriptions->cancel($trial->id, immediately: false, reason: 'a vevő felmondott');

    Carbon::setTestNow(Carbon::parse('2026-03-15T00:00:01', 'Europe/Budapest'));
    expect($this->subscriptions->endExpiredTrials())->toBe(1)
        ->and($this->subscriptions->find($trial->id)->state)->toBe(SubscriptionState::Canceled);

    expect(sweep_at('2026-03-15T01:00:00'))->toBe(0);

    expect(DB::table('billing_documents')->where('subscription_id', $trial->id)->count())->toBe(0);
});

it('a leszolgált ablak állapota dönt, nem a mai — állapotonként, összeggel', function (
    array $path,
    int $expectedDocuments,
    int $expectedTotal,
) {
    // A kérdés nem az, hogy MOST mi az állapot, hanem hogy a leszolgált
    // ablakot milyen állapotban szolgáltuk le.
    Carbon::setTestNow(Carbon::parse('2026-03-10T00:00:00', 'Europe/Budapest'));

    foreach ($path as $state) {
        $this->subscriptions->transition($this->subscription->id, $state, 'teszt');
    }

    $this->subscriptions->cancel($this->subscription->id, immediately: true, reason: 'a vevő felmondott');

    expect(sweep_at('2026-03-10T01:00:00'))->toBe($expectedDocuments)
        ->and((int) DB::table('billing_documents')
            ->where('subscription_id', $this->subscription->id)
            ->sum('total_minor'))->toBe($expectedTotal);
})->with([
    // Kilenc nap szolgálat harmincegyből: 31 000 × 9/31 = 9 000.
    'aktívan szolgált, majd lemondott' => [[], 1, 9_000],
    // A megállított óra nem tünteti el a már leszolgált napokat: aki
    // szüneteltet, majd lemond, ugyanazt a kilenc napot fizeti, mint aki
    // egyenesen lemond. Enélkül „szüneteltetek, aztán lemondok" havonta
    // ismételhető ingyen hónap volt.
    'szüneteltetve mondott le — a szünet ELŐTTI napokat fizeti' => [[SubscriptionState::Paused], 1, 9_000],
    'unpaid alatt mondott le — a leírás felé megy' => [
        [SubscriptionState::PastDue, SubscriptionState::Unpaid], 0, 0,
    ],
]);

it('a futás után visszavont lemondás nem fagyasztja be az előfizetést', function () {
    // A futás a véget érő előfizetés periódusát nem gördíti el — helyesen,
    // különben a lemondási seprés nem találná meg a határon. De ha a vevő
    // meggondolja magát a számlázás UTÁN, a sor `billed_through`-ja a
    // periódus végén állt, és a kiválasztás feltétele soha többé nem
    // teljesült: jogosult, kiszolgáljuk, és soha nem számlázunk neki.
    $this->subscriptions->cancel($this->subscription->id, immediately: false, reason: 'a vevő felmondott');

    expect(sweep_at('2026-04-01T00:05:00'))->toBe(1);

    // Hét perccel később meggondolja magát.
    Carbon::setTestNow(Carbon::parse('2026-04-01T00:12:00', 'Europe/Budapest'));
    $resumed = $this->subscriptions->resume($this->subscription->id, 'mégis maradok');

    // A periódus továbbgördült: a márciust kiszámláztuk, az április fut.
    expect($resumed->currentPeriodStart->equalTo(Carbon::parse('2026-04-01T00:00:00', 'Europe/Budapest')))
        ->toBeTrue();

    // És a következő hónapok is számlázódnak.
    expect(sweep_at('2026-05-01T00:05:00'))->toBe(1);
    expect(sweep_at('2026-06-01T00:05:00'))->toBe(1);

    expect((int) DB::table('billing_documents')
        ->where('subscription_id', $this->subscription->id)
        ->sum('total_minor'))->toBe(93_000);
});

it('a periódus első napján lemondó egy napot fizet, nem nullát', function () {
    // A `max(1, …)` naplevágás: nélküle nulla forintos bizonylat keletkezne,
    // amire az M2 fizetési kísérletet indítana.
    Carbon::setTestNow(Carbon::parse('2026-03-01T06:00:00', 'Europe/Budapest'));
    $this->subscriptions->cancel($this->subscription->id, immediately: true, reason: 'a vevő felmondott');

    expect(sweep_at('2026-03-01T07:00:00'))->toBe(1);

    expect((int) DB::table('billing_documents')
        ->where('subscription_id', $this->subscription->id)
        ->sum('total_minor'))->toBe(1_000);
});

it('a rövidített ablak is viszi a férőhelyeket', function () {
    Carbon::setTestNow(Carbon::parse('2026-03-01T00:00:00', 'Europe/Budapest'));

    $team = $this->subscriptions->create($this->customerId, $this->pro, 'HUF', quantity: 10);
    $this->subscriptions->transition($team->id, SubscriptionState::Active, 'fizetve');

    Carbon::setTestNow(Carbon::parse('2026-03-16T00:00:00', 'Europe/Budapest'));
    $this->subscriptions->cancel($team->id, immediately: true, reason: 'a vevő felmondott');

    expect(sweep_at('2026-03-16T01:00:00'))->toBe(1);

    $document = DB::table('billing_documents')->where('subscription_id', $team->id)->first();
    $line = DB::table('billing_document_lines')->where('billing_document_id', $document->id)->first();

    // 10 × 31 000 × 15/31 = 150 000.
    expect((int) $document->total_minor)->toBe(150_000)
        ->and((int) $line->amount_minor)->toBe(150_000)
        ->and((int) $line->unit_amount_minor)->toBe(150_000)
        ->and((int) $line->quantity)->toBe(1);
});

it('a futás és a visszavont lemondás versenyében sem fagy be az előfizetés', function () {
    // A `resume()` a továbbgördítési döntést zár nélküli olvasásból hozta, és
    // a feltételes UPDATE nem mondta újra: egy közben commitoló futás
    // `billed_through`-ja után a resume nem gördített, és az előfizetés
    // ugyanúgy befagyott — jogosult, kiszolgáljuk, soha nem számlázunk —,
    // csak versenyhelyzetben.
    $this->subscriptions->cancel($this->subscription->id, immediately: false, reason: 'a vevő felmondott');

    Carbon::setTestNow(Carbon::parse('2026-04-01T00:05:00', 'Europe/Budapest'));

    $raced = false;

    DB::beforeExecuting(function (string $query) use (&$raced): void {
        // A zárolt újraolvasás ELÉ: a futás épp most commitolta a frontiert.
        // A javítás előtt a döntés egy zár nélküli olvasásból született, ami
        // ezt a beékelést nem látta.
        if ($raced || ! str_contains($query, 'for update')) {
            return;
        }

        $raced = true;

        DB::table('subscriptions')->where('id', $this->subscription->id)->update([
            'billed_through' => Carbon::parse('2026-04-01T00:00:00', 'Europe/Budapest'),
        ]);
    });

    $resumed = $this->subscriptions->resume($this->subscription->id, 'mégis maradok');

    expect($raced)->toBeTrue()
        // A periódus akkor is továbbgördült, ha a frontier a döntés UTÁN
        // került a helyére.
        ->and($resumed->currentPeriodStart->equalTo(Carbon::parse('2026-04-01T00:00:00', 'Europe/Budapest')))
        ->toBeTrue();

    // És a következő hónap számlázódik.
    expect(sweep_at('2026-05-01T00:05:00'))->toBe(1);
});

it('a periódus első pillanatában lemondó nem hagy örökre hibás futáselemet', function () {
    // Nulla szélességű ablakra a `billing_documents_period_forward` kényszer
    // elutasít, és az elem minden órában újra elhasalna. Nem szolgáltunk
    // semmit: kihagyás a helyes válasz, nem örök hiba.
    $start = $this->subscriptions->find($this->subscription->id)->currentPeriodStart;

    Carbon::setTestNow($start);
    $this->subscriptions->cancel($this->subscription->id, immediately: true, reason: 'a vevő felmondott');

    expect(sweep_at('2026-03-01T02:00:00'))->toBe(0);

    expect(DB::table('billing_documents')->count())->toBe(0)
        ->and(DB::table('billing_run_items')->where('subscription_id', $this->subscription->id)->value('status'))
        ->toBe('skipped');

    // És nem próbálkozik újra a végtelenségig.
    expect(sweep_at('2026-03-01T03:00:00'))->toBe(0)
        ->and(DB::table('billing_run_items')->where('status', 'failed')->count())->toBe(0);
});

it('a fordulónap UTÁN indított szünet nem tünteti el a végig leszolgált hónapot', function () {
    // Az ügyfél minden fordulónap után egy perccel szüneteltet, kettővel
    // később visszatér. Eddig: három hónap megszakítás nélküli szolgáltatás,
    // NULLA bizonylat, nulla forint, egyetlen hibás elem és egyetlen logsor
    // sem — havonta ismételhetően, az ügyfél kezében.
    //
    // Ebben a periódusban nulla szüneteltetett nap van: a teljes hónap
    // `active` alatt telt. Ez nem a HUMAN-QUEUE #18 kétértelmű kérdése,
    // hanem hiba.
    foreach (['2026-04-01', '2026-05-01', '2026-06-01'] as $boundary) {
        Carbon::setTestNow(Carbon::parse("{$boundary}T00:01:00", 'Europe/Budapest'));
        $this->subscriptions->transition($this->subscription->id, SubscriptionState::Paused, 'szünet');

        expect(sweep_at("{$boundary}T00:02:00"))->toBe(1);

        Carbon::setTestNow(Carbon::parse("{$boundary}T00:03:00", 'Europe/Budapest'));
        $this->subscriptions->transition($this->subscription->id, SubscriptionState::Active, 'vissza');
    }

    expect((int) DB::table('billing_documents')
        ->where('subscription_id', $this->subscription->id)
        ->sum('total_minor'))->toBe(93_000)
        ->and(DB::table('billing_documents')->where('subscription_id', $this->subscription->id)->count())->toBe(3);

    // És a fordulónap nem csúszott el percenként.
    expect($this->subscriptions->find($this->subscription->id)->currentPeriodStart->equalTo(
        Carbon::parse('2026-06-01T00:00:00', 'Europe/Budapest')
    ))->toBeTrue();
});

it('a periódus KÖZEPÉN indított szünet továbbra sem számlázódik — a #18 határa', function () {
    // A határvonal kimondva, nem véletlenül: itt valóban nem tudjuk, mely
    // napokat szolgáltuk le, és a válasz termékdöntés (HUMAN-QUEUE #18).
    Carbon::setTestNow(Carbon::parse('2026-03-10T00:00:00', 'Europe/Budapest'));
    $this->subscriptions->transition($this->subscription->id, SubscriptionState::Paused, 'szünet');

    expect(sweep_at('2026-04-01T00:05:00'))->toBe(0);

    expect(DB::table('billing_documents')->where('subscription_id', $this->subscription->id)->count())->toBe(0);
});

it('a rendezett előfizetést a következő futás nem választja újra', function () {
    // A kiválasztási predikátumra magára nem volt teszt: a
    // `billed_through < servedEnd` feltétel `<=`-re lazítva a készlet zöld
    // maradt, pedig az az, ami miatt egy kiszámlázott periódus nem kerül
    // vissza a sorba.
    expect(sweep_at('2026-04-01T00:05:00'))->toBe(1);

    expect(sweep_at('2026-04-01T01:05:00'))->toBe(0);

    // A második futás egyáltalán nem is vette fel a listájára.
    $secondRun = DB::table('billing_runs')->orderByDesc('scheduled_for')->value('id');

    expect(DB::table('billing_run_items')->where('billing_run_id', $secondRun)->count())->toBe(0);
});

it('a soha nem járó végállapotú előfizetés frontiere elmozdul, hogy kikerüljön a sorból', function () {
    // Enélkül minden órában újra kiválasztódna, a tenant életének végéig — a
    // futásnapló pedig `subscription_id`-vel kulcsozott személyes adat.
    Carbon::setTestNow(Carbon::parse('2026-03-01T00:00:00', 'Europe/Budapest'));

    $trial = $this->subscriptions->create($this->customerId, $this->pro, 'HUF', trialDays: 14);
    $this->subscriptions->cancel($trial->id, immediately: false, reason: 'a vevő felmondott');

    Carbon::setTestNow(Carbon::parse('2026-03-15T00:00:01', 'Europe/Budapest'));
    $this->subscriptions->endExpiredTrials();

    expect(sweep_at('2026-03-15T01:00:00'))->toBe(0);

    expect($this->subscriptions->find($trial->id)->billedThrough)->not->toBeNull();

    // A következő futás már fel sem veszi.
    expect(sweep_at('2026-03-15T02:00:00'))->toBe(0);

    $latest = DB::table('billing_runs')->orderByDesc('scheduled_for')->value('id');

    expect(DB::table('billing_run_items')
        ->where('billing_run_id', $latest)
        ->where('subscription_id', $trial->id)
        ->count())->toBe(0);
});

it('a periódus közben szünetelő előfizetés teljes hónapot fizet — csak később', function () {
    // A tulajdonosi döntés (2026-09-13): a szünet megállítja a periódus óráját.
    // Aki 03-10-én szüneteltet és 03-20-án visszatér, tíz nappal később éri el
    // a fordulónapot, és akkor fizeti a teljes márciusi díjat. Egy hónapot
    // fizet, egy hónapot kap — arányosítás és félig leszolgált periódus nélkül,
    // ami a HUMAN-QUEUE #18 kérdését is tárgytalanná teszi.
    Carbon::setTestNow(Carbon::parse('2026-03-10T00:00:00', 'Europe/Budapest'));
    $this->subscriptions->transition($this->subscription->id, SubscriptionState::Paused, 'szünet');

    Carbon::setTestNow(Carbon::parse('2026-03-20T00:00:00', 'Europe/Budapest'));
    $this->subscriptions->transition($this->subscription->id, SubscriptionState::Active, 'vissza');

    expect($this->subscriptions->find($this->subscription->id)
        ->currentPeriodEnd->copy()->setTimezone('Europe/Budapest')->toDateTimeString())
        ->toBe('2026-04-11 00:00:00');

    // Az eredeti fordulónapon még nincs mit számlázni: a periódus nem járt le.
    expect(sweep_at('2026-04-01T00:05:00'))->toBe(0);

    expect((int) DB::table('billing_documents')
        ->where('subscription_id', $this->subscription->id)
        ->sum('total_minor'))->toBe(0);

    // A kitolt fordulónapon viszont a teljes havi díj jön, nem kevesebb.
    expect(sweep_at('2026-04-11T00:05:00'))->toBe(1);

    expect((int) DB::table('billing_documents')
        ->where('subscription_id', $this->subscription->id)
        ->sum('total_minor'))->toBe(31_000);
});

it('a periódus közben váltó ÉS korán véget érő előfizetés a leszolgált napokat fizeti — nem hangos hiba, és nem a teljes periódust', function () {
    // M6.5 (tulajdonosi döntés 2026-09-18, HUMAN-QUEUE #20). Eddig itt HANGOS
    // HIBA volt a szerződés: az arányosítás egész periódusra épült, és az őr
    // nélkül a futás 35 000 Ft-os bizonylatot állított ki, benne 32 000 Ft
    // terheléssel egy időszakra, amit az ügyfél soha nem szolgált le. A
    // döntés szerint a díj a leszolgált napokra vágódik, és a váltás a
    // leszolgált végig arányosul: 15 nap Pro (15 000) + 4 nap Business
    // (8 000) = 23 000 Ft — és egyetlen forint sem a le nem szolgált napokra.
    Carbon::setTestNow(Carbon::parse('2026-03-16T00:00:00', 'Europe/Budapest'));
    $this->subscriptions->changeNow($this->subscription->id, $this->business, ChangeReason::CustomerRequest);

    Carbon::setTestNow(Carbon::parse('2026-03-20T00:00:00', 'Europe/Budapest'));
    $this->subscriptions->cancel($this->subscription->id, immediately: true, reason: 'a vevő felmondott');

    expect(sweep_at('2026-03-20T01:00:00'))->toBe(1);

    expect((int) DB::table('billing_documents')->where('subscription_id', $this->subscription->id)->value('subtotal_minor'))->toBe(23_000)
        ->and(DB::table('billing_run_items')->where('subscription_id', $this->subscription->id)->value('status'))->toBe('done')
        // És a periódus lezárult a leszolgált végnél: nem számlázzuk újra.
        ->and($this->subscriptions->find($this->subscription->id)->billedThrough?->equalTo(Carbon::parse('2026-03-20T00:00:00', 'Europe/Budapest')))->toBeTrue();
});

it('a fagyasztás az adót, a periódust és a feleket is tartja, nem csak az összeget', function (
    string $column,
    mixed $value,
    ?string $alsoColumn = null,
    mixed $alsoValue = null,
) {
    // A teszt eddig csak a `total_minor`-t próbálta, tehát a trigger
    // oszloplistájának többi tagja törölhető volt zöld készlet mellett. A
    // `tax_minor` az adószabály DB-szintű őre — az M3 pont ezt az oszlopot
    // írja —, a `period_start` pedig a futás idempotencia-kulcsa: ha
    // mozgatható, a `(subscription_id, period_start)` egyediség többé nem véd.
    expect(sweep_at('2026-04-01T00:05:00'))->toBe(1);

    $document = DB::table('billing_documents')->where('subscription_id', $this->subscription->id)->first();
    $this->documents->finalize($document->id);

    DB::statement('savepoint before_frozen_write');

    $changes = [$column => $value];

    if ($alsoColumn !== null) {
        $changes[$alsoColumn] = $alsoValue;
    }

    expect(fn () => DB::table('billing_documents')->where('id', $document->id)->update($changes))
        ->toThrow(QueryException::class);

    DB::statement('rollback to savepoint before_frozen_write');
})->with([
    // Az adóval a fejösszeg is mozdul, különben a
    // `total = subtotal + discount + tax` kényszer utasítana el előbb. Ez az
    // eset ezért a `total_minor` őrét méri, nem a `tax_minor`-ét: utóbbi
    // önmagában elérhetetlen, és a trigger kommentje ezt ki is mondja.
    'tax_minor — az M3 ezt írja' => ['tax_minor', 2_700, 'total_minor', 33_700],
    'period_start — a futás idempotencia-kulcsa' => ['period_start', '2026-02-01T00:00:00+01:00'],
    'period_end' => ['period_end', '2026-05-01T00:00:00+02:00'],
    'subscription_id' => ['subscription_id', '00000000-0000-4000-8000-000000000001'],
    'customer_id' => ['customer_id', '00000000-0000-4000-8000-000000000002'],
    'finalized_at — a fagyasztás pillanata' => ['finalized_at', '2026-01-01T00:00:00+01:00'],
]);

it('a fagyasztás ENGEDÉLYEZŐ lista: amit nem nevez meg, az nem mozdulhat', function () {
    // A trigger 2026-09-20-ig a FAGYOTT oszlopokat sorolta fel, tehát minden
    // azóta hozzáadott oszlop némán mozgathatóvá vált egy kiállított
    // bizonylaton. Ugyanaz a hibaosztály, amit az M6.2 review-ja talált egy
    // adatvédelmi őrben: ott egy ÁTNEVEZÉS sétált el a tiltólista mellett, itt
    // egy HOZZÁADÁS.
    //
    // Ez a teszt nem egy listát ismétel meg, hanem a sémából olvas: ami
    // oszlop van, és nincs a mozdítható néven, arra az UPDATE-nek a trigger
    // SAJÁT üzenetével kell elhasalnia. Egy jövőbeli migráció oszlopa így
    // automatikusan mérve van — és ha valaki szándékosan mozdíthatóvá teszi,
    // ezt a sort is át kell írnia, ami pont a kívánt hatás.
    // A `written_off_at` 2026-09-21-én került ide, és a hozzáírása pont az a
    // szándékos mozdulat, amit ez a teszt kikényszerít: a leírás pillanata
    // mozdul egyszer, a leíráskor. Hogy CSAK egyszer, azt a következő teszt
    // méri — egy engedélyező listára tett oszlop nem szabadon írható oszlop.
    //
    // A `paid_minor` 2026-09-28-án (HUMAN-QUEUE #63): a kifizetett összeg a
    // kifizetéskor mozdul, és csak FELFELÉ — ezt a `CreditSplitTest` méri.
    //
    // A `credit_applied_minor` 2026-10-15-én (HUMAN-QUEUE #93 b): a vevő
    // jóváírása a nyitott bizonylatot egyenlíti ki, csak felfelé és csak
    // nyitott bizonylaton — ezt a `CustomerCreditTest` méri.
    $movable = ['status', 'voided_at', 'written_off_at', 'updated_at', 'credited_total_minor', 'credited_tax_minor', 'vat_reversed_at', 'billing_run_id', 'paid_minor', 'credit_applied_minor'];

    expect(sweep_at('2026-04-01T00:05:00'))->toBe(1);

    $document = DB::table('billing_documents')->where('subscription_id', $this->subscription->id)->first();
    $this->documents->finalize($document->id);

    /** @var Collection<int, object> $columns */
    $columns = DB::table('information_schema.columns')
        ->where('table_schema', 'public')
        ->where('table_name', 'billing_documents')
        ->whereNotIn('column_name', $movable)
        ->get(['column_name', 'data_type']);

    expect($columns)->not->toBeEmpty();

    foreach ($columns as $column) {
        $name = (string) $column->column_name;

        // Egy MÁSIK érték, típus szerint. Nem kell értelmesnek lennie: a
        // triggernek a kényszerek ELŐTT kell megszólalnia, és pont ezt
        // méri az, hogy a trigger saját üzenetét várjuk, nem akármilyen
        // adatbázis-hibát.
        $value = match (true) {
            str_contains((string) $column->data_type, 'timestamp') => '2001-01-01T00:00:00+00:00',
            (string) $column->data_type === 'uuid' => 'deadbeef-face-4000-8000-feedfacecafe',
            str_contains((string) $column->data_type, 'int') => 424_242,
            // `livemode` (ADR 0004): a document never changes world.
            (string) $column->data_type === 'boolean' => true,
            default => 'ZZZ',
        };

        DB::statement('savepoint allowlist_probe');

        try {
            DB::table('billing_documents')->where('id', $document->id)->update([$name => $value]);

            throw new RuntimeException("A(z) {$name} oszlop MOZDULT egy kiállított bizonylaton.");
        } catch (QueryException $exception) {
            // `str_contains` + `toBeTrue`, nem `toContain`: az utóbbi minden
            // további argumentumot KERESENDŐ SZÖVEGNEK vesz, nem üzenetnek —
            // az első alakom emiatt a saját hibaüzenetét kereste a Postgres
            // válaszában, és minden oszlopon elbukott.
            expect(str_contains($exception->getMessage(), 'frozen'))->toBeTrue(
                "A(z) {$name} oszlopot nem a fagyasztás utasította vissza, hanem: ".$exception->getMessage()
            );
        } finally {
            DB::statement('rollback to savepoint allowlist_probe');
        }
    }
});

it('a leírás pillanata egyszer mozdul, és soha nem a státusza nélkül', function () {
    // A `written_off_at` a visszafordítási sor RENDEZÉSE — a legrégebbi
    // követelés az, amelyiknek az Áfa tv. 77. § (7) szerinti ablaka előbb
    // zárul. Egy átírható időpont a sor elejét írná át, és pont azt a tételt
    // tolná hátra, amiért a lista létezik; egy státusz nélkül beírt időpont
    // pedig egy soha le nem írt követelést tenne a sorba.
    expect(sweep_at('2026-04-01T00:05:00'))->toBe(1);

    $document = DB::table('billing_documents')->where('subscription_id', $this->subscription->id)->first();
    $this->documents->finalize($document->id);

    DB::statement('savepoint before_write_off');

    // Időpont a státusza nélkül: a kényszer utasítja vissza.
    expect(fn () => DB::table('billing_documents')->where('id', $document->id)->update([
        'written_off_at' => Carbon::now(),
    ]))->toThrow(QueryException::class);

    DB::statement('rollback to savepoint before_write_off');

    $this->documents->writeOff($document->id, 'behajthatatlan');

    $first = DB::table('billing_documents')->where('id', $document->id)->value('written_off_at');

    expect($first)->not->toBeNull();

    // És másodszor nem. A trigger saját üzenetével, nem akármilyen hibával.
    try {
        DB::table('billing_documents')->where('id', $document->id)->update([
            'written_off_at' => Carbon::now()->addDay(),
        ]);

        throw new RuntimeException('A leírás pillanata MÁSODSZOR is mozdult.');
    } catch (QueryException $exception) {
        expect(str_contains($exception->getMessage(), 'already been written off'))->toBeTrue(
            'Nem a fagyasztás utasította vissza: '.$exception->getMessage()
        );
    }

    DB::statement('rollback to savepoint before_write_off');
});

it('amit a fagyasztás MEGNEVEZ, az mozdul', function () {
    // A párja. Enélkül az előző teszt egy mindent visszautasító triggerrel is
    // zöld volna — és egy bizonylat, amin a helyesbítés nem könyvelhető, pont
    // annyira használhatatlan, mint egy, amin az összeg átírható.
    expect(sweep_at('2026-04-01T00:05:00'))->toBe(1);

    $document = DB::table('billing_documents')->where('subscription_id', $this->subscription->id)->first();
    $this->documents->finalize($document->id);

    DB::table('billing_documents')->where('id', $document->id)->update([
        'credited_total_minor' => 1,
        'credited_tax_minor' => 0,
        'updated_at' => now(),
    ]);

    expect((int) DB::table('billing_documents')->where('id', $document->id)->value('credited_total_minor'))
        ->toBe(1);
});

it('a számlázási frontier csak előre mozdulhat', function () {
    // Visszafelé mozgatva egy már kiszámlázott periódus nyílna meg másodszori
    // számlázásra, és az egyediségi index lenne az egyetlen, ami a vevőt
    // megvédi a dupla számlától.
    expect(sweep_at('2026-04-01T00:05:00'))->toBe(1);

    $frontier = $this->subscriptions->find($this->subscription->id)->billedThrough;

    expect($frontier)->not->toBeNull();

    DB::statement('savepoint before_rewind');

    expect(fn () => DB::table('subscriptions')->where('id', $this->subscription->id)->update([
        'billed_through' => $frontier->copy()->subMonth(),
    ]))->toThrow(QueryException::class);

    DB::statement('rollback to savepoint before_rewind');

    expect(fn () => DB::table('subscriptions')->where('id', $this->subscription->id)->update([
        'billed_through' => null,
    ]))->toThrow(QueryException::class);

    DB::statement('rollback to savepoint before_rewind');
});

it('a pontosan a fordulónapon induló szünet még a lezárult hónapot fizeti', function () {
    // A #18 szabálya — „a fordulónapi állapot dönt" — pont ezen a ponton
    // kétértelmű: a szünet a periódus végének PILLANATÁBAN indul. A lezárult
    // hónapot végig aktívan szolgáltuk le, tehát jár érte a díj.
    $end = $this->subscriptions->find($this->subscription->id)->currentPeriodEnd;

    Carbon::setTestNow($end);
    $this->subscriptions->transition($this->subscription->id, SubscriptionState::Paused, 'szünet a határon');

    expect(sweep_at('2026-04-01T01:00:00'))->toBe(1);

    expect((int) DB::table('billing_documents')
        ->where('subscription_id', $this->subscription->id)
        ->sum('total_minor'))->toBe(31_000);
});

it('a sztornózott periódus újraszámlázható, a nem sztornózott nem', function () {
    // Tulajdonosi döntés (2026-09-13): egy hibás bizonylat sztornója után a
    // javított kiállítható ugyanarra a hónapra. Enélkül egy elrontott
    // bizonylatú hónap véglegesen számlázhatatlan maradna — és ez az a fele a
    // döntésnek, amit később nem lehet pótolni: amit egy egyediségi index
    // lezárt, az lezárva marad.
    //
    // A javított bizonylat ÖSSZEÁLLÍTÁSA szándékos emberi művelet (M5 admin),
    // nem a futás dolga — a futás mindig csak azt a periódust nézi, amiben az
    // előfizetés éppen van.
    expect(sweep_at('2026-04-01T00:05:00'))->toBe(1);

    $document = DB::table('billing_documents')->where('subscription_id', $this->subscription->id)->first();
    $this->documents->finalize($document->id);

    $replacement = fn (): bool => DB::table('billing_documents')->insert([
        'id' => (string) Str::uuid(),
        'tenant_id' => $this->tenant->id,
        'subscription_id' => $this->subscription->id,
        'customer_id' => $this->customerId,
        'status' => 'draft',
        'currency' => 'HUF',
        'period_start' => $document->period_start,
        'period_end' => $document->period_end,
        'subtotal_minor' => 31_000,
        'total_minor' => 31_000,
        'created_at' => Carbon::now(),
        'updated_at' => Carbon::now(),
    ]);

    // Amíg él, a periódus foglalt.
    DB::statement('savepoint before_duplicate');

    expect($replacement)->toThrow(QueryException::class);

    DB::statement('rollback to savepoint before_duplicate');

    // Sztornózás után viszont a hónap újra kiszámlázható.
    $this->documents->void($document->id, 'rossz összeggel állt ki');

    $replacement();

    $documents = DB::table('billing_documents')
        ->where('subscription_id', $this->subscription->id)
        ->orderBy('created_at')
        ->get();

    expect($documents)->toHaveCount(2)
        ->and($documents->firstWhere('status', 'void'))->not->toBeNull()
        ->and($documents->firstWhere('status', 'draft'))->not->toBeNull()
        // És egy MÁSODIK élő bizonylat már nem fér el mellé.
        ->and($replacement)->toThrow(QueryException::class);
});

it('a sztornó után a futás nem próbálja pótolni a hónapot — az emberi művelet', function () {
    // A pótbizonylat összeállítása M5 admin munka. A futás oldalát rögzítjük,
    // hogy az M5 ne abban a hitben nyúljon hozzá, hogy a viselkedés le van
    // fedve: a sztornó után a futás nem áll neki újraszámlázni a lezárt
    // hónapot, és a frontier sem mozdul.
    expect(sweep_at('2026-04-01T00:05:00'))->toBe(1);

    $document = DB::table('billing_documents')->where('subscription_id', $this->subscription->id)->first();
    $this->documents->finalize($document->id);

    $frontier = $this->subscriptions->find($this->subscription->id)->billedThrough;

    $this->documents->void($document->id, 'rossz összeggel állt ki');

    // Ugyanaznap: nem pótol.
    expect(sweep_at('2026-04-01T03:05:00'))->toBe(0);

    expect($this->subscriptions->find($this->subscription->id)->billedThrough?->toIso8601String())
        ->toBe($frontier?->toIso8601String());

    // A következő hónap viszont normálisan számlázódik.
    expect(sweep_at('2026-05-01T00:05:00'))->toBe(1);

    expect(DB::table('billing_documents')
        ->where('subscription_id', $this->subscription->id)
        ->where('status', '!=', 'void')
        ->count())->toBe(1);
});

it('a periódusban csomagot váltó, majd a periódus vége előtt megszűnő előfizetés a leszolgált napokat fizeti, mindkét planon (M6.5, #20)', function () {
    // Március 31 nap. 11-én Pro → Business, 21-én azonnali lemondás: 10 nap
    // Pro (1 000 Ft/nap) és 10 nap Business (2 000 Ft/nap) = 30 000 Ft.
    // Korábban a futás hangos hibával elbukott, és a vevő ingyen kapta a
    // kilenc — mérve: húsz — napot, a futás pedig óránként új elemet hagyott.
    Carbon::setTestNow(Carbon::parse('2026-03-11T00:00:00', 'Europe/Budapest'));
    $this->subscriptions->changeNow($this->subscription->id, $this->business, ChangeReason::CustomerRequest);

    Carbon::setTestNow(Carbon::parse('2026-03-21T00:00:00', 'Europe/Budapest'));
    $this->subscriptions->cancel($this->subscription->id, immediately: true, reason: 'a vevő felmondott');

    expect(sweep_at('2026-03-21T01:00:00'))->toBe(1);

    $document = DB::table('billing_documents')->where('subscription_id', $this->subscription->id)->first();
    $lines = DB::table('billing_document_lines')->where('billing_document_id', $document->id)->orderBy('line_number')->get();

    expect((int) $document->subtotal_minor)->toBe(30_000)
        ->and($lines->map(fn (object $l): array => [$l->kind, (int) $l->amount_minor])->all())->toBe([
            ['subscription', 20_000],
            ['proration_credit', -10_000],
            ['proration_debit', 20_000],
        ])
        ->and(Carbon::parse((string) $document->period_end)->equalTo(Carbon::parse('2026-03-21T00:00:00', 'Europe/Budapest')))->toBeTrue();

    // A frontier mozdult: nem számlázzuk újra, és a futás nem hagy új elemet.
    expect(sweep_at('2026-03-21T02:00:00'))->toBe(0)
        ->and(DB::table('billing_run_items')->where('subscription_id', $this->subscription->id)->where('status', 'failed')->count())->toBe(0);
});

it('két váltás a rövidített ablakban: mindkettő a leszolgált végig arányosul', function () {
    // 6-án Pro → Business, 16-án Business → Pro, 26-án vége. Pro 5 + 10 nap
    // (15 000), Business 10 nap (20 000): 35 000 Ft.
    Carbon::setTestNow(Carbon::parse('2026-03-06T00:00:00', 'Europe/Budapest'));
    $this->subscriptions->changeNow($this->subscription->id, $this->business, ChangeReason::CustomerRequest);
    Carbon::setTestNow(Carbon::parse('2026-03-16T00:00:00', 'Europe/Budapest'));
    $this->subscriptions->changeNow($this->subscription->id, $this->pro, ChangeReason::CustomerRequest);
    Carbon::setTestNow(Carbon::parse('2026-03-26T00:00:00', 'Europe/Budapest'));
    $this->subscriptions->cancel($this->subscription->id, immediately: true, reason: 'a vevő felmondott');

    expect(sweep_at('2026-03-26T01:00:00'))->toBe(1);

    $document = DB::table('billing_documents')->where('subscription_id', $this->subscription->id)->first();
    $lines = DB::table('billing_document_lines')->where('billing_document_id', $document->id)->orderBy('line_number')->get();
    $end = Carbon::parse('2026-03-26T00:00:00', 'Europe/Budapest');

    // Pro alapsor 25 nap; 6-án Pro −20 nap / Business +20 nap; 16-án
    // Business −10 nap / Pro +10 nap — mind a leszolgált végig.
    expect((int) $document->subtotal_minor)->toBe(35_000)
        ->and($lines->map(fn (object $l): array => [$l->kind, (int) $l->amount_minor])->all())->toBe([
            ['subscription', 25_000],
            ['proration_credit', -20_000],
            ['proration_debit', 40_000],
            ['proration_credit', -20_000],
            ['proration_debit', 10_000],
        ])
        ->and($lines->every(fn (object $l): bool => Carbon::parse((string) $l->period_end)->equalTo($end)))->toBeTrue()
        ->and($this->subscriptions->find($this->subscription->id)->billedThrough?->equalTo($end))->toBeTrue();
});

it('a leszolgált ablak nem nyúlhat túl azon, amit az előfizetés leszolgált', function () {
    // A futás soha nem küld ilyet; az őr a szerződést védi a jövő hívóitól.
    Carbon::setTestNow(Carbon::parse('2026-03-11T00:00:00', 'Europe/Budapest'));
    $this->subscriptions->changeNow($this->subscription->id, $this->business, ChangeReason::CustomerRequest);
    Carbon::setTestNow(Carbon::parse('2026-03-21T00:00:00', 'Europe/Budapest'));
    $this->subscriptions->cancel($this->subscription->id, immediately: true, reason: 'a vevő felmondott');

    $planner = app(ProrationPlanner::class);
    $subscription = $this->subscriptions->find($this->subscription->id);
    $full = new Period($subscription->currentPeriodStart, $subscription->currentPeriodEnd);

    // Pontosan a vége: elfogadja.
    expect($planner->forServedWindow($this->subscription->id, $full, Carbon::parse('2026-03-21T00:00:00', 'Europe/Budapest'))->lines)->toHaveCount(2);

    // Utána, de még a perióduson belül: elutasítja.
    expect(fn () => $planner->forServedWindow($this->subscription->id, $full, Carbon::parse('2026-03-25T00:00:00', 'Europe/Budapest')))
        ->toThrow(PeriodNotOnBoundary::class);
});
