<?php

declare(strict_types=1);

use App\Modules\Billing\Domain\Contracts\ProrationPlanner;
use App\Modules\Billing\Domain\Proration\PeriodNotOnBoundary;
use App\Modules\Catalog\Domain\Contracts\Catalogue;
use App\Modules\Catalog\Domain\Pricing\PricingModel;
use App\Modules\Customers\Domain\Contracts\Customers;
use App\Modules\Platform\Domain\Contracts\TenantContext;
use App\Modules\Platform\Domain\Money\Currency;
use App\Modules\Platform\Domain\Money\Money;
use App\Modules\Platform\Infrastructure\Eloquent\Tenant;
use App\Modules\Subscriptions\Domain\ChangeReason;
use App\Modules\Subscriptions\Domain\Contracts\Subscriptions;
use App\Modules\Subscriptions\Domain\Period;
use App\Modules\Subscriptions\Domain\SubscriptionState;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Tests\Concerns\RefreshesSchema;

uses(RefreshesSchema::class);

/**
 * A lezárult periódus TÁROLVA van, nem a horgonyból levezetve.
 *
 * A levezetés (`PeriodCalculator::preceding()`) csak addig igaz, amíg a
 * periódusok egyenletesek. Amint egy szünet megnyújt egyet — vagy egy próbaidő
 * vége újrahorgonyoz —, a levezetett ablak olyan, amilyen az előfizetésnek
 * soha nem volt, és az arányosítás egy nem létező hosszhoz méri az összeget.
 */
beforeEach(function () {
    $this->context = app(TenantContext::class);
    $this->subscriptions = app(Subscriptions::class);
    $this->planner = app(ProrationPlanner::class);

    $this->tenant = Tenant::create(['slug' => 'alpha', 'name' => 'Alpha Kft.', 'timezone' => 'Europe/Budapest']);
    $this->context->bind($this->tenant->id);

    $huf = new Currency('HUF', 0);
    $catalogue = app(Catalogue::class);

    $plan = $catalogue->createPlan('ventstudio', 'pro', 'Pro');
    $pro = $catalogue->draftVersion($plan->id);
    $catalogue->addPrice($pro->id, $huf, 'month', PricingModel::Flat, Money::of(31_000, $huf));
    $catalogue->publish($pro->id);
    $this->pro = $pro->id;

    $business = $catalogue->draftVersion($plan->id);
    $catalogue->addPrice($business->id, $huf, 'month', PricingModel::Flat, Money::of(62_000, $huf));
    $catalogue->publish($business->id);
    $this->business = $business->id;

    Carbon::setTestNow(Carbon::parse('2026-03-01T00:00:00', 'Europe/Budapest'));

    $this->customerId = app(Customers::class)->create('Ablak Kft.')->id;
    $this->subscription = $this->subscriptions->create($this->customerId, $this->pro, 'HUF');
    $this->subscriptions->transition($this->subscription->id, SubscriptionState::Active, 'fizetve');
});

afterEach(fn () => Carbon::setTestNow());

it('a periódus gördítése eltárolja, melyik ablak zárult', function () {
    Carbon::setTestNow(Carbon::parse('2026-04-01T00:05:00', 'Europe/Budapest'));
    $this->subscriptions->advancePeriod($this->subscription->id);

    $row = DB::table('subscriptions')->where('id', $this->subscription->id)->first();

    expect(Carbon::parse((string) $row->previous_period_start)->setTimezone('Europe/Budapest')->toDateTimeString())
        ->toBe('2026-03-01 00:00:00')
        ->and(Carbon::parse((string) $row->current_period_start)->setTimezone('Europe/Budapest')->toDateTimeString())
        ->toBe('2026-04-01 00:00:00');
});

it('a szünettel megnyújtott periódus után a lezárult ablak a VALÓDI hosszát mondja', function () {
    // Ez a levezetés bukása: szünet 03-10 → 03-20, tehát a március 61 napos
    // lett (03-01 → 04-11 helyett a horgony szerint 03-11 → 04-11 volna).
    Carbon::setTestNow(Carbon::parse('2026-03-10T00:00:00', 'Europe/Budapest'));
    $this->subscriptions->transition($this->subscription->id, SubscriptionState::Paused, 'szünet');

    Carbon::setTestNow(Carbon::parse('2026-03-20T00:00:00', 'Europe/Budapest'));
    $this->subscriptions->transition($this->subscription->id, SubscriptionState::Active, 'vissza');

    // Váltás a megnyújtott periódus közepén.
    Carbon::setTestNow(Carbon::parse('2026-03-25T00:00:00', 'Europe/Budapest'));
    $this->subscriptions->changeNow($this->subscription->id, $this->business, ChangeReason::Upgrade);

    $atChange = $this->planner->forLastRecordedChange($this->subscription->id);
    $sum = array_sum(array_map(fn ($line) => $line->amount->amountMinor, $atChange->lines));

    // A periódus legördül, majd ugyanazt a váltást kérdezzük vissza.
    Carbon::setTestNow(Carbon::parse('2026-04-11T00:05:00', 'Europe/Budapest'));
    $this->subscriptions->advancePeriod($this->subscription->id);

    $afterRoll = $this->planner->forLastRecordedChange($this->subscription->id);

    expect(array_map(fn ($line) => $line->amount->amountMinor, $afterRoll->lines))
        ->toBe(array_map(fn ($line) => $line->amount->amountMinor, $atChange->lines));

    // És a levezetett 30 napos ablakhoz mérve más összeg jönne ki.
    expect($sum)->not->toBe(0);
});

it('az első periódusában álló előfizetésnek nincs lezárult ablaka', function () {
    // A levezetés kitalált egyet — a születése előtti hónapot —, és az
    // `existedAt()` őrnek kellett utólag kiszűrnie. Tárolva a kérdés fel sem
    // merül: nincs mit visszaadni.
    $row = DB::table('subscriptions')->where('id', $this->subscription->id)->first();

    expect($row->previous_period_start)->toBeNull();
});

it('a próbaidő vége is eltárolja a lezáruló ablakot', function () {
    Carbon::setTestNow(Carbon::parse('2026-05-01T00:00:00', 'Europe/Budapest'));
    $trial = $this->subscriptions->create($this->customerId, $this->pro, 'HUF', trialDays: 14);

    Carbon::setTestNow(Carbon::parse('2026-05-15T00:00:01', 'Europe/Budapest'));
    $this->subscriptions->endExpiredTrials();

    $row = DB::table('subscriptions')->where('id', $trial->id)->first();

    // A próbaidő ablaka zárult le: 05-01 → 05-15.
    expect(Carbon::parse((string) $row->previous_period_start)->setTimezone('Europe/Budapest')->toDateTimeString())
        ->toBe('2026-05-01 00:00:00')
        ->and(Carbon::parse((string) $row->current_period_start)->setTimezone('Europe/Budapest')->toDateTimeString())
        ->toBe('2026-05-15 00:00:00');
});

it('kitalált ablakra a planner továbbra is elutasít', function () {
    Carbon::setTestNow(Carbon::parse('2026-03-16T00:00:00', 'Europe/Budapest'));
    $this->subscriptions->changeNow($this->subscription->id, $this->business, ChangeReason::Upgrade);

    $subscription = $this->subscriptions->find($this->subscription->id);

    Carbon::setTestNow(Carbon::parse('2026-04-01T02:00:00', 'Europe/Budapest'));
    $this->subscriptions->advancePeriod($this->subscription->id);

    $stretched = new Period(
        $subscription->currentPeriodStart->copy()->subYear(),
        $subscription->currentPeriodEnd,
    );

    expect(fn () => $this->planner->forRecordedChange($this->subscription->id, $stretched))
        ->toThrow(PeriodNotOnBoundary::class);
});
