<?php

declare(strict_types=1);

use App\Modules\Billing\Domain\Contracts\BillingRun;
use App\Modules\Catalog\Domain\Contracts\Catalogue;
use App\Modules\Catalog\Domain\Pricing\PricingModel;
use App\Modules\Customers\Domain\Contracts\Customers;
use App\Modules\Platform\Domain\Contracts\TenantContext;
use App\Modules\Platform\Domain\Money\Currency;
use App\Modules\Platform\Domain\Money\Money;
use App\Modules\Platform\Domain\Tenancy\Mode;
use App\Modules\Platform\Infrastructure\Eloquent\Tenant;
use App\Modules\Subscriptions\Domain\Contracts\Subscriptions;
use App\Modules\Subscriptions\Domain\SubscriptionState;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Concerns\LoadsTaxRates;
use Tests\Concerns\RebuildsSchemaWithoutTransaction;

uses(RebuildsSchemaWithoutTransaction::class, LoadsTaxRates::class);

/**
 * A nightly méréshez tartozó teszt: tízezer előfizetés tíz perc alatt.
 *
 * A szám a spec 10.1 kötelezettsége, és nem a gép sebességéről szól, hanem
 * arról, hogy a futás nem előfizetésenként N lekérdezés. A `group('nightly')`
 * miatt a szokásos készletből kimarad — egy tízezer soros fixture percekig
 * épül, és egy fejlesztői futás nem várhat rá.
 */
it('tízezer előfizetést tíz percen belül számláz', function () {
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

    // A Hungarian customer with a rate on file, so every document takes the
    // REAL tax path — the engine, the determination and its evidence rows,
    // the audit, the split. Without an address all ten thousand went down
    // the cheapest branch (a review, nothing recorded) and this gate measured
    // the one path nobody pays for (venture-reviewer, PR #63).
    $this->loadTaxRate('HU', 'standard', 2700);
    // No transaction wraps this test, so the rate would outlive it. Cleared
    // AFTER the schema trait's own teardown has deleted the tenant — and with
    // it, by cascade, the determinations that reference this rate.
    $this->beforeApplicationDestroyed(fn () => $this->clearTaxRates());
    $customers = app(Customers::class);
    $customerId = $customers->create('Terhelés Kft.')->id;
    $customers->setBillingProfile($customerId, 'HUF', $customers->setBillingAddress($customerId, 'HU', '1011', 'Budapest', 'Fő utca 1.'));

    // Az első előfizetés a kontraktuson át, hogy az alak biztosan az legyen,
    // amit a rendszer ír; a többi tömeges beszúrással, mert tízezer
    // végigvezetése a kontraktuson magát a mérést tenné értelmetlenné.
    $seed = $subscriptions->create($customerId, $version->id, 'HUF');
    $subscriptions->transition($seed->id, SubscriptionState::Active, 'fizetve');

    $template = (array) DB::table('subscriptions')->where('id', $seed->id)->first();
    $phase = (array) DB::table('subscription_phases')->where('subscription_id', $seed->id)->first();
    $item = (array) DB::table('subscription_items')->where('subscription_id', $seed->id)->first();

    for ($batch = 0; $batch < 10; $batch++) {
        $rows = [];
        $phases = [];
        $items = [];

        for ($i = 0; $i < 1_000; $i++) {
            $id = (string) Str::uuid();

            $rows[] = ['id' => $id] + array_diff_key($template, ['id' => null]);
            $phases[] = ['id' => (string) Str::uuid(), 'subscription_id' => $id, 'ordinal' => null]
                + array_diff_key($phase, ['id' => null, 'subscription_id' => null, 'ordinal' => null]);
            $items[] = ['id' => (string) Str::uuid(), 'subscription_id' => $id]
                + array_diff_key($item, ['id' => null, 'subscription_id' => null]);
        }

        DB::table('subscriptions')->insert($rows);
        DB::table('subscription_phases')->insert(array_map(
            fn (array $row): array => array_filter($row, fn (mixed $value): bool => $value !== null),
            $phases
        ));
        DB::table('subscription_items')->insert($items);
    }

    $total = DB::table('subscriptions')->count();

    expect($total)->toBeGreaterThanOrEqual(10_000);

    Carbon::setTestNow(Carbon::parse('2026-04-01T00:05:00', 'Europe/Budapest'));

    $started = microtime(true);
    $raised = app(BillingRun::class)->execute(Carbon::now());
    $elapsed = microtime(true) - $started;

    expect($raised)->toBe($total)
        ->and(DB::table('billing_documents')->count())->toBe($total)
        // And every one of them took the decided path, not a review.
        ->and(DB::table('billing_documents')->whereNull('tax_review_reason')->where('tax_minor', 8_370)->count())->toBe($total)
        ->and(DB::table('tax_determinations')->count())->toBe($total)
        // Tíz perc a spec kötelezettsége. A mért idő ennek töredéke; a kapu
        // arra való, hogy egy előfizetésenkénti extra lekérdezés vagy egy
        // eltűnt index feltűnjön, ne arra, hogy a gépet mérje.
        ->and($elapsed)->toBeLessThan(600.0);
})->group('nightly');
