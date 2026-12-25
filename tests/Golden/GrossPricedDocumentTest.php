<?php

declare(strict_types=1);

use App\Modules\Billing\Domain\Contracts\BillingRun;
use App\Modules\Catalog\Domain\Contracts\Catalogue;
use App\Modules\Catalog\Domain\Pricing\PricingModel;
use App\Modules\Catalog\Domain\TaxBehavior;
use App\Modules\Customers\Domain\Contracts\Customers;
use App\Modules\Payments\Domain\Contracts\Payments;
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
use Illuminate\Support\Str;
use Tests\Concerns\LoadsTaxRates;
use Tests\Concerns\RefreshesSchema;

uses(RefreshesSchema::class, LoadsTaxRates::class);

/**
 * Aranyminta (M7.4): a bruttó árazású bizonylat.
 *
 * A `billing/gross-priced-document.json` esetei KÉZZEL készültek, nem a kód
 * kimenetéből. A fixture-t soha nem igazítjuk a kódhoz: piros esetén a kód
 * hibás; ha mégis a fixture téves, az külön commit, külön review (14. tiltás).
 * A hozzá tartozó főkönyvi minta: `fixtures/39-gross-priced-document.json`.
 */
beforeEach(function () {
    config(['ventpay.billing.timing' => 'arrears']);

    $this->tenant = Tenant::create(['slug' => 'golden-gross', 'name' => 'Golden', 'timezone' => 'Europe/Budapest']);
    app(TenantContext::class)->bind($this->tenant->id, Mode::Test);

    Carbon::setTestNow(Carbon::parse('2026-03-01T00:00:00', 'Europe/Budapest'));
});

afterEach(fn () => Carbon::setTestNow());

/**
 * @return list<array{0: string, 1: array<string, mixed>}>
 */
function gross_priced_cases(): array
{
    $file = json_decode((string) file_get_contents(__DIR__.'/billing/gross-priced-document.json'), true, flags: JSON_THROW_ON_ERROR);

    return array_map(fn (array $case): array => [$case['label'], $case], $file['cases']);
}

it('a bruttó árazású bizonylat bitre egyezik az aranymintával', function (string $label, array $case) {
    $this->loadTaxRate($case['country'], 'standard', $case['rate_bps']);

    $catalogue = app(Catalogue::class);
    $currency = new Currency($case['currency'], $case['currency'] === 'HUF' ? 0 : 2);
    $version = $catalogue->draftVersion($catalogue->createPlan('ventstudio', 'p'.Str::lower(Str::random(6)), 'Plan')->id);
    $catalogue->addPrice($version->id, $currency, 'month', PricingModel::PerUnit, Money::of($case['unit_gross_minor'], $currency), taxBehavior: TaxBehavior::Inclusive);
    $catalogue->publish($version->id);

    $customers = app(Customers::class);
    $customer = $customers->create('Aranyminta vevő')->id;
    $address = $customers->setBillingAddress($customer, $case['country'], '1051', 'Város', 'Fő utca 1.');
    $customers->setBillingProfile($customer, $case['currency'], $address, null);

    // A customer abroad needs a second, independent piece of evidence for the tax decision (OSS): a card and a mandate.
    $payments = app(Payments::class);
    $method = $payments->storePaymentMethod($customer, 'pm_'.Str::random(10), 'visa', '4242', $case['country']);
    $payments->acceptMandate($method->id, 'v1', 'I agree.', $case['country']);

    $subscriptions = app(Subscriptions::class);
    $subscription = $subscriptions->create($customer, $version->id, $case['currency'], quantity: $case['quantity']);
    $subscriptions->transition($subscription->id, SubscriptionState::Active, 'fizetve');

    Carbon::setTestNow(Carbon::parse('2026-04-01T00:05:00', 'Europe/Budapest'));
    app(BillingRun::class)->execute(Carbon::now());

    $document = DB::table('billing_documents')->where('subscription_id', $subscription->id)->first();
    $line = DB::table('billing_document_lines')->where('billing_document_id', $document->id)->first();
    $expected = $case['expected'];

    expect([(int) $document->subtotal_minor, (int) $document->tax_minor, (int) $document->total_minor])
        ->toBe([$expected['subtotal_minor'], $expected['tax_minor'], $expected['total_minor']], "{$label}: a bizonylat fejléce eltér az aranymintától.")
        ->and([
            'quantity' => (int) $line->quantity,
            'unit_amount_minor' => (int) $line->unit_amount_minor,
            'amount_minor' => (int) $line->amount_minor,
            'tax_amount_minor' => (int) $line->tax_amount_minor,
            'gross_amount_minor' => (int) $line->gross_amount_minor,
        ])->toBe($expected['line'], "{$label}: a sor eltér az aranymintától.");
})->with(gross_priced_cases());

it('a vegyes (nettó + bruttó) bizonylat bitre egyezik az aranymintával, több soros largest remainderrel', function () {
    $case = json_decode((string) file_get_contents(__DIR__.'/billing/mixed-gross-net-document.json'), true, flags: JSON_THROW_ON_ERROR);
    $this->loadTaxRate($case['country'], 'standard', $case['rate_bps']);

    $catalogue = app(Catalogue::class);
    $currency = new Currency($case['currency'], 0);
    $planId = $catalogue->createPlan('ventstudio', 'mix', 'Plan')->id;
    $versions = [];

    foreach ($case['plans'] as $plan) {
        $version = $catalogue->draftVersion($planId);
        $catalogue->addPrice($version->id, $currency, 'month', PricingModel::Flat, Money::of($plan['amount_minor'], $currency), taxBehavior: TaxBehavior::from($plan['tax_behavior']));
        $catalogue->publish($version->id);
        $versions[] = $version->id;
    }

    $customers = app(Customers::class);
    $customer = $customers->create('Aranyminta vevő')->id;
    $address = $customers->setBillingAddress($customer, $case['country'], '1051', 'Város', 'Fő utca 1.');
    $customers->setBillingProfile($customer, $case['currency'], $address, null);

    $subscriptions = app(Subscriptions::class);
    $subscription = $subscriptions->create($customer, $versions[0], $case['currency']);
    $subscriptions->transition($subscription->id, SubscriptionState::Active, 'fizetve');

    foreach ($case['changes'] as $change) {
        Carbon::setTestNow(Carbon::parse($change['at'], 'Europe/Budapest'));
        $subscriptions->changeNow($subscription->id, $versions[$change['to_plan']], ChangeReason::CustomerRequest);
    }

    Carbon::setTestNow(Carbon::parse('2026-04-01T00:05:00', 'Europe/Budapest'));
    app(BillingRun::class)->execute(Carbon::now());

    $document = DB::table('billing_documents')->where('subscription_id', $subscription->id)->first();
    $lines = DB::table('billing_document_lines')->where('billing_document_id', $document->id)->orderBy('line_number')->get()
        ->map(fn (object $l): array => [
            'kind' => (string) $l->kind,
            'quantity' => (int) $l->quantity,
            'unit_amount_minor' => (int) $l->unit_amount_minor,
            'amount_minor' => (int) $l->amount_minor,
            'tax_amount_minor' => (int) $l->tax_amount_minor,
            'gross_amount_minor' => $l->gross_amount_minor === null ? null : (int) $l->gross_amount_minor,
        ])->all();

    expect([(int) $document->subtotal_minor, (int) $document->tax_minor, (int) $document->total_minor])
        ->toBe([$case['expected']['subtotal_minor'], $case['expected']['tax_minor'], $case['expected']['total_minor']])
        ->and($lines)->toBe($case['expected']['lines']);
});
