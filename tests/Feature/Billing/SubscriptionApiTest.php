<?php

declare(strict_types=1);

use App\Modules\Catalog\Domain\Contracts\Catalogue;
use App\Modules\Catalog\Domain\Pricing\PricingModel;
use App\Modules\Customers\Domain\Contracts\Customers;
use App\Modules\Entitlements\Domain\Contracts\Entitlements;
use App\Modules\Platform\Domain\Contracts\TenantContext;
use App\Modules\Platform\Domain\Money\Currency;
use App\Modules\Platform\Domain\Money\Money;
use App\Modules\Platform\Domain\Tenancy\Mode;
use App\Modules\Platform\Infrastructure\Eloquent\Tenant;
use App\Modules\Platform\Infrastructure\Outbox\RelayOutbox;
use App\Modules\Subscriptions\Domain\Contracts\Subscriptions;
use App\Modules\Subscriptions\Domain\SubscriptionState;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Tests\Concerns\RefreshesSchema;

uses(RefreshesSchema::class);

/**
 * Vemoa M3.4 (2026-10-23): a family app reads its customer's subscription,
 * cancels it at the period end, and takes the cancellation back before the
 * end — through /v1, not the admin screen.
 */
beforeEach(function () {
    Queue::fake();
    Cache::flush();
    Carbon::setTestNow(Carbon::parse('2026-03-01T00:00:00', 'Europe/Budapest'));

    $this->context = app(TenantContext::class);
    $this->subscriptions = app(Subscriptions::class);
    $catalogue = app(Catalogue::class);

    $this->alpha = Tenant::create(['slug' => 'sub-api-alpha', 'name' => 'Alpha', 'timezone' => 'Europe/Budapest']);
    $this->beta = Tenant::create(['slug' => 'sub-api-beta', 'name' => 'Beta', 'timezone' => 'Europe/Budapest']);

    $this->context->bind($this->beta->id, Mode::Test);
    active_service_client([
        'client_id' => 'vemoa', 'name' => 'Vemoa',
        'scopes' => ['subscriptions.read', 'subscriptions.write'], 'customer_ref_prefix' => 'vemoa',
    ]);

    $this->context->bind($this->alpha->id, Mode::Test);
    active_service_client([
        'client_id' => 'vemoa', 'name' => 'Vemoa',
        'scopes' => ['subscriptions.read', 'subscriptions.write', 'entitlements.read'], 'customer_ref_prefix' => 'vemoa',
    ]);
    active_service_client([
        'client_id' => 'vemoa-ro', 'name' => 'Vemoa read-only',
        'scopes' => ['subscriptions.read'], 'customer_ref_prefix' => 'vemoaro',
    ]);
    active_service_client([
        'client_id' => 'other', 'name' => 'Other app',
        'scopes' => ['subscriptions.read', 'subscriptions.write'], 'customer_ref_prefix' => 'other',
    ]);

    $huf = new Currency('HUF', 0);
    $plan = $catalogue->createPlan('vemoa', 'pro', 'Pro');
    $version = $catalogue->draftVersion($plan->id);
    $catalogue->addPrice($version->id, $huf, 'month', PricingModel::Flat, Money::of(9_900, $huf));
    $catalogue->setFeature($version->id, 'staff', 5);
    $catalogue->publish($version->id);
    $this->version = $version->id;

    $this->customer = app(Customers::class)->create('Szalon Kft.', null, 'vemoa:biz_1')->id;
    $this->subscription = $this->subscriptions->create($this->customer, $version->id, 'HUF')->id;
    $this->subscriptions->transition($this->subscription, SubscriptionState::Active, 'fizetve');

    $foreign = app(Customers::class)->create('Idegen Kft.', null, 'other:biz_9')->id;
    $this->foreignSubscription = $this->subscriptions->create($foreign, $version->id, 'HUF')->id;

    app(RelayOutbox::class)->handle();
    $this->context->forget();

    Carbon::setTestNow(Carbon::parse('2026-03-10T09:00:00', 'Europe/Budapest'));
});

afterEach(fn () => Carbon::setTestNow());

function sub_api_token(string $tenantId, string $client = 'vemoa', string $scope = 'subscriptions.read subscriptions.write'): string
{
    return 'dev.'.base64_encode((string) json_encode([
        'aud' => 'ventpay', 'azp' => $client, 'tenant_id' => $tenantId, 'scope' => $scope,
    ]));
}

function sub_api_post(string $tenantId, string $uri, array $body = [], ?string $key = null, string $client = 'vemoa', string $scope = 'subscriptions.read subscriptions.write')
{
    return test()->withHeaders([
        'Authorization' => 'Bearer '.sub_api_token($tenantId, $client, $scope),
        'Idempotency-Key' => $key ?? (string) Str::uuid(),
    ])->postJson($uri, $body);
}

function sub_api_events(string $tenantId, string $name, ?string $customerRef = null): array
{
    return app(TenantContext::class)->runFor($tenantId, fn () => DB::table('outbox_events')
        ->where('name', $name)->orderBy('sequence')->get()
        ->map(fn (object $row): array => json_decode((string) $row->payload, true))
        ->filter(fn (array $payload): bool => $customerRef === null || ($payload['customer_ref'] ?? null) === $customerRef)
        ->values()->all(), Mode::Test);
}

it('GET /v1/subscriptions/{id} az előfizetést adja, a fogyasztó saját hivatkozásával', function () {
    test()->withHeaders(['Authorization' => 'Bearer '.sub_api_token($this->alpha->id)])
        ->getJson("/v1/subscriptions/{$this->subscription}")
        ->assertOk()
        ->assertJsonPath('data.id', $this->subscription)
        ->assertJsonPath('data.customer_ref', 'vemoa:biz_1')
        ->assertJsonPath('data.plan_version_id', $this->version)
        ->assertJsonPath('data.state', 'active')
        ->assertJsonPath('data.currency', 'HUF')
        ->assertJsonPath('data.interval', 'month')
        ->assertJsonPath('data.interval_count', 1)
        ->assertJsonPath('data.cancel_at_period_end', false)
        ->assertJsonPath('data.ended_at', null)
        ->assertJsonStructure(['data' => ['current_period_start', 'current_period_end', 'trial_end', 'canceled_at']]);
});

it('a GET-hez a subscriptions.read kell', function () {
    test()->withHeaders(['Authorization' => 'Bearer '.sub_api_token($this->alpha->id, scope: 'subscriptions.write')])
        ->getJson("/v1/subscriptions/{$this->subscription}")
        ->assertForbidden();
});

it('idegen bérlő, idegen előtag és értelmezhetetlen azonosító egyaránt 404', function (string $which) {
    [$tenant, $id, $client] = match ($which) {
        'foreign tenant' => [$this->beta->id, $this->subscription, 'vemoa'],
        'foreign prefix' => [$this->alpha->id, $this->foreignSubscription, 'vemoa'],
        'other app on ours' => [$this->alpha->id, $this->subscription, 'other'],
        'malformed' => [$this->alpha->id, 'not-a-uuid', 'vemoa'],
        'unknown' => [$this->alpha->id, (string) Str::uuid(), 'vemoa'],
    };

    test()->withHeaders(['Authorization' => 'Bearer '.sub_api_token($tenant, $client)])
        ->getJson("/v1/subscriptions/{$id}")
        ->assertNotFound();

    sub_api_post($tenant, "/v1/subscriptions/{$id}/cancel", client: $client)->assertNotFound();
    sub_api_post($tenant, "/v1/subscriptions/{$id}/resume", client: $client)->assertNotFound();
})->with(['foreign tenant', 'foreign prefix', 'other app on ours', 'malformed', 'unknown']);

it('a cancel alapból a periódus végére mond le: az állapot és a hozzáférés marad', function () {
    sub_api_post($this->alpha->id, "/v1/subscriptions/{$this->subscription}/cancel")
        ->assertOk()
        ->assertJsonPath('data.state', 'active')
        ->assertJsonPath('data.cancel_at_period_end', true)
        ->assertJsonPath('data.canceled_at', fn (?string $at): bool => $at !== null);

    $changed = sub_api_events($this->alpha->id, 'subscription.changed');
    expect(end($changed))->toMatchArray([
        'subscription_id' => $this->subscription,
        'change' => 'cancel_at_period_end',
        'customer_ref' => 'vemoa:biz_1',
    ]);
});

it('a lemondás és a visszavonás egy-egy entitlement.changed-et ad, verzióugrással — a hozzáférés közben teljes', function () {
    $before = sub_api_events($this->alpha->id, 'entitlement.changed', 'vemoa:biz_1');
    $version = end($before)['version'];

    sub_api_post($this->alpha->id, "/v1/subscriptions/{$this->subscription}/cancel")->assertOk();
    app(TenantContext::class)->runFor($this->alpha->id, fn () => app(RelayOutbox::class)->handle(), Mode::Test);

    $afterCancel = sub_api_events($this->alpha->id, 'entitlement.changed', 'vemoa:biz_1');
    expect(end($afterCancel))->toMatchArray([
        'version' => $version + 1,
        'access' => 'full',
        'status' => 'active',
        'cancel_at_period_end' => true,
        'customer_ref' => 'vemoa:biz_1',
    ]);

    test()->withHeaders(['Authorization' => 'Bearer '.sub_api_token($this->alpha->id, scope: 'entitlements.read')])
        ->getJson('/v1/entitlements?customer_ref=vemoa:biz_1')
        ->assertOk()
        ->assertJsonPath('access', 'full')
        ->assertJsonPath('cancel_at_period_end', true);

    sub_api_post($this->alpha->id, "/v1/subscriptions/{$this->subscription}/resume")
        ->assertOk()
        ->assertJsonPath('data.cancel_at_period_end', false)
        ->assertJsonPath('data.canceled_at', null);
    app(TenantContext::class)->runFor($this->alpha->id, fn () => app(RelayOutbox::class)->handle(), Mode::Test);

    $afterResume = sub_api_events($this->alpha->id, 'entitlement.changed', 'vemoa:biz_1');
    expect(end($afterResume))->toMatchArray(['version' => $version + 2, 'cancel_at_period_end' => false]);

    $changes = array_column(sub_api_events($this->alpha->id, 'subscription.changed'), 'change');
    expect(array_slice($changes, -2))->toBe(['cancel_at_period_end', 'cancellation_revoked']);
});

it('egy lemondás nélküli előfizetés etagje nem változik a bővítéstől — nincs fölösleges esemény', function () {
    $events = sub_api_events($this->alpha->id, 'entitlement.changed', 'vemoa:biz_1');

    app(TenantContext::class)->runFor($this->alpha->id, function () {
        app(Entitlements::class)->forget($this->customer);
        app(Entitlements::class)->record($this->customer);
    }, Mode::Test);

    expect(sub_api_events($this->alpha->id, 'entitlement.changed', 'vemoa:biz_1'))->toHaveCount(count($events));
});

it('egy második lemondás (új kulccsal) nem ír új eseményt — a kívánt állapot már megvan', function () {
    sub_api_post($this->alpha->id, "/v1/subscriptions/{$this->subscription}/cancel")->assertOk();
    $count = count(sub_api_events($this->alpha->id, 'subscription.changed'));

    sub_api_post($this->alpha->id, "/v1/subscriptions/{$this->subscription}/cancel", ['at_period_end' => true])
        ->assertOk()
        ->assertJsonPath('data.cancel_at_period_end', true);

    expect(sub_api_events($this->alpha->id, 'subscription.changed'))->toHaveCount($count);
});

it('ugyanaz az Idempotency-Key ugyanazt a választ adja, újabb írás nélkül', function () {
    $key = (string) Str::uuid();

    $first = sub_api_post($this->alpha->id, "/v1/subscriptions/{$this->subscription}/cancel", [], $key)->assertOk();
    $count = count(sub_api_events($this->alpha->id, 'subscription.changed'));

    sub_api_post($this->alpha->id, "/v1/subscriptions/{$this->subscription}/cancel", [], $key)
        ->assertOk()
        ->assertHeader('Idempotent-Replay', 'true')
        ->assertExactJson($first->json());

    expect(sub_api_events($this->alpha->id, 'subscription.changed'))->toHaveCount($count);
});

it('Idempotency-Key nélkül 400', function () {
    test()->withHeaders(['Authorization' => 'Bearer '.sub_api_token($this->alpha->id)])
        ->postJson("/v1/subscriptions/{$this->subscription}/cancel")
        ->assertStatus(400);
});

it('az írásokhoz a subscriptions.write kell', function () {
    sub_api_post($this->alpha->id, "/v1/subscriptions/{$this->subscription}/cancel", scope: 'subscriptions.read')
        ->assertForbidden();
    sub_api_post($this->alpha->id, "/v1/subscriptions/{$this->subscription}/resume", scope: 'subscriptions.read')
        ->assertForbidden();
});

it('at_period_end=false azonnal lemond: canceled, a hozzáférés visszavonva', function () {
    sub_api_post($this->alpha->id, "/v1/subscriptions/{$this->subscription}/cancel", ['at_period_end' => false])
        ->assertOk()
        ->assertJsonPath('data.state', 'canceled')
        ->assertJsonPath('data.ended_at', fn (?string $at): bool => $at !== null);

    expect(sub_api_events($this->alpha->id, 'subscription.canceled'))->toHaveCount(1);

    app(TenantContext::class)->runFor($this->alpha->id, fn () => app(RelayOutbox::class)->handle(), Mode::Test);
    $entitlement = sub_api_events($this->alpha->id, 'entitlement.changed', 'vemoa:biz_1');
    expect(end($entitlement))->toMatchArray(['access' => 'revoked', 'cancel_at_period_end' => false]);
});

it('az at_period_end csak logikai érték lehet', function () {
    sub_api_post($this->alpha->id, "/v1/subscriptions/{$this->subscription}/cancel", ['at_period_end' => 'soon'])
        ->assertStatus(422);
});

it('egy lezárt előfizetést nem lehet lemondani, és visszavonni sem — 409', function () {
    sub_api_post($this->alpha->id, "/v1/subscriptions/{$this->subscription}/cancel", ['at_period_end' => false])->assertOk();

    sub_api_post($this->alpha->id, "/v1/subscriptions/{$this->subscription}/cancel")->assertStatus(409);
    sub_api_post($this->alpha->id, "/v1/subscriptions/{$this->subscription}/resume")->assertStatus(409);
});

it('a resume lemondás nélkül nem ír semmit, és a jelen állapotot adja', function () {
    $count = count(sub_api_events($this->alpha->id, 'subscription.changed'));

    sub_api_post($this->alpha->id, "/v1/subscriptions/{$this->subscription}/resume")
        ->assertOk()
        ->assertJsonPath('data.cancel_at_period_end', false);

    expect(sub_api_events($this->alpha->id, 'subscription.changed'))->toHaveCount($count);
});

it('a periódus végén a lemondott előfizetés lezárul', function () {
    sub_api_post($this->alpha->id, "/v1/subscriptions/{$this->subscription}/cancel")->assertOk();

    Carbon::setTestNow(Carbon::parse('2026-04-02T00:00:00', 'Europe/Budapest'));
    app(TenantContext::class)->runFor($this->alpha->id, fn () => $this->subscriptions->endDueCancellations(), Mode::Test);

    test()->withHeaders(['Authorization' => 'Bearer '.sub_api_token($this->alpha->id)])
        ->getJson("/v1/subscriptions/{$this->subscription}")
        ->assertOk()
        ->assertJsonPath('data.state', 'canceled');
});

it('at_period_end=0 (űrlap- vagy szöveges logikai érték) is azonnali lemondás', function () {
    sub_api_post($this->alpha->id, "/v1/subscriptions/{$this->subscription}/cancel", ['at_period_end' => 0])
        ->assertOk()
        ->assertJsonPath('data.state', 'canceled');
});
