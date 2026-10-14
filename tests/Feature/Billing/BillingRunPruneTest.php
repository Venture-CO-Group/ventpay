<?php

declare(strict_types=1);

use App\Modules\Billing\Domain\Contracts\BillingDocuments;
use App\Modules\Billing\Domain\Contracts\BillingRun;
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
use App\Modules\Subscriptions\Domain\SubscriptionState;
use Illuminate\Database\QueryException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Concerns\RebuildsSchemaWithoutTransaction;

/**
 * A metszés a TULAJDONOSI kapcsolaton fut — szándékosan: az alkalmazás
 * role-jának DELETE jogot adni ezekre a táblákra azt jelentené, hogy a
 * kéréskiszolgáló út is törölhetne belőlük. Egy másik munkamenet viszont nem
 * látja a teszt tranzakciójában álló adatot, tehát ez a teszt nem futhat a
 * szokásos tranzakció-burokban.
 */
uses(RebuildsSchemaWithoutTransaction::class);

it('a futás naplója metszhető, a bizonylat marad', function () {
    // A megőrzési szabály eddig konfigban létezett, kódban nem — ígéret
    // törlési út nélkül, `subscription_id`-vel kulcsozott soron. És ha a
    // bizonylat futás-hivatkozása korlátozó volna, a metszés a legelső
    // bizonylat után örökre elakadna.
    $context = app(TenantContext::class);
    $catalogue = app(Catalogue::class);
    $subscriptions = app(Subscriptions::class);

    $tenant = Tenant::create(['slug' => 'alpha', 'name' => 'Alpha Kft.', 'timezone' => 'Europe/Budapest']);
    $context->bind($tenant->id, Mode::Test);

    $huf = new Currency('HUF', 0);
    $plan = $catalogue->createPlan('ventstudio', 'pro', 'Pro');
    $version = $catalogue->draftVersion($plan->id);
    $catalogue->addPrice($version->id, $huf, 'month', PricingModel::Flat, Money::of(31_000, $huf));
    $catalogue->publish($version->id);

    Carbon::setTestNow(Carbon::parse('2026-03-01T00:00:00', 'Europe/Budapest'));

    $customerId = untaxed_customer(app(Customers::class)->create('Metszés Kft.')->id);
    $subscription = $subscriptions->create($customerId, $version->id, 'HUF');
    $subscriptions->transition($subscription->id, SubscriptionState::Active, 'fizetve');

    Carbon::setTestNow(Carbon::parse('2026-04-01T00:05:00', 'Europe/Budapest'));

    expect(app(BillingRun::class)->execute(Carbon::now()))->toBe(1);

    $documentId = DB::table('billing_documents')->where('subscription_id', $subscription->id)->value('id');

    // VÉGLEGESÍTVE. A draft az egyetlen státusz, amire a fagyasztó trigger nem
    // vonatkozik — az előző változat pont azt használta, és ezért nem vette
    // észre, hogy a metszés minden éles bizonylaton elhasal.
    app(BillingDocuments::class)->finalize($documentId);

    expect(DB::table('billing_runs')->count())->toBe(1)
        ->and(DB::table('billing_run_items')->count())->toBe(1);

    // Jóval a megőrzési idő után.
    Carbon::setTestNow(Carbon::parse('2027-04-01T00:00:00', 'Europe/Budapest'));

    $this->artisan('ventpay:prune-kernel')->assertSuccessful();

    $context->bind($tenant->id, Mode::Test);

    expect(DB::table('billing_runs')->count())->toBe(0)
        // Az elemek a kaszkádon mentek.
        ->and(DB::table('billing_run_items')->count())->toBe(0)
        // A bizonylat viszont megmaradt, csak a futásra mutató hivatkozását
        // vesztette: a napló üzemi és metszhető, a bizonylat fiskális és marad.
        ->and(DB::table('billing_documents')->where('id', $documentId)->exists())->toBeTrue()
        ->and(DB::table('billing_documents')->where('id', $documentId)->value('billing_run_id'))->toBeNull();

    Carbon::setTestNow();
});

it('a futáshivatkozás nullázható, de nem átirányítható', function () {
    // A fagyasztás lényege az összeg, nem az üzemi metaadat — de „melyik
    // futás állította ki" átírása már állítás a pénzről, nem a naplóról.
    $context = app(TenantContext::class);
    $catalogue = app(Catalogue::class);
    $subscriptions = app(Subscriptions::class);

    $tenant = Tenant::create(['slug' => 'alpha', 'name' => 'Alpha Kft.', 'timezone' => 'Europe/Budapest']);
    $context->bind($tenant->id, Mode::Test);

    $huf = new Currency('HUF', 0);
    $plan = $catalogue->createPlan('ventstudio', 'pro', 'Pro');
    $version = $catalogue->draftVersion($plan->id);
    $catalogue->addPrice($version->id, $huf, 'month', PricingModel::Flat, Money::of(31_000, $huf));
    $catalogue->publish($version->id);

    Carbon::setTestNow(Carbon::parse('2026-03-01T00:00:00', 'Europe/Budapest'));

    $customerId = untaxed_customer(app(Customers::class)->create('Átirányítás Kft.')->id);
    $subscription = $subscriptions->create($customerId, $version->id, 'HUF');
    $subscriptions->transition($subscription->id, SubscriptionState::Active, 'fizetve');

    Carbon::setTestNow(Carbon::parse('2026-04-01T00:05:00', 'Europe/Budapest'));
    app(BillingRun::class)->execute(Carbon::now());

    Carbon::setTestNow(Carbon::parse('2026-05-01T00:05:00', 'Europe/Budapest'));
    app(BillingRun::class)->execute(Carbon::now());

    $document = DB::table('billing_documents')->orderBy('period_start')->first();
    app(BillingDocuments::class)->finalize($document->id);

    $otherRun = DB::table('billing_runs')->where('id', '!=', $document->billing_run_id)->value('id');

    expect(fn () => DB::table('billing_documents')->where('id', $document->id)->update([
        'billing_run_id' => $otherRun,
    ]))->toThrow(QueryException::class);

    expect(DB::table('billing_documents')->where('id', $document->id)->value('billing_run_id'))
        ->toBe($document->billing_run_id);

    Carbon::setTestNow();
});

it('a metszés akkor is töröl, ha a role nem kerülheti meg a soralapú védelmet', function () {
    // A metszés a tulajdonosi kapcsolaton fut, és mind a négy érintett táblán
    // `force row level security` van — tehát a policy a tulajdonosra is
    // vonatkozik. Session-változó nélkül a predikátum NULL-lal hasonlít, és
    // semmi nem illeszkedik: fejlesztésben ez csak azért nem látszik, mert ott
    // az owner superuser. Éles telepítésen ugyanez a parancs „Deleted 0"-t
    // jelentene, sikeresen, örökre — a három lehetséges kimenetel közül a
    // legrosszabb, mert a jóra hasonlít.
    //
    // Amit ez a teszt NEM tud bizonyítani: fejlesztésben és a CI-ban az owner
    // superuser, tehát a hatókör kivétele mellett is zöld marad. A garanciát
    // a kód szerkezete adja (tenantonként állított session-változó), és az
    // éles role-topológia ellenőrzése a HUMAN-QUEUE #11 alatt van. A teszt azt
    // méri, hogy a parancs több tenant naplóját is metszi — ami a hatókör
    // nélkül is igaz volna, de a hatókörrel is igaznak kell maradnia.
    $context = app(TenantContext::class);

    $alpha = Tenant::create(['slug' => 'alpha', 'name' => 'Alpha Kft.', 'timezone' => 'Europe/Budapest']);
    $beta = Tenant::create(['slug' => 'beta', 'name' => 'Beta Kft.', 'timezone' => 'Europe/Budapest']);

    Carbon::setTestNow(Carbon::parse('2026-03-01T00:00:00', 'Europe/Budapest'));

    foreach ([$alpha, $beta] as $tenant) {
        $context->bind($tenant->id, Mode::Test);

        DB::table('billing_runs')->insert([
            'id' => (string) Str::uuid(),
            'tenant_id' => $tenant->id,
            'scheduled_for' => Carbon::now(),
            'started_at' => Carbon::now(),
            'finished_at' => Carbon::now(),
            'created_at' => Carbon::now(),
            'updated_at' => Carbon::now(),
        ]);
    }

    Carbon::setTestNow(Carbon::parse('2027-04-01T00:00:00', 'Europe/Budapest'));

    $this->artisan('ventpay:prune-kernel')->assertSuccessful();

    // Mindkét tenant naplója metszve — a parancs tenantonként állítja a
    // hatókört, nem a role kiváltságára támaszkodik.
    foreach ([$alpha, $beta] as $tenant) {
        $context->bind($tenant->id, Mode::Test);

        expect(DB::table('billing_runs')->count())->toBe(0);
    }

    Carbon::setTestNow();
});

it('a megjegyzés lejár, az eseménytörténet marad', function () {
    // Ez a döntés lényege: a kódolt indoklás az auditnyom és marad, a saját
    // szavakkal írt megjegyzés pedig az, amiről egy törlési kérés szól. A
    // kettő azért van külön oszlopban, hogy az egyik törlése ne sértse a
    // másikat — nem azért, mert valaki majd óvatosan gépel.
    $context = app(TenantContext::class);
    $catalogue = app(Catalogue::class);
    $subscriptions = app(Subscriptions::class);

    $tenant = Tenant::create(['slug' => 'alpha', 'name' => 'Alpha Kft.', 'timezone' => 'Europe/Budapest']);
    $context->bind($tenant->id, Mode::Test);

    $huf = new Currency('HUF', 0);
    $plan = $catalogue->createPlan('ventstudio', 'pro', 'Pro');

    $pro = $catalogue->draftVersion($plan->id);
    $catalogue->addPrice($pro->id, $huf, 'month', PricingModel::Flat, Money::of(31_000, $huf));
    $catalogue->publish($pro->id);

    $business = $catalogue->draftVersion($plan->id);
    $catalogue->addPrice($business->id, $huf, 'month', PricingModel::Flat, Money::of(62_000, $huf));
    $catalogue->publish($business->id);

    Carbon::setTestNow(Carbon::parse('2026-03-01T00:00:00', 'Europe/Budapest'));

    $customerId = untaxed_customer(app(Customers::class)->create('Megjegyzés Kft.')->id);
    $subscription = $subscriptions->create($customerId, $pro->id, 'HUF');
    $subscriptions->transition($subscription->id, SubscriptionState::Active, 'fizetve');

    Carbon::setTestNow(Carbon::parse('2026-03-16T00:00:00', 'Europe/Budapest'));
    $subscriptions->changeNow($subscription->id, $business->id, ChangeReason::Upgrade, null, 'telefonon kérte');

    expect(DB::table('subscription_events')->whereNotNull('note')->count())->toBe(1);

    // Előbb a megőrzési időn BELÜL: a friss megjegyzés túléli. Enélkül a
    // szabály másik fele nincs kimondva, és „minden megjegyzés azonnali
    // törlése" ugyanúgy zöld volna.
    Carbon::setTestNow(Carbon::parse('2027-03-16T00:00:00', 'Europe/Budapest'));

    $this->artisan('ventpay:prune-kernel')->assertSuccessful();

    $context->bind($tenant->id, Mode::Test);

    expect(DB::table('subscription_events')->whereNotNull('note')->count())->toBe(1);

    // És jóval a megőrzési idő után eltűnik.
    Carbon::setTestNow(Carbon::parse('2029-03-16T00:00:00', 'Europe/Budapest'));

    $this->artisan('ventpay:prune-kernel')->assertSuccessful();

    $context->bind($tenant->id, Mode::Test);

    $event = DB::table('subscription_events')
        ->where('subscription_id', $subscription->id)
        ->where('reason_code', 'upgrade')
        ->first();

    // Az esemény és a kódolt indoklás megmaradt, a megjegyzés eltűnt.
    expect($event)->not->toBeNull()
        ->and($event->reason_code)->toBe('upgrade')
        ->and($event->note)->toBeNull()
        ->and(DB::table('subscription_events')->whereNotNull('note')->count())->toBe(0);

    Carbon::setTestNow();
});
