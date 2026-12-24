<?php

declare(strict_types=1);

use App\Modules\Billing\Domain\Contracts\BillingRun;
use App\Modules\Billing\Domain\Proration\ProrationCalculator;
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
use App\Modules\Subscriptions\Domain\Period;
use App\Modules\Subscriptions\Domain\SubscriptionState;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Tests\Concerns\RefreshesSchema;

uses(RefreshesSchema::class);

/*
 * HUMAN-QUEUE #172 (v1.34.1): proration and invoice must agree.
 * `.claude/rules/money.md`: money-computing code gets a property-based test.
 * Fixed seeds, so a failure reproduces.
 *
 * The billing run puts `amount × phase quantity` on a period's subscription
 * line for every proratable price — flat included (`DatabaseBillingRun`,
 * advance and arrears). The proration of a mid-period change must be the
 * prorated share of exactly those billed amounts: the credit of what the
 * closing document billed for the old phase, the charge of what the next one
 * bills for the new phase. The oracle is the billing run's own document lines
 * run through the calculator — not a second copy of the planner's arithmetic.
 *
 * Legacy flat phases with several seats (written before v1.34.1, which now
 * refuses them on every path) are part of the domain on purpose: they keep
 * their N-fold billing until the owner decides, and their proration must keep
 * matching it.
 */
beforeEach(function () {
    $this->context = app(TenantContext::class);
    $this->catalogue = app(Catalogue::class);
    $this->subscriptions = app(Subscriptions::class);

    $this->tenant = Tenant::create(['slug' => 'alpha', 'name' => 'Alpha Kft.', 'timezone' => 'Europe/Budapest']);
    $this->context->bind($this->tenant->id, Mode::Test);

    $this->planId = $this->catalogue->createPlan('ventstudio', 'pro', 'Pro')->id;
});

afterEach(fn () => Carbon::setTestNow());

function agree_version(string $planId, Currency $currency, PricingModel $model, int $amount): string
{
    $catalogue = app(Catalogue::class);
    $version = $catalogue->draftVersion($planId);
    $catalogue->addPrice($version->id, $currency, 'month', $model, Money::of($amount, $currency));
    $catalogue->publish($version->id);

    return $version->id;
}

/** @return array{list<string>, list<int>} the document's line kinds and amounts, in order */
function agree_lines(string $subscriptionId, string $periodStart): array
{
    $document = DB::table('billing_documents')
        ->where('subscription_id', $subscriptionId)
        ->where('period_start', Carbon::parse($periodStart, 'Europe/Budapest')->utc()->toIso8601String())
        ->first();

    expect($document)->not->toBeNull();

    $lines = DB::table('billing_document_lines')->where('billing_document_id', $document->id)->orderBy('line_number')->get();

    return [
        $lines->map(fn ($line): string => (string) $line->kind)->all(),
        $lines->map(fn ($line): int => (int) $line->amount_minor)->all(),
    ];
}

it('a félidei váltás arányosítása a számlázási futás által ténylegesen kiszámlázott összegek arányos része', function (string $code, int $exponent, int $seed) {
    mt_srand($seed);
    $currency = new Currency($code, $exponent);
    $cases = [];

    Carbon::setTestNow(Carbon::parse('2026-03-01T00:00:00', 'Europe/Budapest'));

    for ($n = 0; $n < 8; $n++) {
        $fromModel = mt_rand(0, 1) === 0 ? PricingModel::Flat : PricingModel::PerUnit;
        $toModel = mt_rand(0, 1) === 0 ? PricingModel::Flat : PricingModel::PerUnit;
        $seats = mt_rand(1, 40);
        // Onto a flat price a change carries one seat: anything else is refused.
        $newSeats = $toModel === PricingModel::Flat ? 1 : mt_rand(1, 40);

        $from = agree_version($this->planId, $currency, $fromModel, mt_rand(1, 3_000_000));
        $to = agree_version($this->planId, $currency, $toModel, mt_rand(1, 3_000_000));

        $customer = untaxed_customer(app(Customers::class)->create("Ügyfél {$n}")->id);
        $subscription = $this->subscriptions->create($customer, $from, $code);
        $this->subscriptions->transition($subscription->id, SubscriptionState::Active, 'fizetve');

        // A flat phase with seats is a legacy row: no writer creates one now.
        DB::table('subscription_phases')->where('subscription_id', $subscription->id)->update(['quantity' => $seats]);
        DB::table('subscription_items')->where('subscription_id', $subscription->id)->update(['quantity' => $seats]);

        $cases[] = [
            'id' => $subscription->id, 'to' => $to, 'seats' => $seats, 'newSeats' => $newSeats,
            'day' => mt_rand(2, 28), 'hour' => mt_rand(0, 23), 'from' => $from,
        ];
    }

    // Changes in time order: the clock only moves forward.
    usort($cases, fn (array $a, array $b): int => [$a['day'], $a['hour']] <=> [$b['day'], $b['hour']]);

    foreach ($cases as $i => $case) {
        $cases[$i]['at'] = Carbon::parse(sprintf('2026-03-%02dT%02d:00:00', $case['day'], $case['hour']), 'Europe/Budapest');
        Carbon::setTestNow($cases[$i]['at']);
        $this->subscriptions->changeNow($case['id'], $case['to'], ChangeReason::Upgrade, $case['newSeats']);
    }

    Carbon::setTestNow(Carbon::parse('2026-04-01T00:05:00', 'Europe/Budapest'));
    app(BillingRun::class)->execute(Carbon::now());
    Carbon::setTestNow(Carbon::parse('2026-05-01T00:05:00', 'Europe/Budapest'));
    app(BillingRun::class)->execute(Carbon::now());

    $calculator = app(ProrationCalculator::class);
    $march = new Period(Carbon::parse('2026-03-01T00:00:00', 'Europe/Budapest'), Carbon::parse('2026-04-01T00:00:00', 'Europe/Budapest'));

    foreach ($cases as $case) {
        [$kinds, $amounts] = agree_lines($case['id'], '2026-03-01T00:00:00');
        [$nextKinds, $nextAmounts] = agree_lines($case['id'], '2026-04-01T00:00:00');

        expect($kinds)->toBe(['subscription', 'proration_credit', 'proration_debit'])
            ->and($nextKinds)->toBe(['subscription']);

        // What the billing run billed for each phase, read off its documents.
        $expected = array_map(
            fn ($line): int => $line->amount->amountMinor,
            $calculator->planChange(
                period: $march,
                changeAt: $case['at'],
                oldAmount: Money::of($amounts[0], $currency),
                newAmount: Money::of($nextAmounts[0], $currency),
                timezone: 'Europe/Budapest',
                oldPlanVersionId: $case['from'],
                newPlanVersionId: $case['to'],
                oldQuantity: $case['seats'],
                newQuantity: $case['newSeats'],
            )->lines,
        );

        expect([$amounts[1], $amounts[2]])->toBe($expected, sprintf(
            '%s: %d seats → %d seats on day %d %02d:00', $code, $case['seats'], $case['newSeats'], $case['day'], $case['hour'],
        ))
            // Never more back than was billed, never more charged than will be.
            ->and(-$amounts[1])->toBeLessThanOrEqual($amounts[0])
            ->and($amounts[2])->toBeLessThanOrEqual($nextAmounts[0]);
    }
})->with([
    'HUF, kitevő 0' => ['HUF', 0, 20261224],
    'EUR, kitevő 2' => ['EUR', 2, 20261225],
]);
