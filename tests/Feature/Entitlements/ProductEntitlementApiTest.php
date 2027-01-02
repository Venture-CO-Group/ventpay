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
use App\Modules\Platform\Infrastructure\Outbox\RelayOutbox;
use App\Modules\Subscriptions\Domain\ChangeReason;
use App\Modules\Subscriptions\Domain\Contracts\Subscriptions;
use App\Modules\Subscriptions\Domain\SubscriptionState;
use App\Modules\Webhooks\Domain\Contracts\OutboundAddresses;
use App\Modules\Webhooks\Domain\Contracts\WebhookEndpoints;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Tests\Concerns\RefreshesSchema;
use Tests\Doubles\AllowsAnyOutboundAddress;

uses(RefreshesSchema::class);

/**
 * `GET /v1/entitlements?customer_ref=…&product=…`: one customer holds several
 * apps' subscriptions side by side (tenant `venthub`), and an app reads the
 * plan and limits of ITS product only.
 */
beforeEach(function () {
    Queue::fake();
    Cache::flush();

    $this->context = app(TenantContext::class);
    $this->tenant = Tenant::create(['slug' => 'venthub', 'name' => 'ventHub', 'timezone' => 'Europe/Budapest']);
    $this->context->bind($this->tenant->id, Mode::Test);

    active_service_client([
        'customer_ref_prefix' => 'venthub', 'client_id' => 'venthub',
        'name' => 'ventHub', 'scopes' => ['entitlements.read'],
    ]);

    $this->watch = product_plan('ventwatch', 'starter', ['topics.max' => 3]);
    // The longer period makes ventSign the winner of the unscoped answer.
    $this->sign = product_plan('ventsign', 'team', ['signatures.monthly' => 100], 'year');

    $this->customer = app(Customers::class)->create('Teszt Kft.', null, 'venthub:org_1')->id;
    app(Customers::class)->create('Üres Kft.', null, 'venthub:org_empty');
    app(Customers::class)->create('Idegen Kft.', null, 'ventdocs:org_1');

    $this->watchSubscription = product_subscription($this->customer, $this->watch);
    $this->signSubscription = product_subscription($this->customer, $this->sign);

    $this->context->forget();
});

afterEach(fn () => app(TenantContext::class)->forget());

/**
 * @param  array<string, int|null>  $features
 * @return array{plan: string, version: string, interval: string}
 */
function product_plan(string $product, string $key, array $features, string $interval = 'month'): array
{
    $eur = new Currency('EUR', 2);
    $catalogue = app(Catalogue::class);
    $plan = $catalogue->createPlan($product, $key, ucfirst($key));
    $version = $catalogue->draftVersion($plan->id);
    $catalogue->addPrice($version->id, $eur, $interval, PricingModel::Flat, Money::of(1_000, $eur));

    foreach ($features as $feature => $limit) {
        $catalogue->setFeature($version->id, $feature, $limit);
    }

    $catalogue->publish($version->id);

    return ['plan' => $plan->id, 'version' => $version->id, 'interval' => $interval];
}

/**
 * @param  array{plan: string, version: string, interval: string}  $plan
 */
function product_subscription(string $customerId, array $plan): string
{
    $id = app(Subscriptions::class)->create(customerId: $customerId, planVersionId: $plan['version'], currency: 'EUR', interval: $plan['interval'])->id;
    app(Subscriptions::class)->transition($id, SubscriptionState::Active, 'teszt');

    return $id;
}

/**
 * @param  array<string, string>  $headers
 */
function product_get(string $query, string $client = 'venthub', array $headers = []): TestResponse
{
    $token = 'dev.'.base64_encode((string) json_encode([
        'aud' => 'ventpay', 'azp' => $client, 'tenant_id' => test()->tenant->id, 'scope' => 'entitlements.read',
    ]));

    return test()->flushHeaders()->withHeaders($headers + ['Authorization' => 'Bearer '.$token])
        ->getJson('/v1/entitlements?'.$query);
}

function in_test_world(Closure $work): mixed
{
    return app(TenantContext::class)->runFor(test()->tenant->id, $work, Mode::Test);
}

it('answers with the plan and limits of the asked product only', function () {
    product_get('customer_ref=venthub:org_1&product=ventwatch')
        ->assertOk()
        ->assertJsonPath('plan', 'starter')
        ->assertJsonPath('features', ['topics.max' => 3])
        ->assertJsonPath('access', 'full')
        ->assertJsonPath('product', 'ventwatch')
        ->assertJsonPath('livemode', false);

    product_get('customer_ref=venthub:org_1&product=ventsign')
        ->assertOk()
        ->assertJsonPath('plan', 'team')
        ->assertJsonPath('features', ['signatures.monthly' => 100])
        ->assertJsonPath('product', 'ventsign');
});

it('leaves the answer without product exactly as it was', function () {
    $response = product_get('customer_ref=venthub:org_1')->assertOk();

    expect(array_keys($response->json()))
        ->toBe(['plan', 'status', 'features', 'access', 'valid_until', 'etag', 'cancel_at_period_end'])
        ->and($response->json('plan'))->toBe('team')
        // The formula the etag had before the parameter existed.
        ->and($response->json('etag'))->toBe(hash('sha256', json_encode([
            'team', 'active', 'full', ['signatures.monthly' => 100], $response->json('valid_until'),
        ], JSON_THROW_ON_ERROR)));
});

it('gives every product its own etag and honours it conditionally', function () {
    $watch = product_get('customer_ref=venthub:org_1&product=ventwatch')->headers->get('ETag');
    $sign = product_get('customer_ref=venthub:org_1&product=ventsign')->headers->get('ETag');
    $unscoped = product_get('customer_ref=venthub:org_1')->headers->get('ETag');

    expect([$watch, $sign, $unscoped])->toHaveCount(3)
        ->and(array_unique([$watch, $sign, $unscoped]))->toHaveCount(3);

    product_get('customer_ref=venthub:org_1&product=ventwatch', headers: ['If-None-Match' => $watch])->assertStatus(304);
    product_get('customer_ref=venthub:org_1&product=ventwatch', headers: ['If-None-Match' => $sign])->assertOk();
    product_get('customer_ref=venthub:org_1&product=ventwatch', headers: ['If-None-Match' => $unscoped])->assertOk();
});

it('answers revoked, not 404, for a customer without that product', function (string $reference) {
    $response = product_get("customer_ref={$reference}&product=ventmail")->assertOk();

    $response->assertJsonPath('plan', null)
        ->assertJsonPath('status', 'none')
        ->assertJsonPath('access', 'revoked')
        ->assertJsonPath('valid_until', null)
        ->assertJsonPath('product', 'ventmail')
        ->assertJsonPath('livemode', false);
    expect($response->getContent())->toContain('"features":{}');

    // Two products a customer lacks are still two different answers.
    expect(product_get("customer_ref={$reference}&product=venturl")->json('etag'))->not->toBe($response->json('etag'));
})->with(['holds other products' => ['venthub:org_1'], 'holds nothing' => ['venthub:org_empty']]);

it('answers 404 for an unknown or foreign customer', function (string $reference) {
    product_get("customer_ref={$reference}&product=ventwatch")
        ->assertNotFound()
        ->assertJsonPath('type', fn (string $type): bool => str_ends_with($type, 'customer-not-found'));
})->with(['unknown' => ['venthub:nobody'], 'another prefix' => ['ventdocs:org_1']]);

it('refuses an empty or malformed product instead of ignoring it', function (string $query) {
    product_get('customer_ref=venthub:org_1&'.$query)->assertStatus(422);
})->with([
    'product=', 'product[]=ventwatch', 'product='.str_repeat('a', 65),
    // Not the catalogue's key shape, invalid UTF-8 included: 422, never 500.
    'product=%FF', 'product=vent%FFwatch', 'product=%C3%28', 'product=VentWatch', 'product=vent%20watch',
    'product=ventwatch%3Ax', 'product=vent%00watch',
]);

it('changes the product etag with the product subscription, through the relay', function () {
    $before = product_get('customer_ref=venthub:org_1&product=ventwatch')->json('etag');

    in_test_world(function () {
        app(Subscriptions::class)->cancel($this->watchSubscription, false, 'teszt');
        app(RelayOutbox::class)->handle();
    });

    $ending = product_get('customer_ref=venthub:org_1&product=ventwatch')
        ->assertJsonPath('cancel_at_period_end', true);

    expect($ending->json('etag'))->not->toBe($before);

    in_test_world(function () {
        app(Subscriptions::class)->transition($this->watchSubscription, SubscriptionState::Canceled, 'teszt');
        app(RelayOutbox::class)->handle();
    });

    $gone = product_get('customer_ref=venthub:org_1&product=ventwatch')->assertJsonPath('access', 'revoked');

    expect($gone->json('etag'))->not->toBe($ending->json('etag'));
    // The other product is untouched.
    product_get('customer_ref=venthub:org_1&product=ventsign')->assertJsonPath('access', 'full');
});

it('records no snapshot and no event for a product-scoped read', function () {
    $counts = fn (): array => in_test_world(fn (): array => [
        DB::table('entitlement_snapshots')->count(),
        DB::table('outbox_events')->where('name', 'entitlement.changed')->count(),
    ]);
    $before = $counts();

    product_get('customer_ref=venthub:org_1&product=ventwatch')->assertOk();
    product_get('customer_ref=venthub:org_1&product=ventmail')->assertOk();

    expect($counts())->toBe($before);
});

it('says livemode true in the live world', function () {
    $this->context->runFor($this->tenant->id, function () {
        active_service_client([
            'customer_ref_prefix' => 'venthub', 'client_id' => 'venthub-live', 'prefix_role' => 'reader',
            'name' => 'live', 'scopes' => ['entitlements.read'], 'livemode' => true,
        ]);
        app(Customers::class)->create('Éles Kft.', null, 'venthub:org_live');
    }, Mode::Live);

    product_get('customer_ref=venthub:org_live&product=ventwatch', 'venthub-live')
        ->assertOk()
        ->assertJsonPath('livemode', true)
        ->assertJsonPath('access', 'revoked');
});

/**
 * ventWatch's client: a read-only companion of ventHub's prefix.
 *
 * @param  list<string>  $plans
 */
function register_watch_reader(array $plans = []): void
{
    test()->artisan('ventpay:register-service-client', [
        'tenant' => 'venthub', 'client_id' => 'ventwatch', '--name' => 'ventWatch', '--prefix' => 'venthub',
        '--scope' => ['entitlements.read'], '--plan' => $plans, '--reader' => true, '--attest' => true,
        '--mode' => 'test',
    ])->assertSuccessful();
    app(TenantContext::class)->forget();
}

it('lets a read-only companion read the owner\'s customers and nothing else', function () {
    register_watch_reader();

    product_get('customer_ref=venthub:org_1&product=ventwatch', 'ventwatch')->assertOk()->assertJsonPath('plan', 'starter');
    product_get('customer_ref=ventdocs:org_1&product=ventwatch', 'ventwatch')->assertNotFound();

    test()->flushHeaders()->withHeaders([
        'Authorization' => 'Bearer dev.'.base64_encode((string) json_encode([
            'aud' => 'ventpay', 'azp' => 'ventwatch', 'tenant_id' => $this->tenant->id,
        ])),
        'Idempotency-Key' => (string) Str::uuid(),
    ])->postJson('/v1/checkout-sessions', ['customer_ref' => 'venthub:org_1'])->assertForbidden();
});

it('keeps a plan-listed client on its own product, whether or not the customer holds the other one', function () {
    register_watch_reader([$this->watch['plan']]);

    product_get('customer_ref=venthub:org_1&product=ventwatch', 'ventwatch')->assertOk()->assertJsonPath('plan', 'starter');
    product_get('customer_ref=venthub:org_empty&product=ventwatch', 'ventwatch')->assertOk()->assertJsonPath('access', 'revoked');

    // Held, not held and not existing: one answer, so none of them says
    // anything about another app's sales.
    product_get('customer_ref=venthub:org_1&product=ventsign', 'ventwatch')->assertNotFound();
    product_get('customer_ref=venthub:org_empty&product=ventsign', 'ventwatch')->assertNotFound();
    product_get('customer_ref=venthub:org_1&product=nothing', 'ventwatch')->assertNotFound();
});

it('refuses a plan of the listed product that is not on the list', function () {
    $business = in_test_world(fn (): array => product_plan('ventwatch', 'business', ['topics.max' => 30]));
    register_watch_reader([$business['plan']]);

    product_get('customer_ref=venthub:org_1&product=ventwatch', 'ventwatch')->assertNotFound();
});

it('tells a consumer about a non-winning subscription through subscription.changed only, on every prefixed endpoint', function () {
    config()->set('ventpay.webhooks.signing_secret', 'ventpay-test-platform-signing-secret-0001');
    app()->instance(OutboundAddresses::class, new AllowsAnyOutboundAddress);

    $events = in_test_world(function (): array {
        // Twice: the first pass records the first snapshot, whose own
        // `entitlement.changed` only leaves with the next one.
        app(RelayOutbox::class)->handle();
        app(RelayOutbox::class)->handle();

        $names = ['subscription.changed', 'entitlement.changed'];
        $hub = app(WebhookEndpoints::class)->register('https://hooks.example.com/hub', $names, null, 'venthub');
        $watch = app(WebhookEndpoints::class)->register('https://hooks.example.com/watch', $names, null, 'venthub');

        app(Subscriptions::class)->transition($this->watchSubscription, SubscriptionState::PastDue, 'teszt');
        app(RelayOutbox::class)->handle();

        return DB::table('webhook_deliveries')->whereIn('endpoint_id', [$hub->id, $watch->id])
            ->get()->map(fn (object $row): string => $row->endpoint_id.' '.$row->event_name)->sort()->values()->all();
    });

    // The winner (ventSign) did not move, so no entitlement.changed: a
    // consumer must listen to subscription.* and re-read with `product`.
    expect($events)->toHaveCount(2)
        ->and(array_map(fn (string $line): string => Str::after($line, ' '), $events))
        ->toBe(['subscription.changed', 'subscription.changed']);
});

it('answers revoked with the plan filled in for an abandoned checkout', function (SubscriptionState $state) {
    in_test_world(function () use ($state) {
        $customer = app(Customers::class)->create('Félbehagyó Kft.', null, 'venthub:org_abandoned')->id;
        $id = app(Subscriptions::class)->create(customerId: $customer, planVersionId: $this->watch['version'], currency: 'EUR')->id;

        if (app(Subscriptions::class)->find($id)->state !== $state) {
            app(Subscriptions::class)->transition($id, $state, 'teszt');
        }
    });

    product_get('customer_ref=venthub:org_abandoned&product=ventwatch')
        ->assertOk()
        ->assertJsonPath('status', $state->value)
        ->assertJsonPath('access', 'revoked')
        ->assertJsonPath('plan', 'starter');
})->with([SubscriptionState::Incomplete, SubscriptionState::IncompleteExpired]);

it('refuses a customer_ref the database cannot read with 422, never 500', function (string $query) {
    product_get($query)->assertStatus(422);
})->with([
    'customer_ref=%FF', 'customer_ref=venthub%3A%FF', 'customer_ref=venthub%3Ao%00rg',
    'customer_ref=%FF&product=ventwatch', 'customer_ref=venthub%3Ao%00rg&product=ventwatch',
]);

/**
 * A per-person plan: the subscription's quantity is the number of seats.
 *
 * @return array{plan: string, version: string, interval: string}
 */
function seat_plan(string $product = 'ventvault', string $key = 'team'): array
{
    $eur = new Currency('EUR', 2);
    $catalogue = app(Catalogue::class);
    $plan = $catalogue->createPlan($product, $key, ucfirst($key));
    $version = $catalogue->draftVersion($plan->id);
    $catalogue->addPrice($version->id, $eur, 'month', PricingModel::PerUnit, Money::of(500, $eur));
    $catalogue->setFeature($version->id, 'storage_gb.per_unit', 200);
    $catalogue->publish($version->id);

    return ['plan' => $plan->id, 'version' => $version->id, 'interval' => 'month'];
}

/**
 * @return array{string, array{plan: string, version: string, interval: string}} subscription id and plan
 */
function seat_subscription(int $seats): array
{
    return in_test_world(function () use ($seats): array {
        $plan = seat_plan();
        $subscriptions = app(Subscriptions::class);
        $id = $subscriptions->create(customerId: test()->customer, planVersionId: $plan['version'], currency: 'EUR', quantity: $seats)->id;
        $subscriptions->transition($id, SubscriptionState::Active, 'teszt');
        app(RelayOutbox::class)->handle();

        return [$id, $plan];
    });
}

it('tells how many units the product subscription has: the seats, or one for a flat plan', function () {
    seat_subscription(5);

    product_get('customer_ref=venthub:org_1&product=ventvault')->assertOk()->assertJsonPath('quantity', 5);
    product_get('customer_ref=venthub:org_1&product=ventwatch')->assertOk()->assertJsonPath('quantity', 1);
});

it('has no quantity to tell without a plan, or for a revoked one', function () {
    $response = product_get('customer_ref=venthub:org_1&product=ventmail')->assertOk();
    expect($response->json())->toHaveKey('quantity')->and($response->json('quantity'))->toBeNull();

    [$id] = seat_subscription(5);
    in_test_world(function () use ($id): void {
        app(Subscriptions::class)->transition($id, SubscriptionState::Canceled, 'teszt');
        app(RelayOutbox::class)->handle();
    });

    $gone = product_get('customer_ref=venthub:org_1&product=ventvault')
        ->assertJsonPath('plan', 'team')
        ->assertJsonPath('access', 'revoked');
    expect($gone->json('quantity'))->toBeNull();
});

it('answers a seat change anew on the product and leaves the unscoped answer and its events alone', function () {
    [$id, $plan] = seat_subscription(5);
    // Twice: the first pass records the snapshot, the second relays its event.
    in_test_world(fn () => app(RelayOutbox::class)->handle());

    $before = product_get('customer_ref=venthub:org_1&product=ventvault')->headers->get('ETag');
    $unscoped = product_get('customer_ref=venthub:org_1')->assertOk();
    $history = fn (): array => in_test_world(fn (): array => [
        DB::table('entitlement_snapshots')->count(),
        DB::table('outbox_events')->where('name', 'entitlement.changed')->count(),
    ]);
    $recorded = $history();

    in_test_world(function () use ($id, $plan): void {
        app(Subscriptions::class)->changeNow($id, $plan['version'], ChangeReason::CustomerRequest, 8);
        app(RelayOutbox::class)->handle();
    });

    product_get('customer_ref=venthub:org_1&product=ventvault', headers: ['If-None-Match' => $before])
        ->assertOk()
        ->assertJsonPath('quantity', 8);

    $after = product_get('customer_ref=venthub:org_1');
    expect($after->getContent())->toBe($unscoped->getContent())
        ->and($after->headers->get('ETag'))->toBe($unscoped->headers->get('ETag'))
        ->and($after->json())->not->toHaveKey('quantity')
        ->and($history())->toBe($recorded);

    $payload = in_test_world(fn (): array => json_decode((string) DB::table('outbox_events')
        ->where('name', 'subscription.changed')
        ->where('payload->change', 'quantity')
        ->value('payload'), true));
    expect($payload)->toMatchArray(['customer_id' => $this->customer, 'customer_ref' => 'venthub:org_1', 'quantity' => 8]);
});

it('keeps reporting the seats in force until a scheduled decrease applies', function () {
    [$id, $plan] = seat_subscription(5);

    in_test_world(function () use ($id, $plan): void {
        app(Subscriptions::class)->scheduleChange($id, $plan['version'], 2);
        app(RelayOutbox::class)->handle();
    });

    $before = product_get('customer_ref=venthub:org_1&product=ventvault')->assertJsonPath('quantity', 5);

    $this->travel(32)->days();
    in_test_world(function (): void {
        expect(app(Subscriptions::class)->applyDueSchedules())->toBe(1);
        app(RelayOutbox::class)->handle();
    });

    $after = product_get('customer_ref=venthub:org_1&product=ventvault')->assertJsonPath('quantity', 2);
    expect($after->json('etag'))->not->toBe($before->json('etag'));
});

it('reads the seats of all the product subscriptions in one query', function () {
    [$id, $plan] = seat_subscription(5);
    in_test_world(function () use ($id, $plan): void {
        app(Subscriptions::class)->transition($id, SubscriptionState::Canceled, 'teszt');
        product_subscription(test()->customer, $plan);
        app(RelayOutbox::class)->handle();
    });
    Cache::flush();

    DB::enableQueryLog();
    product_get('customer_ref=venthub:org_1&product=ventvault')->assertOk()->assertJsonPath('quantity', 1);
    $reads = array_filter(DB::getQueryLog(), fn (array $query): bool => str_contains($query['query'], 'subscription_phases'));
    DB::disableQueryLog();

    expect($reads)->toHaveCount(1);
});

it('reads the seats from the open phase, whatever order the rows come back in', function () {
    [$id] = seat_subscription(5);

    // A closed phase written AFTER the open one: an unfiltered read would meet it last and keep its quantity.
    in_test_world(function () use ($id): void {
        $open = (array) DB::table('subscription_phases')->where('subscription_id', $id)->whereNull('ended_at')->sole();

        unset($open['ordinal']);

        DB::table('subscription_phases')->insert([
            'id' => (string) Str::uuid(),
            'quantity' => 99,
            'started_at' => now()->subMonths(2),
            'ended_at' => now()->subMonth(),
        ] + $open);
    });
    Cache::flush();

    product_get('customer_ref=venthub:org_1&product=ventvault')->assertOk()->assertJsonPath('quantity', 5);
});
