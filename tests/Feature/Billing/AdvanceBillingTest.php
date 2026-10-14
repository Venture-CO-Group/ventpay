<?php

declare(strict_types=1);

use App\Modules\Billing\Domain\Contracts\BillingRun;
use App\Modules\Catalog\Domain\Contracts\Catalogue;
use App\Modules\Catalog\Domain\Pricing\PriceDefinition;
use App\Modules\Catalog\Domain\Pricing\PricingModel;
use App\Modules\Customers\Domain\Contracts\Customers;
use App\Modules\Metering\Domain\Contracts\UsageRecords;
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
use Illuminate\Support\Facades\Log;
use Tests\Concerns\RefreshesSchema;

uses(RefreshesSchema::class);

/**
 * Előre fizetés (tulajdonosi döntés, 2026-10-13, HUMAN-QUEUE #119 (a)): a
 * periódus díja a periódus ELEJÉN számlázódik, nem a végén. A periódus vége
 * csak görget; a közben történt csomagváltás arányosítása a KÖVETKEZŐ
 * periódus bizonylatára kerül, pontosan egyszer.
 */
beforeEach(function () {
    config(['ventpay.billing.timing' => 'advance']);

    $this->context = app(TenantContext::class);
    $this->catalogue = app(Catalogue::class);
    $this->subscriptions = app(Subscriptions::class);
    $this->run = app(BillingRun::class);

    $this->tenant = Tenant::create(['slug' => 'alpha', 'name' => 'Alpha Kft.', 'timezone' => 'Europe/Budapest']);
    $this->context->bind($this->tenant->id, Mode::Test);

    [$this->pro, $this->business] = advance_plans();

    Carbon::setTestNow(Carbon::parse('2026-03-01T00:00:00', 'Europe/Budapest'));

    $this->customerId = untaxed_customer(app(Customers::class)->create('Kovács Bt.')->id);
    $this->subscription = $this->subscriptions->create($this->customerId, $this->pro, 'HUF');
    $this->subscriptions->transition($this->subscription->id, SubscriptionState::Active, 'fizetve');
});

afterEach(fn () => Carbon::setTestNow());

/**
 * @return array{0: string, 1: string} Pro (31 000) and Business (62 000) HUF monthly
 */
function advance_plans(): array
{
    $catalogue = app(Catalogue::class);
    $huf = new Currency('HUF', 0);

    $plan = $catalogue->createPlan('ventstudio', 'pro', 'Pro');

    $pro = $catalogue->draftVersion($plan->id);
    $catalogue->addPrice($pro->id, $huf, 'month', PricingModel::Flat, Money::of(31_000, $huf));
    $catalogue->publish($pro->id);

    $business = $catalogue->draftVersion($plan->id);
    $catalogue->addPrice($business->id, $huf, 'month', PricingModel::Flat, Money::of(62_000, $huf));
    $catalogue->publish($business->id);

    return [$pro->id, $business->id];
}

function advance_sweep(string $moment): int
{
    Carbon::setTestNow(Carbon::parse($moment, 'Europe/Budapest'));

    return app(BillingRun::class)->execute(Carbon::now());
}

/**
 * @return list<object>
 */
function advance_documents(string $subscriptionId): array
{
    return DB::table('billing_documents')
        ->where('subscription_id', $subscriptionId)
        ->orderBy('period_start')
        ->get()
        ->all();
}

/**
 * @return list<array{0: string, 1: int}>
 */
function advance_lines(string $documentId): array
{
    return DB::table('billing_document_lines')
        ->where('billing_document_id', $documentId)
        ->orderBy('line_number')
        ->get()
        ->map(fn (object $line): array => [$line->kind, (int) $line->amount_minor])
        ->all();
}

it('a futó periódus díját a periódus ELEJÉN számlázza, a teljes periódusra', function () {
    expect(advance_sweep('2026-03-01T00:05:00'))->toBe(1);

    $documents = advance_documents($this->subscription->id);

    expect($documents)->toHaveCount(1)
        ->and((int) $documents[0]->total_minor)->toBe(31_000)
        ->and(Carbon::parse((string) $documents[0]->period_start)->equalTo(Carbon::parse('2026-03-01T00:00:00', 'Europe/Budapest')))->toBeTrue()
        ->and(Carbon::parse((string) $documents[0]->period_end)->equalTo(Carbon::parse('2026-04-01T00:00:00', 'Europe/Budapest')))->toBeTrue()
        ->and(advance_lines((string) $documents[0]->id))->toBe([['subscription', 31_000]]);

    // A díj adópontja a periódus eleje — ugyanaz, mint utólagos számlázásnál.
    $line = DB::table('billing_document_lines')->where('billing_document_id', $documents[0]->id)->first();
    expect(Carbon::parse((string) $line->tax_point_at)->equalTo(Carbon::parse('2026-03-01T00:00:00', 'Europe/Budapest')))->toBeTrue();
});

it('ugyanarra a periódusra újra futva nem számláz még egyszer', function () {
    expect(advance_sweep('2026-03-01T00:05:00'))->toBe(1)
        ->and(advance_sweep('2026-03-01T01:05:00'))->toBe(0)
        ->and(advance_sweep('2026-03-20T10:05:00'))->toBe(0);

    expect(advance_documents($this->subscription->id))->toHaveCount(1);
});

it('a periódus végén görget, és a következő periódust rögtön előre számlázza', function () {
    advance_sweep('2026-03-01T00:05:00');

    expect(advance_sweep('2026-04-01T00:05:00'))->toBe(1);

    $documents = advance_documents($this->subscription->id);
    $subscription = $this->subscriptions->find($this->subscription->id);

    expect($documents)->toHaveCount(2)
        ->and(Carbon::parse((string) $documents[1]->period_start)->equalTo(Carbon::parse('2026-04-01T00:00:00', 'Europe/Budapest')))->toBeTrue()
        ->and((int) $documents[1]->total_minor)->toBe(31_000)
        ->and($subscription->currentPeriodStart->equalTo(Carbon::parse('2026-04-01T00:00:00', 'Europe/Budapest')))->toBeTrue();
});

it('a félidei váltás arányosítása a KÖVETKEZŐ bizonylatra kerül, pontosan egyszer', function () {
    advance_sweep('2026-03-01T00:05:00');

    // Március 16-án Businessre vált: −16 000 jóváírás, +32 000 terhelés —
    // ugyanaz, amit az utólagos futás a márciusi bizonylatra tenne.
    Carbon::setTestNow(Carbon::parse('2026-03-16T00:00:00', 'Europe/Budapest'));
    $this->subscriptions->changeNow($this->subscription->id, $this->business, ChangeReason::CustomerRequest);

    advance_sweep('2026-03-16T01:05:00');
    advance_sweep('2026-04-01T00:05:00');
    advance_sweep('2026-05-01T00:05:00');

    $documents = advance_documents($this->subscription->id);

    expect($documents)->toHaveCount(3)
        ->and(advance_lines((string) $documents[0]->id))->toBe([['subscription', 31_000]])
        ->and(advance_lines((string) $documents[1]->id))->toBe([
            ['subscription', 62_000],
            ['proration_credit', -16_000],
            ['proration_debit', 32_000],
        ])
        ->and((int) $documents[1]->total_minor)->toBe(78_000)
        ->and(advance_lines((string) $documents[2]->id))->toBe([['subscription', 62_000]]);
});

it('a periódus közben azonnal lemondó nem kap második bizonylatot és visszatérítést sem', function () {
    // A periódus előre ki van fizetve; az azonnali lemondás nem számláz újra,
    // és nem is ír jóvá — a visszatérítés emberi döntés (ÁSZF).
    advance_sweep('2026-03-01T00:05:00');

    Carbon::setTestNow(Carbon::parse('2026-03-10T00:00:00', 'Europe/Budapest'));
    $this->subscriptions->cancel($this->subscription->id, immediately: true, reason: 'a vevő felmondott');

    expect(advance_sweep('2026-03-10T01:05:00'))->toBe(0)
        ->and(advance_sweep('2026-04-01T00:05:00'))->toBe(0);

    $subscription = $this->subscriptions->find($this->subscription->id);

    expect(advance_documents($this->subscription->id))->toHaveCount(1)
        ->and($subscription->billedThrough?->equalTo(Carbon::parse('2026-03-10T00:00:00', 'Europe/Budapest')))->toBeTrue();
});

it('a periódus végén lemondó utolsó periódusát nem számlázza kétszer, és nem görget tovább', function () {
    advance_sweep('2026-03-01T00:05:00');

    Carbon::setTestNow(Carbon::parse('2026-03-20T00:00:00', 'Europe/Budapest'));
    $this->subscriptions->cancel($this->subscription->id, immediately: false, reason: 'a vevő felmondott');

    expect(advance_sweep('2026-04-01T00:05:00'))->toBe(0);
    $this->subscriptions->endDueCancellations();
    expect(advance_sweep('2026-04-01T01:05:00'))->toBe(0);

    expect(advance_documents($this->subscription->id))->toHaveCount(1);
});

it('az utolsó periódus ki nem számlázható arányosítását hangosan jelzi, nem nyeli el', function () {
    // Váltás, majd lemondás a periódus végére: nincs következő bizonylat,
    // amire az arányosítás kerülhetne. Kézi helyesbítés kell — a log mondja.
    advance_sweep('2026-03-01T00:05:00');

    Carbon::setTestNow(Carbon::parse('2026-03-16T00:00:00', 'Europe/Budapest'));
    $this->subscriptions->changeNow($this->subscription->id, $this->business, ChangeReason::CustomerRequest);
    $this->subscriptions->cancel($this->subscription->id, immediately: false, reason: 'a vevő felmondott');

    Log::spy();

    advance_sweep('2026-04-01T00:05:00');

    Log::shouldHaveReceived('warning')
        ->withArgs(fn (string $message, array $context = []): bool => str_contains($message, 'proration')
            && ($context['subscription_id'] ?? null) === $this->subscription->id)
        ->once();

    expect(advance_documents($this->subscription->id))->toHaveCount(1);
});

it('a késedelmes előfizetés következő periódusát nem számlázza, és nem görgeti', function () {
    advance_sweep('2026-03-01T00:05:00');

    $this->subscriptions->transition($this->subscription->id, SubscriptionState::PastDue, 'a terhelés elbukott');

    expect(advance_sweep('2026-04-01T00:05:00'))->toBe(0);

    $subscription = $this->subscriptions->find($this->subscription->id);

    expect(advance_documents($this->subscription->id))->toHaveCount(1)
        ->and($subscription->currentPeriodStart->equalTo(Carbon::parse('2026-03-01T00:00:00', 'Europe/Budapest')))->toBeTrue();
});

it('próbaidő alatt és fizetés előtt nem számláz előre', function () {
    $trial = $this->subscriptions->create($this->customerId, $this->pro, 'HUF', trialDays: 14);
    $incomplete = $this->subscriptions->create($this->customerId, $this->pro, 'HUF');

    advance_sweep('2026-03-05T00:05:00');

    expect(advance_documents($trial->id))->toHaveCount(0)
        ->and(advance_documents($incomplete->id))->toHaveCount(0);
});

it('a mért díj utólagos marad: a periódus elején nincs bizonylat, a végén a mért mennyiség', function () {
    $huf = new Currency('HUF', 0);
    $plan = $this->catalogue->createPlan('ventstudio', 'api', 'API');
    $version = $this->catalogue->draftVersion($plan->id);
    $this->catalogue->addPrice($version->id, $huf, 'month', PricingModel::Metered, definition: PriceDefinition::metered(Money::of(5, $huf), 'api_calls'));
    $this->catalogue->publish($version->id);
    app(UsageRecords::class)->defineMeter('api_calls', unit: 'hívás');

    $metered = $this->subscriptions->create($this->customerId, $version->id, 'HUF');
    $this->subscriptions->transition($metered->id, SubscriptionState::Active, 'fizetve');

    advance_sweep('2026-03-01T00:05:00');
    advance_sweep('2026-03-01T01:05:00');

    expect(advance_documents($metered->id))->toHaveCount(0);

    app(UsageRecords::class)->record($metered->id, 'api_calls', 2_000, Carbon::parse('2026-03-10T12:00:00', 'Europe/Budapest'), 'batch-1');

    advance_sweep('2026-04-01T00:05:00');

    $documents = advance_documents($metered->id);

    expect($documents)->toHaveCount(1)
        ->and(advance_lines((string) $documents[0]->id))->toBe([['usage', 10_000]]);
});

it('utólagos módban (alapértelmezés) a periódus elején nem számláz', function () {
    config(['ventpay.billing.timing' => 'arrears']);

    expect(advance_sweep('2026-03-01T00:05:00'))->toBe(0)
        ->and(advance_documents($this->subscription->id))->toHaveCount(0);
});

it('előre és utólag ugyanannyit számláz két periódusra, bármely napi váltással (property)', function () {
    // Tulajdonság: a számlázás IDŐZÍTÉSE nem változtat az összegen. Ugyanaz a
    // történet — márciusi váltás egy véletlen napon, bármelyik irányba —
    // március + április összesen ugyanannyi előre és utólag.
    $customers = app(Customers::class);

    for ($i = 0; $i < 12; $i++) {
        $day = random_int(2, 31);
        $upgrade = random_int(0, 1) === 1;
        $totals = [];

        foreach (['advance', 'arrears'] as $timing) {
            config(['ventpay.billing.timing' => $timing]);

            $tenant = Tenant::create(['slug' => "p{$i}{$timing}", 'name' => 'Prop Kft.', 'timezone' => 'Europe/Budapest']);
            $this->context->bind($tenant->id, Mode::Test);
            [$pro, $business] = advance_plans();

            Carbon::setTestNow(Carbon::parse('2026-03-01T00:00:00', 'Europe/Budapest'));
            $customer = untaxed_customer($customers->create('Prop Bt.')->id);
            $subscription = $this->subscriptions->create($customer, $upgrade ? $pro : $business, 'HUF');
            $this->subscriptions->transition($subscription->id, SubscriptionState::Active, 'fizetve');

            advance_sweep('2026-03-01T00:05:00');

            Carbon::setTestNow(Carbon::parse(sprintf('2026-03-%02dT09:00:00', $day), 'Europe/Budapest'));
            $this->subscriptions->changeNow($subscription->id, $upgrade ? $business : $pro, ChangeReason::CustomerRequest);

            advance_sweep('2026-04-01T00:05:00');
            advance_sweep('2026-05-01T00:05:00');

            $totals[$timing] = (int) DB::table('billing_documents')
                ->where('subscription_id', $subscription->id)
                ->where('period_start', '<', Carbon::parse('2026-05-01T00:00:00', 'Europe/Budapest')->utc())
                ->sum('total_minor');
        }

        expect($totals['advance'])->toBe($totals['arrears'], "day {$day}, ".($upgrade ? 'upgrade' : 'downgrade'));
    }
});

it('a periódushatárra ütemezett váltást megvárja: az új periódus az ÚJ csomag árán számlázódik', function () {
    // Review B1: a hourly pass that bills before the sweep applies the
    // schedule priced April at the plan the customer was leaving, and nothing
    // ever corrected it — a change AT the period's start prorates to nothing.
    advance_sweep('2026-03-01T00:05:00');

    Carbon::setTestNow(Carbon::parse('2026-03-10T00:00:00', 'Europe/Budapest'));
    $this->subscriptions->scheduleChange($this->subscription->id, $this->business);

    expect(advance_sweep('2026-04-01T00:05:00'))->toBe(0)
        ->and(advance_documents($this->subscription->id))->toHaveCount(1);

    $this->subscriptions->applyDueSchedules();

    expect(advance_sweep('2026-04-01T01:05:00'))->toBe(1);

    $documents = advance_documents($this->subscription->id);

    expect($documents)->toHaveCount(2)
        ->and(advance_lines((string) $documents[1]->id))->toBe([['subscription', 62_000]]);
});

it('előre fizetésről utólagosra váltva a váltás előtti periódus arányosítása nem vész el', function () {
    advance_sweep('2026-03-01T00:05:00');

    Carbon::setTestNow(Carbon::parse('2026-03-16T00:00:00', 'Europe/Budapest'));
    $this->subscriptions->changeNow($this->subscription->id, $this->business, ChangeReason::CustomerRequest);

    config(['ventpay.billing.timing' => 'arrears']);

    advance_sweep('2026-04-01T00:05:00');
    advance_sweep('2026-05-01T00:05:00');

    $documents = advance_documents($this->subscription->id);

    expect($documents)->toHaveCount(2)
        ->and(advance_lines((string) $documents[1]->id))->toBe([
            ['subscription', 62_000],
            ['proration_credit', -16_000],
            ['proration_debit', 32_000],
        ]);
});

it('utólagosról előre fizetésre váltva sem számláz semmit kétszer', function () {
    config(['ventpay.billing.timing' => 'arrears']);

    Carbon::setTestNow(Carbon::parse('2026-03-16T00:00:00', 'Europe/Budapest'));
    $this->subscriptions->changeNow($this->subscription->id, $this->business, ChangeReason::CustomerRequest);

    advance_sweep('2026-04-01T00:05:00');

    config(['ventpay.billing.timing' => 'advance']);

    advance_sweep('2026-04-01T01:05:00');
    advance_sweep('2026-05-01T00:05:00');

    $documents = advance_documents($this->subscription->id);

    // Március utólag, a saját arányosításával; április és május előre, csak díj.
    expect($documents)->toHaveCount(3)
        ->and((int) $documents[0]->total_minor)->toBe(47_000)
        ->and(advance_lines((string) $documents[1]->id))->toBe([['subscription', 62_000]])
        ->and(advance_lines((string) $documents[2]->id))->toBe([['subscription', 62_000]]);
});

it('a periódus végére szóló lemondás visszavonása után a következő periódus rendben előre számlázódik', function () {
    advance_sweep('2026-03-01T00:05:00');

    Carbon::setTestNow(Carbon::parse('2026-03-20T00:00:00', 'Europe/Budapest'));
    $this->subscriptions->cancel($this->subscription->id, immediately: false, reason: 'a vevő felmondott');

    Carbon::setTestNow(Carbon::parse('2026-03-25T00:00:00', 'Europe/Budapest'));
    $this->subscriptions->resume($this->subscription->id, 'a vevő meggondolta');

    expect(advance_sweep('2026-04-01T00:05:00'))->toBe(1)
        ->and(advance_documents($this->subscription->id))->toHaveCount(2);
});

it('a szünet a periódust kitolja, és a szünet alatt nem számláz előre', function () {
    advance_sweep('2026-03-01T00:05:00');

    Carbon::setTestNow(Carbon::parse('2026-03-10T00:00:00', 'Europe/Budapest'));
    $this->subscriptions->transition($this->subscription->id, SubscriptionState::Paused, 'szünet');

    expect(advance_sweep('2026-04-01T00:05:00'))->toBe(0);

    Carbon::setTestNow(Carbon::parse('2026-04-10T00:00:00', 'Europe/Budapest'));
    $this->subscriptions->transition($this->subscription->id, SubscriptionState::Active, 'folytatás');

    $subscription = $this->subscriptions->find($this->subscription->id);

    // A márciusi periódus nem kap második bizonylatot a kitolt végéig.
    expect(advance_sweep('2026-04-10T01:05:00'))->toBe(0)
        ->and($subscription->currentPeriodStart->equalTo(Carbon::parse('2026-03-01T00:00:00', 'Europe/Budapest')))->toBeTrue();

    advance_sweep($subscription->currentPeriodEnd->copy()->setTimezone('Europe/Budapest')->addMinutes(5)->format('Y-m-d\TH:i:s'));

    expect(advance_documents($this->subscription->id))->toHaveCount(2);
});
