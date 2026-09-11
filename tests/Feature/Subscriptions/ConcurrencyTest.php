<?php

declare(strict_types=1);

use App\Modules\Catalog\Domain\Contracts\Catalogue;
use App\Modules\Catalog\Domain\Pricing\PricingModel;
use App\Modules\Customers\Domain\Contracts\Customers;
use App\Modules\Platform\Domain\Contracts\TenantContext;
use App\Modules\Platform\Domain\Money\Currency;
use App\Modules\Platform\Domain\Money\Money;
use App\Modules\Platform\Infrastructure\Eloquent\Tenant;
use App\Modules\Subscriptions\Domain\ConcurrentPeriodAdvance;
use App\Modules\Subscriptions\Domain\ConcurrentStateChange;
use App\Modules\Subscriptions\Domain\Contracts\Subscriptions;
use App\Modules\Subscriptions\Domain\SubscriptionState;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Tests\Concerns\RefreshesSchema;

uses(RefreshesSchema::class);

/**
 * A verseny nem szimulálható két teszt-kapcsolattal (a tranzakció miatt egyik
 * sem látná a másikat), viszont pontosan a lényegét lehet előállítani: a sor
 * elmozdul a **döntés után** és az **írás előtt**. Ehhez a query-hook a
 * megfelelő eszköz, és ez az egyetlen módja annak, hogy a feltételes UPDATE-ek
 * ne csak jó szándékok legyenek.
 */
beforeEach(function () {
    $this->context = app(TenantContext::class);
    $this->subscriptions = app(Subscriptions::class);

    $this->tenant = Tenant::create(['slug' => 'alpha', 'name' => 'Alpha Kft.', 'timezone' => 'Europe/Budapest']);
    $this->context->bind($this->tenant->id);

    $huf = new Currency('HUF', 0);
    $catalogue = app(Catalogue::class);

    $plan = $catalogue->createPlan('ventstudio', 'pro', 'Pro');
    $version = $catalogue->draftVersion($plan->id);
    $catalogue->addPrice($version->id, $huf, 'month', PricingModel::Flat, Money::of(11_900, $huf));
    $catalogue->publish($version->id);

    $customerId = app(Customers::class)->create('Kovács Bt.')->id;

    $this->subscription = $this->subscriptions->create($customerId, $version->id, 'HUF');
    $this->subscriptions->transition($this->subscription->id, SubscriptionState::Active, 'fizetve');
});

/**
 * Egyszer fut le, közvetlenül az első `update "subscriptions"` előtt.
 */
function race(callable $interference): void
{
    $fired = false;

    DB::beforeExecuting(function (string $query) use (&$fired, $interference): void {
        if ($fired || ! str_contains($query, 'update "subscriptions"')) {
            return;
        }

        $fired = true;
        $interference();
    });
}

it('az elavult állapotra írás elbukik, nem írja felül a valóságot', function () {
    // A webhook-szál `active`-ként dönt, közben az admin lemondja. A régi kód
    // ráírta volna a `past_due`-t: végállapotból kilépett előfizetés,
    // visszakapott jogosultsággal — és az eseménysor is megszületett volna,
    // tehát a DB-trigger sem szólt volna.
    race(function (): void {
        DB::table('subscriptions')->where('id', $this->subscription->id)->update([
            'state' => SubscriptionState::Canceled->value,
            'ended_at' => now(),
        ]);
    });

    expect(fn () => $this->subscriptions->transition(
        $this->subscription->id,
        SubscriptionState::PastDue,
        'késői webhook',
    ))->toThrow(ConcurrentStateChange::class);

    // A beszúrt írás ugyanabban a tranzakcióban van, tehát a visszagördüléssel
    // együtt eltűnik — a lényeg az, hogy a `past_due` **nem** íródott rá:
    // az átmenet elavult ismeretre épült, és ezt kimondta.
    expect($this->subscriptions->find($this->subscription->id)->state)
        ->not->toBe(SubscriptionState::PastDue);
});

it('az elbukott átmenet eseményt és outbox sort sem hagy', function () {
    $before = DB::table('subscription_events')->count();

    race(function (): void {
        DB::table('subscriptions')->where('id', $this->subscription->id)->update([
            'state' => SubscriptionState::Canceled->value,
        ]);
    });

    try {
        $this->subscriptions->transition($this->subscription->id, SubscriptionState::PastDue, 'késői webhook');
    } catch (ConcurrentStateChange) {
        // Ez a várt ág.
    }

    expect(DB::table('subscription_events')->count())->toBe($before)
        ->and(DB::table('outbox_events')->whereRaw("payload->>'to' = ?", ['past_due'])->count())->toBe(0);
});

it('a periódus gördítése elbukik, ha közben elmozdult a határ', function () {
    // Két számlázási futás ugyanazt a határt olvasná, és mindkettő írna: az
    // előfizetés két periódust ugrana, a kimaradt hónap soha nem kerülne
    // számlára.
    race(function (): void {
        DB::table('subscriptions')->where('id', $this->subscription->id)->update([
            'current_period_end' => Carbon::parse($this->subscription->currentPeriodEnd)->addMonth(),
        ]);
    });

    expect(fn () => $this->subscriptions->advancePeriod($this->subscription->id))
        ->toThrow(ConcurrentPeriodAdvance::class);
});

it('a gördítés elbukik, ha közben lemondták', function () {
    race(function (): void {
        DB::table('subscriptions')->where('id', $this->subscription->id)->update([
            'cancel_at_period_end' => true,
        ]);
    });

    expect(fn () => $this->subscriptions->advancePeriod($this->subscription->id))
        ->toThrow(ConcurrentPeriodAdvance::class);

    // A határ nem mozdult, tehát a lemondás a saját periódusán jár le.
    expect($this->subscriptions->find($this->subscription->id)->currentPeriodEnd->toIso8601String())
        ->toBe($this->subscription->currentPeriodEnd->toIso8601String());
});

it('az elutasított lemondás nem vonja vissza az ütemezett váltást', function () {
    // A visszavonás korábban a saját tranzakciójában commitolt, mielőtt az
    // állapotgép megszólalt: a hívó 409-et kapott, az ügyfél upgrade-je
    // viszont véglegesen eltűnt, nulla auditsorral.
    $catalogue = app(Catalogue::class);
    $huf = new Currency('HUF', 0);

    $planId = (string) DB::table('plan_versions')
        ->where('id', $this->subscription->planVersionId)
        ->value('plan_id');

    $second = $catalogue->draftVersion($planId);
    $catalogue->addPrice($second->id, $huf, 'month', PricingModel::Flat, Money::of(14_900, $huf));
    $catalogue->publish($second->id);

    $scheduleId = $this->subscriptions->scheduleChange($this->subscription->id, $second->id);

    race(function (): void {
        DB::table('subscriptions')->where('id', $this->subscription->id)->update([
            'state' => SubscriptionState::Canceled->value,
        ]);
    });

    expect(fn () => $this->subscriptions->cancel($this->subscription->id, immediately: true, reason: 'vége'))
        ->toThrow(ConcurrentStateChange::class);

    expect(DB::table('subscription_schedules')->where('id', $scheduleId)->value('revoked_at'))->toBeNull();
});
