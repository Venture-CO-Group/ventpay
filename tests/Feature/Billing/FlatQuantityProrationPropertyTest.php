<?php

declare(strict_types=1);

use App\Modules\Billing\Domain\Contracts\ProrationPlanner;
use App\Modules\Catalog\Domain\Contracts\Catalogue;
use App\Modules\Catalog\Domain\Pricing\PriceCalculator;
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

/*
 * HUMAN-QUEUE #172, the planner's own guard (v1.34.1). `.claude/rules/money.md`:
 * money-computing code gets a property-based test. Fixed seed, so a failure
 * reproduces.
 *
 * The refusal on `/change` keeps new flat phases at one seat, but a phase
 * written before it — or by any path that never asked — may still say five.
 * The billing run (`PriceCalculator`) bills a flat price once whatever the
 * quantity, so the proration must price a phase exactly as the billing run
 * does: the properties below are stated against that, not against a second
 * implementation of the split.
 */
beforeEach(function () {
    $this->context = app(TenantContext::class);
    $this->catalogue = app(Catalogue::class);
    $this->subscriptions = app(Subscriptions::class);
    $this->planner = app(ProrationPlanner::class);
    $this->customers = app(Customers::class);

    $tenant = Tenant::create(['slug' => 'alpha', 'name' => 'Alpha Kft.', 'timezone' => 'Europe/Budapest']);
    $this->context->bind($tenant->id, Mode::Test);

    $this->huf = new Currency('HUF', 0);
    $this->planId = $this->catalogue->createPlan('ventstudio', 'pro', 'Pro')->id;
});

afterEach(fn () => Carbon::setTestNow());

function prop_version(string $planId, PricingModel $model, int $amount): string
{
    $catalogue = app(Catalogue::class);
    $huf = new Currency('HUF', 0);
    $version = $catalogue->draftVersion($planId);
    $catalogue->addPrice($version->id, $huf, 'month', $model, Money::of($amount, $huf));
    $catalogue->publish($version->id);

    return $version->id;
}

/**
 * A subscription on `$versionId` since 1 March whose live phase and item say
 * `$seats` — written the way a pre-v1.34.1 change could leave it.
 */
function prop_subscription(string $versionId, int $seats, int $n): string
{
    Carbon::setTestNow(Carbon::parse('2026-03-01T00:00:00', 'Europe/Budapest'));

    $subscription = app(Subscriptions::class)->create(app(Customers::class)->create("Ügyfél {$n}")->id, $versionId, 'HUF');
    app(Subscriptions::class)->transition($subscription->id, SubscriptionState::Active, 'fizetve');

    DB::table('subscription_phases')->where('subscription_id', $subscription->id)->update(['quantity' => $seats]);
    DB::table('subscription_items')->where('subscription_id', $subscription->id)->update(['quantity' => $seats]);

    return $subscription->id;
}

/** @return list<int> */
function prop_amounts(iterable $lines): array
{
    $out = [];

    foreach ($lines as $line) {
        $out[] = $line->amount->amountMinor;
    }

    return $out;
}

it('flat áron a fázis darabszáma nem szorozza az arányosítást — a számlázási futás is egyszer számlázza', function () {
    mt_srand(20261224);

    for ($n = 0; $n < 25; $n++) {
        $old = mt_rand(1, 500_000);
        $new = mt_rand(1, 500_000);
        $seats = mt_rand(2, 50);
        $day = mt_rand(2, 28);

        $from = prop_version($this->planId, PricingModel::Flat, $old);
        $to = prop_version($this->planId, PricingModel::Flat, $new);

        $legacy = prop_subscription($from, $seats, $n);
        $single = prop_subscription($from, 1, $n + 1000);

        Carbon::setTestNow(Carbon::parse(sprintf('2026-03-%02dT00:00:00', $day), 'Europe/Budapest'));

        $legacyPreview = prop_amounts($this->planner->preview($legacy, $to, 1)->lines);
        $singlePreview = prop_amounts($this->planner->preview($single, $to, 1)->lines);

        // Independent of the stored seats: the one-seat answer, to the forint.
        expect($legacyPreview)->toBe($singlePreview, "seed case {$n}: {$old} → {$new}, {$seats} seats, day {$day}")
            // Never more back than the period's flat fee, which is all the
            // billing run ever charged for it.
            ->and(-$legacyPreview[0])->toBeLessThanOrEqual(
                (new PriceCalculator)->total(
                    $this->catalogue->priceFor($from, 'HUF', 'month')->definition,
                    $seats,
                )->amountMinor,
            )
            ->and($legacyPreview[1])->toBeLessThanOrEqual($new);

        // The billing run's read of the recorded change says the same.
        $this->subscriptions->changeNow($legacy, $to, ChangeReason::Downgrade, 1);

        expect(prop_amounts($this->planner->forRecordedChange($legacy)->lines))->toBe($legacyPreview);
    }
});

it('férőhelyes áron viszont a darabszám szoroz — a szétosztás előtt, egy kerekítéssel', function () {
    mt_srand(20261225);

    for ($n = 0; $n < 25; $n++) {
        $old = mt_rand(1, 200_000);
        $new = mt_rand(1, 200_000);
        $seats = mt_rand(2, 50);
        $day = mt_rand(2, 28);

        $from = prop_version($this->planId, PricingModel::PerUnit, $old);
        $to = prop_version($this->planId, PricingModel::PerUnit, $new);

        $many = prop_subscription($from, $seats, $n);
        $one = prop_subscription($from, 1, $n + 1000);

        Carbon::setTestNow(Carbon::parse(sprintf('2026-03-%02dT00:00:00', $day), 'Europe/Budapest'));

        [$manyCredit, $manyDebit] = prop_amounts($this->planner->preview($many, $to)->lines);
        [$oneCredit, $oneDebit] = prop_amounts($this->planner->preview($one, $to)->lines);

        // One rounding of the whole, not `seats` roundings of a seat: the two
        // differ by at most half a forint per seat.
        expect(abs($manyCredit - $seats * $oneCredit) * 2)->toBeLessThanOrEqual($seats)
            ->and(abs($manyDebit - $seats * $oneDebit) * 2)->toBeLessThanOrEqual($seats)
            ->and(-$manyCredit)->toBeLessThanOrEqual($old * $seats)
            ->and($manyDebit)->toBeLessThanOrEqual($new * $seats);
    }
});
