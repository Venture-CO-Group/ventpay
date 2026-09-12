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
use App\Modules\Platform\Infrastructure\Eloquent\Tenant;
use App\Modules\Subscriptions\Domain\Contracts\Subscriptions;
use App\Modules\Subscriptions\Domain\SubscriptionState;
use Illuminate\Database\QueryException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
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
    $context->bind($tenant->id);

    $huf = new Currency('HUF', 0);
    $plan = $catalogue->createPlan('ventstudio', 'pro', 'Pro');
    $version = $catalogue->draftVersion($plan->id);
    $catalogue->addPrice($version->id, $huf, 'month', PricingModel::Flat, Money::of(31_000, $huf));
    $catalogue->publish($version->id);

    Carbon::setTestNow(Carbon::parse('2026-03-01T00:00:00', 'Europe/Budapest'));

    $customerId = app(Customers::class)->create('Metszés Kft.')->id;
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

    $context->bind($tenant->id);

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
    $context->bind($tenant->id);

    $huf = new Currency('HUF', 0);
    $plan = $catalogue->createPlan('ventstudio', 'pro', 'Pro');
    $version = $catalogue->draftVersion($plan->id);
    $catalogue->addPrice($version->id, $huf, 'month', PricingModel::Flat, Money::of(31_000, $huf));
    $catalogue->publish($version->id);

    Carbon::setTestNow(Carbon::parse('2026-03-01T00:00:00', 'Europe/Budapest'));

    $customerId = app(Customers::class)->create('Átirányítás Kft.')->id;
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
