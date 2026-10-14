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
use App\Modules\Subscriptions\Domain\ChangeReason;
use App\Modules\Subscriptions\Domain\Contracts\Subscriptions;
use App\Modules\Subscriptions\Domain\SubscriptionState;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Tests\Concerns\RefreshesSchema;

uses(RefreshesSchema::class);

/**
 * A ventCookie probléma (M6 family-integration): egy `entitlement.changed` /
 * `subscription.*` webhook a MI `customer_id`-nkat viszi, de a fogyasztó app
 * csak a SAJÁT hivatkozását ismeri — azt, amit `customers.external_ref`-ként
 * adott át. `customer_id` önmagában nem elég ahhoz, hogy a fogyasztó app
 * eldöntse, MELYIK saját bérlőjét frissítse.
 *
 * A `DatabaseSubscriptions` öt helyen ad ki `subscription.changed` vagy
 * `subscription.canceled` eseményt (a hatodik, `subscription.created`, nem
 * ennek a packetnek a tárgya) — ez a teszt mindegyiken végigmegy, és minden
 * kiadott eseményen ellenőrzi a `customer_ref` mezőt.
 */
afterEach(fn () => Carbon::setTestNow());

it('minden subscription.changed / subscription.canceled esemény viszi a fogyasztó app hivatkozását', function () {
    $context = app(TenantContext::class);
    $catalogue = app(Catalogue::class);
    $subscriptions = app(Subscriptions::class);

    $tenant = Tenant::create(['slug' => 'alpha', 'name' => 'Alpha Kft.', 'timezone' => 'Europe/Budapest']);
    $context->bind($tenant->id, Mode::Test);

    $huf = new Currency('HUF', 0);
    $plan = $catalogue->createPlan('ventstudio', 'pro', 'Pro');

    $first = $catalogue->draftVersion($plan->id);
    $catalogue->addPrice($first->id, $huf, 'month', PricingModel::Flat, Money::of(11_900, $huf));
    $catalogue->publish($first->id);

    $second = $catalogue->draftVersion($plan->id);
    $catalogue->addPrice($second->id, $huf, 'month', PricingModel::Flat, Money::of(14_900, $huf));
    $catalogue->publish($second->id);

    $customerId = app(Customers::class)->create('Kovács Bt.', null, 'ventstudio:tenant_77')->id;

    Carbon::setTestNow(Carbon::parse('2026-03-01T10:00:00Z'));

    $subscription = $subscriptions->create($customerId, $first->id, 'HUF')->id;

    // 1) transition() → applyTransition(), subscription.changed.
    $subscriptions->transition($subscription, SubscriptionState::Active, 'fizetve');

    // 2) changeNow() → subscription.changed (change: plan_version, immediate).
    $subscriptions->changeNow($subscription, $second->id, ChangeReason::Upgrade);

    // 3) scheduleChange() + applyDueSchedules() → subscription.changed
    //    (change: plan_version, on the period boundary).
    $subscriptions->scheduleChange($subscription, $first->id);
    Carbon::setTestNow(Carbon::parse('2026-04-01T10:00:01Z'));
    expect($subscriptions->applyDueSchedules())->toBe(1);

    // 4) cancel(immediately: false) → subscription.changed (change: cancel_at_period_end).
    $subscriptions->cancel($subscription, immediately: false, reason: 'meggondolta');

    // 5) resume() → subscription.changed (change: cancellation_revoked).
    $subscriptions->resume($subscription, 'mégis marad');

    // 6) cancel(immediately: true) → applyTransition() to Canceled, subscription.canceled.
    $subscriptions->cancel($subscription, immediately: true, reason: 'vége');

    $events = DB::table('outbox_events')
        ->whereIn('name', ['subscription.changed', 'subscription.canceled'])
        ->whereRaw("payload->>'subscription_id' = ?", [$subscription])
        ->orderBy('created_at')
        ->get();

    // Five call sites, one of which (`applyTransition()`) fires twice here —
    // once for the move to Active, once for the move to Canceled — so six
    // events in total. `subscription.created` is out of this packet's scope.
    expect($events)->toHaveCount(6);

    foreach ($events as $event) {
        $payload = json_decode((string) $event->payload, true);

        expect($payload)->toHaveKey('customer_ref')
            ->and($payload['customer_ref'])->toBe('ventstudio:tenant_77');
    }

    expect(DB::table('outbox_events')->where('name', 'subscription.canceled')->count())->toBe(1);
});

it('hivatkozás nélküli ügyfélnél a customer_ref null minden előfizetés-eseményen', function () {
    $context = app(TenantContext::class);
    $catalogue = app(Catalogue::class);
    $subscriptions = app(Subscriptions::class);

    $tenant = Tenant::create(['slug' => 'alpha', 'name' => 'Alpha Kft.', 'timezone' => 'Europe/Budapest']);
    $context->bind($tenant->id, Mode::Test);

    $huf = new Currency('HUF', 0);
    $plan = $catalogue->createPlan('ventstudio', 'pro', 'Pro');
    $version = $catalogue->draftVersion($plan->id);
    $catalogue->addPrice($version->id, $huf, 'month', PricingModel::Flat, Money::of(11_900, $huf));
    $catalogue->publish($version->id);

    // No external_ref: this is the ordinary case for a customer the family
    // app never told us about, and a consumer must be able to tell "no
    // reference" apart from "the field is missing".
    $customerId = app(Customers::class)->create('Kovács Bt.')->id;

    $subscription = $subscriptions->create($customerId, $version->id, 'HUF')->id;
    $subscriptions->transition($subscription, SubscriptionState::Active, 'fizetve');
    $subscriptions->cancel($subscription, immediately: true, reason: 'vége');

    $events = DB::table('outbox_events')
        ->whereIn('name', ['subscription.changed', 'subscription.canceled'])
        ->whereRaw("payload->>'subscription_id' = ?", [$subscription])
        ->get();

    expect($events)->not->toBeEmpty();

    foreach ($events as $event) {
        $payload = json_decode((string) $event->payload, true);

        expect($payload)->toHaveKey('customer_ref')
            ->and($payload['customer_ref'])->toBeNull();
    }
});

it('customerRefFor NEM olvassa ki még egyszer a customer_id-t egy már betöltött soron — nincs plusz SELECT az applyDueSchedules ciklusban', function () {
    // `applyDueSchedules()` egy söprés: minden esedékes sorra lefut, és egy
    // felesleges SELECT itt nem egy, hanem N-szer fut le. `applySchedule()`
    // már betölti a teljes előfizetés-sort (`$subscription = $this->row(...)`),
    // aminek van `customer_id` oszlopa — a `customer_id` és a `customer_ref`
    // mezőnek EBBŐL kell jönnie, nem egy újabb lekérdezésből.
    $context = app(TenantContext::class);
    $catalogue = app(Catalogue::class);
    $subscriptions = app(Subscriptions::class);

    $tenant = Tenant::create(['slug' => 'alpha', 'name' => 'Alpha Kft.', 'timezone' => 'Europe/Budapest']);
    $context->bind($tenant->id, Mode::Test);

    $huf = new Currency('HUF', 0);
    $plan = $catalogue->createPlan('ventstudio', 'pro', 'Pro');

    $first = $catalogue->draftVersion($plan->id);
    $catalogue->addPrice($first->id, $huf, 'month', PricingModel::Flat, Money::of(11_900, $huf));
    $catalogue->publish($first->id);

    $second = $catalogue->draftVersion($plan->id);
    $catalogue->addPrice($second->id, $huf, 'month', PricingModel::Flat, Money::of(14_900, $huf));
    $catalogue->publish($second->id);

    $customerId = app(Customers::class)->create('Kovács Bt.', null, 'ventstudio:tenant_77')->id;

    Carbon::setTestNow(Carbon::parse('2026-03-01T10:00:00Z'));

    $subscription = $subscriptions->create($customerId, $first->id, 'HUF')->id;
    $subscriptions->transition($subscription, SubscriptionState::Active, 'fizetve');
    $subscriptions->scheduleChange($subscription, $second->id);

    Carbon::setTestNow(Carbon::parse('2026-04-01T10:00:01Z'));

    $customerIdSelects = [];

    DB::listen(function ($query) use (&$customerIdSelects): void {
        if (str_contains($query->sql, 'select "customer_id" from "subscriptions"')) {
            $customerIdSelects[] = $query->sql;
        }
    });

    expect($subscriptions->applyDueSchedules())->toBe(1)
        ->and($customerIdSelects)->toBe([]);
});
