<?php

declare(strict_types=1);

use App\Modules\Billing\Domain\Contracts\BillingDocuments;
use App\Modules\Billing\Domain\Contracts\BillingRun;
use App\Modules\Billing\Domain\Documents\DocumentStatus;
use App\Modules\Catalog\Domain\Contracts\Catalogue;
use App\Modules\Catalog\Domain\Pricing\PricingModel;
use App\Modules\Customers\Domain\Contracts\Customers;
use App\Modules\Platform\Domain\Contracts\TenantContext;
use App\Modules\Platform\Domain\Money\Currency;
use App\Modules\Platform\Domain\Money\Money;
use App\Modules\Platform\Infrastructure\Eloquent\Tenant;
use App\Modules\Subscriptions\Domain\Contracts\Subscriptions;
use App\Modules\Subscriptions\Domain\SubscriptionState;
use Illuminate\Database\QueryException;
use Illuminate\Support\Carbon;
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

    $this->customerId = app(Customers::class)->create('Kovács Bt.')->id;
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
    $this->subscriptions->changeNow($this->subscription->id, $this->business, 'félidei váltás');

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
    ]));

    $this->context->bind($beta->id);

    $betaPlan = $this->catalogue->createPlan('ventstudio', 'pro', 'Pro');
    $betaVersion = $this->catalogue->draftVersion($betaPlan->id);
    $this->catalogue->addPrice($betaVersion->id, $this->huf, 'month', PricingModel::Flat, Money::of(9_900, $this->huf));
    $this->catalogue->publish($betaVersion->id);

    Carbon::setTestNow(Carbon::parse('2026-03-01T00:00:00', 'Europe/Budapest'));
    $betaCustomer = app(Customers::class)->create('Beta ügyfél')->id;
    $betaSubscription = $this->subscriptions->create($betaCustomer, $betaVersion->id, 'HUF');
    $this->subscriptions->transition($betaSubscription->id, SubscriptionState::Active, 'fizetve');

    $this->context->bind($this->tenant->id);

    expect(sweep_at('2026-04-01T00:05:00'))->toBe(1);

    $this->context->bind($beta->id);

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
        if ($killed || ! str_contains($query, 'update "subscriptions" set "current_period_start"')) {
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
