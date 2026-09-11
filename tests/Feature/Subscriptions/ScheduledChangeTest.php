<?php

declare(strict_types=1);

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
use Tests\Concerns\RefreshesSchema;

uses(RefreshesSchema::class);

/**
 * Spec 9.3: az ütemezett változás a periódushatáron aktiválódik, és addig
 * visszavonható.
 */
beforeEach(function () {
    $this->context = app(TenantContext::class);
    $this->catalogue = app(Catalogue::class);
    $this->subscriptions = app(Subscriptions::class);

    $this->tenant = Tenant::create(['slug' => 'alpha', 'name' => 'Alpha Kft.', 'timezone' => 'Europe/Budapest']);
    $this->context->bind($this->tenant->id);

    $huf = new Currency('HUF', 0);
    $plan = $this->catalogue->createPlan('ventstudio', 'pro', 'Pro');

    $first = $this->catalogue->draftVersion($plan->id);
    $this->catalogue->addPrice($first->id, $huf, 'month', PricingModel::Flat, Money::of(11_900, $huf));
    $this->catalogue->publish($first->id);

    $second = $this->catalogue->draftVersion($plan->id);
    $this->catalogue->addPrice($second->id, $huf, 'month', PricingModel::Flat, Money::of(14_900, $huf));
    $this->catalogue->publish($second->id);

    $this->oldVersion = $first->id;
    $this->newVersion = $second->id;

    $customerId = app(Customers::class)->create('Kovács Bt.')->id;

    Carbon::setTestNow(Carbon::parse('2026-03-01T10:00:00Z'));

    $this->subscription = $this->subscriptions->create($customerId, $first->id, 'HUF');
    $this->subscriptions->transition($this->subscription->id, SubscriptionState::Active, 'fizetve');
});

afterEach(fn () => Carbon::setTestNow());

it('az ütemezett változás a periódushatárig nem hat', function () {
    $this->subscriptions->scheduleChange($this->subscription->id, $this->newVersion);

    expect($this->subscriptions->applyDueSchedules())->toBe(0)
        ->and($this->subscriptions->find($this->subscription->id)->planVersionId)->toBe($this->oldVersion);
});

it('a periódushatáron aktiválódik', function () {
    $this->subscriptions->scheduleChange($this->subscription->id, $this->newVersion);

    Carbon::setTestNow(Carbon::parse('2026-04-01T10:00:01Z'));

    expect($this->subscriptions->applyDueSchedules())->toBe(1)
        ->and($this->subscriptions->find($this->subscription->id)->planVersionId)->toBe($this->newVersion);
});

it('a végrehajtás fázist zár és fázist nyit', function () {
    // A fázisok adják meg, melyik verzió melyik időszakban volt érvényes — a
    // számlázási futás és minden utólagos kérdés ezt olvassa.
    $this->subscriptions->scheduleChange($this->subscription->id, $this->newVersion);

    Carbon::setTestNow(Carbon::parse('2026-04-01T10:00:01Z'));
    $this->subscriptions->applyDueSchedules();

    $phases = DB::table('subscription_phases')
        ->where('subscription_id', $this->subscription->id)
        ->orderBy('started_at')
        ->get();

    expect($phases)->toHaveCount(2)
        ->and($phases[0]->plan_version_id)->toBe($this->oldVersion)
        ->and($phases[0]->ended_at)->not->toBeNull()
        ->and($phases[1]->plan_version_id)->toBe($this->newVersion)
        ->and($phases[1]->ended_at)->toBeNull();
});

it('a végrehajtásig visszavonható', function () {
    $scheduleId = $this->subscriptions->scheduleChange($this->subscription->id, $this->newVersion);

    $this->subscriptions->revokeSchedule($scheduleId);

    Carbon::setTestNow(Carbon::parse('2026-04-01T10:00:01Z'));

    expect($this->subscriptions->applyDueSchedules())->toBe(0)
        ->and($this->subscriptions->find($this->subscription->id)->planVersionId)->toBe($this->oldVersion);
});

it('a végrehajtott változást nem lehet visszavonni', function () {
    $scheduleId = $this->subscriptions->scheduleChange($this->subscription->id, $this->newVersion);

    Carbon::setTestNow(Carbon::parse('2026-04-01T10:00:01Z'));
    $this->subscriptions->applyDueSchedules();

    expect(fn () => $this->subscriptions->revokeSchedule($scheduleId))
        ->toThrow(InvalidArgumentException::class);
});

it('egy előfizetésen egyszerre egy függő változás lehet', function () {
    // Kettő versenyezne a periódushatáron, és amelyik másodszor fut le, az
    // döntené el az árat.
    $this->subscriptions->scheduleChange($this->subscription->id, $this->newVersion);

    expect(fn () => $this->subscriptions->scheduleChange($this->subscription->id, $this->oldVersion))
        ->toThrow(QueryException::class);
});

it('a visszavont után újat lehet ütemezni', function () {
    $scheduleId = $this->subscriptions->scheduleChange($this->subscription->id, $this->newVersion);
    $this->subscriptions->revokeSchedule($scheduleId);

    expect($this->subscriptions->scheduleChange($this->subscription->id, $this->newVersion))->not->toBeEmpty();
});

it('a végrehajtás eseményt tesz az outboxra', function () {
    $this->subscriptions->scheduleChange($this->subscription->id, $this->newVersion);

    Carbon::setTestNow(Carbon::parse('2026-04-01T10:00:01Z'));
    $this->subscriptions->applyDueSchedules();

    $event = DB::table('outbox_events')->where('name', 'subscription.changed')->latest('created_at')->first();

    expect(json_decode((string) $event->payload, true)['plan_version_id'])->toBe($this->newVersion);
});

it('kiadatlan verzióra nem lehet váltást ütemezni', function () {
    $draft = $this->catalogue->draftVersion(
        (string) DB::table('plan_versions')->where('id', $this->oldVersion)->value('plan_id')
    );

    // A piszkozat ára még változhat; egy rá ütemezett váltás azt jelentené,
    // hogy az ügyfél olyasmiben állapodott meg, ami még nem áll.
    expect(fn () => $this->subscriptions->scheduleChange($this->subscription->id, $draft->id))
        ->toThrow(InvalidArgumentException::class);
});
