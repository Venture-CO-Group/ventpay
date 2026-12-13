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
use App\Modules\Subscriptions\Domain\Contracts\Subscriptions;
use App\Modules\Subscriptions\Domain\SubscriptionState;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Tests\Concerns\RefreshesSchema;

uses(RefreshesSchema::class);

/*
 * Seat-only change (v1.33.0): `PATCH /v1/subscriptions/{id}` with `{quantity}`.
 * Same plan version, the seats moved — through the same changeNow() and the
 * same proration as a plan change, so the preview and the change cannot
 * disagree.
 */
beforeEach(function () {
    $this->context = app(TenantContext::class);
    $catalogue = app(Catalogue::class);
    $this->subscriptions = app(Subscriptions::class);

    $this->alpha = Tenant::create(['slug' => 'alpha', 'name' => 'Alpha Kft.', 'timezone' => 'Europe/Budapest']);
    $this->beta = Tenant::create(['slug' => 'beta', 'name' => 'Beta Kft.', 'timezone' => 'UTC']);

    foreach ([$this->alpha, $this->beta] as $tenant) {
        $this->context->bind($tenant->id, Mode::Test);
        active_service_client([
            'customer_ref_prefix' => 'venttask', 'client_id' => 'venttask',
            'name' => 'ventTask', 'scopes' => ['subscriptions.read', 'subscriptions.write'],
        ]);
    }

    $this->context->bind($this->alpha->id, Mode::Test);

    $huf = new Currency('HUF', 0);
    $plan = $catalogue->createPlan('venttask', 'team', 'Team');

    $perSeat = $catalogue->draftVersion($plan->id);
    $catalogue->addPrice($perSeat->id, $huf, 'month', PricingModel::PerUnit, Money::of(20_000, $huf));
    $catalogue->publish($perSeat->id);
    $this->perSeat = $perSeat->id;
    $this->teamPlanId = $plan->id;

    $flatPlan = $catalogue->createPlan('venttask', 'solo', 'Solo');
    $flat = $catalogue->draftVersion($flatPlan->id);
    $catalogue->addPrice($flat->id, $huf, 'month', PricingModel::Flat, Money::of(5_990, $huf));
    $catalogue->publish($flat->id);
    $this->flat = $flat->id;

    Carbon::setTestNow(Carbon::parse('2026-03-01T00:00:00', 'Europe/Budapest'));

    $customers = app(Customers::class);
    $this->subscription = $this->subscriptions->create($customers->create('Kovács Bt.', null, 'venttask:kovacs')->id, $perSeat->id, 'HUF', quantity: 3);
    $this->subscriptions->transition($this->subscription->id, SubscriptionState::Active, 'fizetve');

    $this->flatSubscription = $this->subscriptions->create($customers->create('Nagy Bt.', null, 'venttask:nagy')->id, $flat->id, 'HUF');
    $this->subscriptions->transition($this->flatSubscription->id, SubscriptionState::Active, 'fizetve');

    Carbon::setTestNow(Carbon::parse('2026-03-16T00:00:00', 'Europe/Budapest'));
});

afterEach(fn () => Carbon::setTestNow());

function seat_patch(string $tenantId, string $subscriptionId, array $body, ?string $key = null, bool $withKey = true): TestResponse
{
    $token = 'dev.'.base64_encode((string) json_encode([
        'aud' => 'ventpay', 'azp' => 'venttask', 'tenant_id' => $tenantId, 'scope' => 'subscriptions.read subscriptions.write',
    ]));
    $headers = ['Authorization' => 'Bearer '.$token];

    if ($withKey) {
        $headers['Idempotency-Key'] = $key ?? (string) Str::uuid();
    }

    return test()->withHeaders($headers)->patchJson("/v1/subscriptions/{$subscriptionId}", $body);
}

it('a férőhelyszám váltása arányosít: jóváírás a régi, terhelés az új darabszámra, egész minor egységben', function () {
    $response = seat_patch($this->alpha->id, $this->subscription->id, ['quantity' => 5]);

    // 31 napos periódus, 16 nap hátra: 60 000 × 16/31 = 30 967,7 → 30 968; 100 000 × 16/31 = 51 612,9 → 51 613.
    $response->assertOk()
        ->assertJsonPath('data.id', $this->subscription->id)
        ->assertJsonPath('data.plan_version_id', $this->perSeat)
        ->assertJsonPath('data.quantity', 5)
        ->assertJsonPath('data.proration.lines.0.kind', 'proration_credit')
        ->assertJsonPath('data.proration.lines.0.amount.amount_minor', -30_968)
        ->assertJsonPath('data.proration.lines.0.quantity', 3)
        ->assertJsonPath('data.proration.lines.1.kind', 'proration_debit')
        ->assertJsonPath('data.proration.lines.1.amount.amount_minor', 51_613)
        ->assertJsonPath('data.proration.lines.1.quantity', 5)
        ->assertJsonPath('data.proration.period_net.amount_minor', 20_645);

    $this->context->bind($this->alpha->id, Mode::Test);

    expect(DB::table('subscription_items')->where('subscription_id', $this->subscription->id)->value('quantity'))->toBe(5)
        ->and(DB::table('subscription_phases')->where('subscription_id', $this->subscription->id)->whereNull('ended_at')->value('quantity'))->toBe(5)
        ->and(DB::table('subscription_phases')->where('subscription_id', $this->subscription->id)->count())->toBe(2);
});

it('a preview és a végrehajtott férőhelyváltás ugyanazt az összeget adja', function () {
    $token = 'dev.'.base64_encode((string) json_encode([
        'aud' => 'ventpay', 'azp' => 'venttask', 'tenant_id' => $this->alpha->id, 'scope' => 'subscriptions.read subscriptions.write',
    ]));

    $preview = test()->withHeaders(['Authorization' => 'Bearer '.$token, 'Idempotency-Key' => (string) Str::uuid()])
        ->postJson("/v1/subscriptions/{$this->subscription->id}/preview", ['plan_version_id' => $this->perSeat, 'quantity' => 5]);

    $preview->assertOk();

    $applied = seat_patch($this->alpha->id, $this->subscription->id, ['quantity' => 5]);

    expect($applied->json('data.proration'))->toBe($preview->json('data'));
});

it('a váltás subscription.changed eseményt ad `quantity` változással, és auditált', function () {
    seat_patch($this->alpha->id, $this->subscription->id, ['quantity' => 2])->assertOk();

    $this->context->bind($this->alpha->id, Mode::Test);

    $event = DB::table('outbox_events')->where('name', 'subscription.changed')->whereRaw("payload->>'change' = ?", ['quantity'])->first();

    expect($event)->not->toBeNull();

    $payload = json_decode((string) $event->payload, true);

    expect($payload['quantity'])->toBe(2)
        ->and($payload['plan_version_id'])->toBe($this->perSeat)
        ->and($payload['effective'])->toBe('immediately')
        ->and($payload['customer_ref'])->toBe('venttask:kovacs');

    $audit = json_decode((string) DB::table('audit_logs')->where('action', 'subscription.quantity_changed')->value('changes'), true);

    expect($audit)->toMatchArray(['from_quantity' => 3, 'quantity' => 2, 'reason' => 'quantity_change']);
});

it('idempotencia-kulcs nélkül nem fut le', function () {
    seat_patch($this->alpha->id, $this->subscription->id, ['quantity' => 5], withKey: false)->assertStatus(400);

    $this->context->bind($this->alpha->id, Mode::Test);
    expect(DB::table('subscription_phases')->where('subscription_id', $this->subscription->id)->count())->toBe(1);
});

it('ugyanazzal a kulccsal újrajátszva nem nyit második fázist', function () {
    $key = (string) Str::uuid();

    $first = seat_patch($this->alpha->id, $this->subscription->id, ['quantity' => 5], $key);
    $second = seat_patch($this->alpha->id, $this->subscription->id, ['quantity' => 5], $key);

    expect($second->getStatusCode())->toBe(200)
        ->and($second->json('data.proration'))->toBe($first->json('data.proration'));

    $this->context->bind($this->alpha->id, Mode::Test);
    expect(DB::table('subscription_phases')->where('subscription_id', $this->subscription->id)->count())->toBe(2);
});

it('ugyanannyi férőhelyre nincs váltás: 422 quantity-unchanged, semmi nem íródik', function () {
    seat_patch($this->alpha->id, $this->subscription->id, ['quantity' => 3])
        ->assertStatus(422)
        ->assertJsonPath('type', fn (string $type): bool => str_ends_with($type, 'quantity-unchanged'));

    $this->context->bind($this->alpha->id, Mode::Test);
    expect(DB::table('subscription_phases')->where('subscription_id', $this->subscription->id)->count())->toBe(1);
});

it('a nulla, a negatív, a nem egész és a plafon fölötti mennyiség 422', function (mixed $quantity) {
    config(['ventpay.billing.max_seat_quantity' => 1000]);

    seat_patch($this->alpha->id, $this->subscription->id, ['quantity' => $quantity])->assertStatus(422);
    seat_patch($this->alpha->id, $this->subscription->id, [])->assertStatus(422);
})->with([0, -2, 2.5, 'sok', 1001]);

it('a plafon konfigurációból jön', function () {
    config(['ventpay.billing.max_seat_quantity' => 4]);

    seat_patch($this->alpha->id, $this->subscription->id, ['quantity' => 5])->assertStatus(422);
    seat_patch($this->alpha->id, $this->subscription->id, ['quantity' => 4])->assertOk();
});

it('flat áron nincs férőhely: 422 quantity-not-applicable', function () {
    seat_patch($this->alpha->id, $this->flatSubscription->id, ['quantity' => 2])
        ->assertStatus(422)
        ->assertJsonPath('type', fn (string $type): bool => str_ends_with($type, 'quantity-not-applicable'));
});

it('másik bérlő előfizetésére 404', function () {
    seat_patch($this->beta->id, $this->subscription->id, ['quantity' => 5])->assertNotFound();
});

it('lezárt előfizetésen 409', function () {
    $this->subscriptions->cancel($this->subscription->id, true, 'teszt');

    seat_patch($this->alpha->id, $this->subscription->id, ['quantity' => 5])->assertStatus(409);
});

it('az előfizetés olvasása is mutatja a férőhelyszámot', function () {
    $token = 'dev.'.base64_encode((string) json_encode([
        'aud' => 'ventpay', 'azp' => 'venttask', 'tenant_id' => $this->alpha->id, 'scope' => 'subscriptions.read',
    ]));

    test()->withHeaders(['Authorization' => 'Bearer '.$token])
        ->getJson("/v1/subscriptions/{$this->subscription->id}")
        ->assertOk()
        ->assertJsonPath('data.quantity', 3);
});

it('a váltás előtt függő, határra ütemezett változást visszavonja — a régi szabály, az új úton is', function () {
    $this->subscriptions->scheduleChange($this->subscription->id, $this->perSeat, 8);

    seat_patch($this->alpha->id, $this->subscription->id, ['quantity' => 4])->assertOk();

    $this->context->bind($this->alpha->id, Mode::Test);
    expect($this->subscriptions->applyDueSchedules())->toBe(0);
});

it('a /change is elfogadja ugyanazt a verziót, ha a darabszám más — és ugyanazt számolja, mint a PATCH', function () {
    $token = 'dev.'.base64_encode((string) json_encode([
        'aud' => 'ventpay', 'azp' => 'venttask', 'tenant_id' => $this->alpha->id, 'scope' => 'subscriptions.read subscriptions.write',
    ]));

    $change = test()->withHeaders(['Authorization' => 'Bearer '.$token, 'Idempotency-Key' => (string) Str::uuid()])
        ->postJson("/v1/subscriptions/{$this->subscription->id}/change", [
            'plan_version_id' => $this->perSeat, 'reason' => 'quantity_change', 'quantity' => 5,
        ]);

    $change->assertOk()->assertJsonPath('data.proration.period_net.amount_minor', 20_645);
});

it('ugyanaz a verzió darabszám nélkül, vagy ugyanannyi darabbal továbbra is elutasított — a preview-n és a /change-en egyaránt', function () {
    $token = 'dev.'.base64_encode((string) json_encode([
        'aud' => 'ventpay', 'azp' => 'venttask', 'tenant_id' => $this->alpha->id, 'scope' => 'subscriptions.read subscriptions.write',
    ]));

    foreach ([[], ['quantity' => 3]] as $extra) {
        test()->withHeaders(['Authorization' => 'Bearer '.$token, 'Idempotency-Key' => (string) Str::uuid()])
            ->postJson("/v1/subscriptions/{$this->subscription->id}/preview", ['plan_version_id' => $this->perSeat] + $extra)
            ->assertStatus(400);

        test()->withHeaders(['Authorization' => 'Bearer '.$token, 'Idempotency-Key' => (string) Str::uuid()])
            ->postJson("/v1/subscriptions/{$this->subscription->id}/change", ['plan_version_id' => $this->perSeat, 'reason' => 'quantity_change'] + $extra)
            ->assertStatus(400);
    }
});

/**
 * Lets another writer "commit" a seat change in the gap between what a request
 * read and the moment it takes the subscription's row lock: the mutation runs
 * just before the first `for update` statement of the request.
 */
function race_before_lock(string $subscriptionId, int $seats): void
{
    $done = false;

    DB::beforeExecuting(function (string $query) use (&$done, $subscriptionId, $seats): void {
        if ($done || ! str_contains($query, 'for update') || ! str_contains($query, 'from "subscriptions"')) {
            return;
        }

        $done = true;
        DB::table('subscription_phases')->where('subscription_id', $subscriptionId)->whereNull('ended_at')->update(['quantity' => $seats]);
        DB::table('subscription_items')->where('subscription_id', $subscriptionId)->update(['quantity' => $seats]);
    });
}

it('két versengő férőhelyváltásból a második 409-et kap, és nem ír felül semmit', function () {
    race_before_lock($this->subscription->id, 7);

    seat_patch($this->alpha->id, $this->subscription->id, ['quantity' => 5])->assertStatus(409);

    $this->context->bind($this->alpha->id, Mode::Test);

    expect(DB::table('subscription_phases')->where('subscription_id', $this->subscription->id)->count())->toBe(1)
        ->and(DB::table('outbox_events')->whereRaw("payload->>'change' = ?", ['quantity'])->count())->toBe(0);
});

it('egy versengő férőhelyváltás után a darabszámot örökítő csomagváltás 409 — nem írja vissza a régi darabszámot', function () {
    $catalogue = app(Catalogue::class);
    $other = $catalogue->draftVersion($this->teamPlanId);
    $catalogue->addPrice($other->id, new Currency('HUF', 0), 'month', PricingModel::PerUnit, Money::of(30_000, new Currency('HUF', 0)));
    $catalogue->publish($other->id);

    race_before_lock($this->subscription->id, 7);

    $token = 'dev.'.base64_encode((string) json_encode([
        'aud' => 'ventpay', 'azp' => 'venttask', 'tenant_id' => $this->alpha->id, 'scope' => 'subscriptions.read subscriptions.write',
    ]));

    test()->withHeaders(['Authorization' => 'Bearer '.$token, 'Idempotency-Key' => (string) Str::uuid()])
        ->postJson("/v1/subscriptions/{$this->subscription->id}/change", ['plan_version_id' => $other->id, 'reason' => 'upgrade'])
        ->assertStatus(409);

    $this->context->bind($this->alpha->id, Mode::Test);

    // Refused whole: the plan did not move and no phase was opened on the old seats.
    expect(DB::table('subscriptions')->where('id', $this->subscription->id)->value('plan_version_id'))->toBe($this->perSeat)
        ->and(DB::table('subscription_phases')->where('subscription_id', $this->subscription->id)->count())->toBe(1);
});

it('a plafon a /change-en és a /preview-n sem kerülhető meg azonos verziónál — a más verziós kérés nem szigorodik', function () {
    config(['ventpay.billing.max_seat_quantity' => 4]);

    $catalogue = app(Catalogue::class);
    $other = $catalogue->draftVersion($this->teamPlanId);
    $catalogue->addPrice($other->id, new Currency('HUF', 0), 'month', PricingModel::PerUnit, Money::of(30_000, new Currency('HUF', 0)));
    $catalogue->publish($other->id);

    $token = 'dev.'.base64_encode((string) json_encode([
        'aud' => 'ventpay', 'azp' => 'venttask', 'tenant_id' => $this->alpha->id, 'scope' => 'subscriptions.read subscriptions.write',
    ]));
    $call = fn (string $path, array $body) => test()->withHeaders(['Authorization' => 'Bearer '.$token, 'Idempotency-Key' => (string) Str::uuid()])
        ->postJson("/v1/subscriptions/{$this->subscription->id}/{$path}", $body);

    // Same version: the ceiling applies.
    $call('change', ['plan_version_id' => $this->perSeat, 'reason' => 'quantity_change', 'quantity' => 5])->assertStatus(422);
    $call('preview', ['plan_version_id' => $this->perSeat, 'quantity' => 5])->assertStatus(422);

    // Another version: the old, wider ceiling (100 000) — not tightened.
    $call('preview', ['plan_version_id' => $other->id, 'quantity' => 5])->assertOk();
    $call('change', ['plan_version_id' => $other->id, 'reason' => 'upgrade', 'quantity' => 5])->assertOk();
});
