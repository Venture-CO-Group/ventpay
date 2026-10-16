<?php

declare(strict_types=1);

use App\Modules\Billing\Domain\Contracts\BillingRun;
use App\Modules\Billing\Domain\Documents\NextInvoicePreview;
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
 * UI v2 U6: a „következő számla" az ügyfél oldalán a számlázó futás SAJÁT
 * kalkulátora — nem egy második. Az előnézet ugyanazokat a sor-építőket és
 * ugyanazt az adólépést futtatja, és semmit nem ír.
 */
beforeEach(function () {
    $this->context = app(TenantContext::class);
    $this->subscriptions = app(Subscriptions::class);
    $this->tenant = Tenant::create(['slug' => 'alpha', 'name' => 'Alpha Kft.', 'timezone' => 'Europe/Budapest']);
    $this->context->bind($this->tenant->id, Mode::Test);

    $huf = new Currency('HUF', 0);
    $catalogue = app(Catalogue::class);
    $plan = $catalogue->createPlan('ventstudio', 'pro', 'Pro');
    $pro = $catalogue->draftVersion($plan->id);
    $catalogue->addPrice($pro->id, $huf, 'month', PricingModel::Flat, Money::of(31_000, $huf));
    $catalogue->publish($pro->id);
    $business = $catalogue->draftVersion($plan->id);
    $catalogue->addPrice($business->id, $huf, 'month', PricingModel::Flat, Money::of(62_000, $huf));
    $catalogue->publish($business->id);
    $this->pro = $pro->id;
    $this->business = $business->id;

    Carbon::setTestNow(Carbon::parse('2026-03-01T00:00:00', 'Europe/Budapest'));

    $this->customerId = untaxed_customer(app(Customers::class)->create('Kovács Bt.')->id);
    $this->subscription = $this->subscriptions->create($this->customerId, $this->pro, 'HUF');
    $this->subscriptions->transition($this->subscription->id, SubscriptionState::Active, 'fizetve');
});

afterEach(fn () => Carbon::setTestNow());

function u6_sweep(string $moment): int
{
    Carbon::setTestNow(Carbon::parse($moment, 'Europe/Budapest'));

    return app(BillingRun::class)->execute(Carbon::now());
}

/**
 * @return array{subtotal: int, tax: int, total: int, lines: list<array{string, int}>}
 */
function u6_figures_of_preview(?NextInvoicePreview $preview): array
{
    return [
        'subtotal' => $preview->subtotal->amountMinor,
        'tax' => $preview->tax->amountMinor,
        'total' => $preview->total->amountMinor,
        'lines' => array_map(fn ($line): array => [$line->kind->value, $line->amount->amountMinor], $preview->lines),
    ];
}

/**
 * @return array{subtotal: int, tax: int, total: int, lines: list<array{string, int}>}
 */
function u6_figures_of_document(object $document): array
{
    return [
        'subtotal' => (int) $document->subtotal_minor,
        'tax' => (int) $document->tax_minor,
        'total' => (int) $document->total_minor,
        'lines' => DB::table('billing_document_lines')->where('billing_document_id', $document->id)->orderBy('line_number')->get()
            ->map(fn (object $line): array => [$line->kind, (int) $line->amount_minor])->all(),
    ];
}

function u6_documents(string $subscriptionId): array
{
    return DB::table('billing_documents')->where('subscription_id', $subscriptionId)->orderBy('period_start')->get()->all();
}

it('utólagos számlázásnál a következő számla a periódus vége, és pontosan az, amit a futás ott kiállít', function () {
    config(['ventpay.billing.timing' => 'arrears']);
    u6_sweep('2026-03-01T00:05:00');

    Carbon::setTestNow(Carbon::parse('2026-03-16T00:00:00', 'Europe/Budapest'));
    $this->subscriptions->changeNow($this->subscription->id, $this->business, ChangeReason::CustomerRequest);

    $preview = app(BillingRun::class)->previewNext($this->subscription->id);

    expect($preview)->not->toBeNull()
        ->and($preview->inAdvance)->toBeFalse()
        ->and($preview->periodEnd->equalTo(Carbon::parse('2026-04-01T00:00:00', 'Europe/Budapest')))->toBeTrue();

    // Read-only: nothing was written by looking.
    expect(u6_documents($this->subscription->id))->toHaveCount(0);

    $before = u6_figures_of_preview($preview);

    u6_sweep('2026-04-01T00:05:00');

    $documents = u6_documents($this->subscription->id);

    expect($documents)->toHaveCount(1)
        ->and($before['lines'])->toContain(['proration_credit', -16_000])
        ->and(u6_figures_of_document($documents[0]))->toBe($before);
});

it('előre számlázásnál először a futó periódus díja, utána a KÖVETKEZŐ periódusé — mindkettő egyezik a futás eredményével', function () {
    config(['ventpay.billing.timing' => 'advance']);

    // 1. A futó periódus díja még nincs előre kiszámlázva.
    $first = u6_figures_of_preview(app(BillingRun::class)->previewNext($this->subscription->id));

    u6_sweep('2026-03-01T00:05:00');

    expect(u6_figures_of_document(u6_documents($this->subscription->id)[0]))->toBe($first);

    // 2. Félidei váltás: az arányosítás a következő bizonylatra kerül.
    Carbon::setTestNow(Carbon::parse('2026-03-16T00:00:00', 'Europe/Budapest'));
    $this->subscriptions->changeNow($this->subscription->id, $this->business, ChangeReason::CustomerRequest);

    $next = app(BillingRun::class)->previewNext($this->subscription->id);

    expect($next->inAdvance)->toBeTrue()
        ->and($next->periodStart->equalTo(Carbon::parse('2026-04-01T00:00:00', 'Europe/Budapest')))->toBeTrue();

    $expected = u6_figures_of_preview($next);

    u6_sweep('2026-03-16T01:05:00');
    u6_sweep('2026-04-01T00:05:00');

    $documents = u6_documents($this->subscription->id);

    expect($documents)->toHaveCount(2)
        ->and($expected['lines'])->toBe([['subscription', 62_000], ['proration_credit', -16_000], ['proration_debit', 32_000]])
        ->and(u6_figures_of_document($documents[1]))->toBe($expected);
});

it('ha semmi nem esedékes, nincs előnézet', function () {
    config(['ventpay.billing.timing' => 'arrears']);
    $this->subscriptions->cancel($this->subscription->id, immediately: true, reason: 'a vevő felmondott');

    expect(app(BillingRun::class)->previewNext($this->subscription->id))->toBeNull()
        ->and(app(BillingRun::class)->previewNext('00000000-0000-4000-8000-000000000000'))->toBeNull();
});
