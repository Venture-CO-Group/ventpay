<?php

declare(strict_types=1);

use App\Modules\Billing\Domain\Contracts\BillingRun;
use App\Modules\Billing\Domain\Contracts\ProrationPlanner;
use App\Modules\Billing\Domain\Proration\ProrationResult;
use App\Modules\Catalog\Domain\Contracts\Catalogue;
use App\Modules\Catalog\Domain\Pricing\PricingModel;
use App\Modules\Catalog\Domain\TaxBehavior;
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
use Illuminate\Support\Str;
use Tests\Concerns\LoadsTaxRates;
use Tests\Concerns\RefreshesSchema;

uses(RefreshesSchema::class, LoadsTaxRates::class);

/**
 * M7.4 review (contract guard): `period_net` on /v1 is the TAX-FREE net — an existing
 * field keeps its meaning. With gross (inclusive) lines the tax is extracted from them by
 * the same single-rounding calculator the document uses; the lines' `amount` stays the
 * price as listed (gross for an inclusive line).
 */
beforeEach(function () {
    $this->context = app(TenantContext::class);
    $this->tenant = Tenant::create(['slug' => 'alpha', 'name' => 'Alpha Kft.', 'timezone' => 'Europe/Budapest']);
    $this->context->bind($this->tenant->id, Mode::Test);
    active_service_client([
        'customer_ref_prefix' => 'ventstudio', 'client_id' => 'admin', 'name' => 'Admin console',
        'scopes' => ['subscriptions.read', 'subscriptions.write', 'catalog.read'],
    ]);
    $this->loadTaxRate('HU', 'standard', 2700);

    $this->catalogue = app(Catalogue::class);
    $this->subscriptions = app(Subscriptions::class);
    $this->huf = new Currency('HUF', 0);
    $this->plan = $this->catalogue->createPlan('ventstudio', 'pro', 'Pro')->id;

    Carbon::setTestNow(Carbon::parse('2026-03-01T00:00:00', 'Europe/Budapest'));
});

afterEach(fn () => Carbon::setTestNow());

function pn_version(object $test, int $amount, TaxBehavior $behavior): string
{
    $version = $test->catalogue->draftVersion($test->plan);
    $test->catalogue->addPrice($version->id, $test->huf, 'month', PricingModel::Flat, Money::of($amount, $test->huf), taxBehavior: $behavior);
    $test->catalogue->publish($version->id);

    return $version->id;
}

function pn_subscription(object $test, string $version, bool $withAddress = true): string
{
    $customers = app(Customers::class);
    $customer = $customers->create('Kovács Bt.', null, 'ventstudio:'.Str::random(6))->id;

    if ($withAddress) {
        $address = $customers->setBillingAddress($customer, 'HU', '1051', 'Budapest', 'Fő utca 1.');
        $customers->setBillingProfile($customer, 'HUF', $address, null);
    }

    $subscription = $test->subscriptions->create($customer, $version, 'HUF');
    $test->subscriptions->transition($subscription->id, SubscriptionState::Active, 'fizetve');

    return $subscription->id;
}

function pn_preview(object $test, string $subscription, string $target): array
{
    Carbon::setTestNow(Carbon::parse('2026-03-16T00:00:00', 'Europe/Budapest'));
    $token = 'dev.'.base64_encode((string) json_encode([
        'aud' => 'ventpay', 'azp' => 'admin', 'tenant_id' => $test->tenant->id,
        'scope' => 'subscriptions.read subscriptions.write catalog.read',
    ]));

    return test()->withHeaders(['Authorization' => 'Bearer '.$token, 'Idempotency-Key' => (string) Str::uuid()])
        ->postJson("/v1/subscriptions/{$subscription}/preview", ['plan_version_id' => $target])
        ->assertOk()->json('data');
}

it('csak nettó sorokon a period_net bitre a régi: a sorok összege', function () {
    $v1 = pn_version($this, 31_000, TaxBehavior::Exclusive);
    $v2 = pn_version($this, 62_000, TaxBehavior::Exclusive);

    $data = pn_preview($this, pn_subscription($this, $v1), $v2);

    // credit -16 000, charge +32 000 (16 of 31 days).
    expect($data['period_net']['amount_minor'])->toBe(16_000)
        ->and($data['period_net_determined'])->toBeTrue();
});

it('vegyes előnézeten a period_net a bizonylat nettója: a bruttó sor adója kivonva', function () {
    $v1 = pn_version($this, 31_000, TaxBehavior::Exclusive);
    $v2 = pn_version($this, 62_000, TaxBehavior::Inclusive);

    $data = pn_preview($this, pn_subscription($this, $v1), $v2);

    // N = -16 000 (net credit), G = 32 000 (gross charge): T_g = 32 000 × 27 / 127 = 6 803.15 -> 6 803.
    $tax = intdiv(2 * 32_000 * 2_700 + 12_700, 2 * 12_700);

    expect($tax)->toBe(6_803)
        ->and($data['period_net']['amount_minor'])->toBe(-16_000 + 32_000 - $tax)
        ->and($data['lines'][1]['amount']['amount_minor'])->toBe(32_000)
        ->and($data['lines'][1]['tax_behavior'])->toBe('inclusive');
});

it('ellentétes előjelű bruttó soroknál is egy kerekítés: a period_net a bruttó összeg nettója', function () {
    $v1 = pn_version($this, 62_000, TaxBehavior::Inclusive);
    $v2 = pn_version($this, 31_000, TaxBehavior::Inclusive);

    $data = pn_preview($this, pn_subscription($this, $v1), $v2);

    // G = -32 000 + 16 000 = -16 000; T_g = -(16 000 × 27 / 127 = 3 401.57 -> 3 402).
    expect($data['period_net']['amount_minor'])->toBe(-16_000 + 3_402);
});

it('ha az adó nem dönthető el (nincs cím), a period_net a kiírt összeg és a period_net_determined hamis', function () {
    $v1 = pn_version($this, 31_000, TaxBehavior::Inclusive);
    $v2 = pn_version($this, 62_000, TaxBehavior::Inclusive);

    $data = pn_preview($this, pn_subscription($this, $v1, withAddress: false), $v2);

    expect($data['period_net_determined'])->toBeFalse()
        ->and($data['period_net']['amount_minor'])->toBe(16_000);
});

/**
 * Owner decision 2026-12-26 (HUMAN-QUEUE #179 f): `period_total`, the GROSS the customer pays for
 * the period, from the same document computation. Additive; `period_total_determined` mirrors
 * `period_net_determined` but is also false for net-priced lines without an address, because
 * the tax to add to them is just as undecided.
 */
function pn_round_half_away(int $numerator, int $denominator): int
{
    $quotient = intdiv(2 * abs($numerator) + $denominator, 2 * $denominator);

    return $numerator < 0 ? -$quotient : $quotient;
}

it('csak nettó sorokon a period_total a nettó + az adó', function () {
    $v1 = pn_version($this, 31_000, TaxBehavior::Exclusive);
    $v2 = pn_version($this, 62_000, TaxBehavior::Exclusive);

    $data = pn_preview($this, pn_subscription($this, $v1), $v2);

    // net 16 000, tax 27% = 4 320.
    expect($data['period_total']['amount_minor'])->toBe(16_000 + 4_320)
        ->and($data['period_total']['currency'])->toBe('HUF')
        ->and($data['period_total_determined'])->toBeTrue();
});

it('vegyes sorokon a period_total a bizonylat végösszege: nettó + bruttó + a nettó rész adója', function () {
    $v1 = pn_version($this, 31_000, TaxBehavior::Exclusive);
    $v2 = pn_version($this, 62_000, TaxBehavior::Inclusive);

    $data = pn_preview($this, pn_subscription($this, $v1), $v2);

    // N = -16 000, G = 32 000; T_n = -4 320, the gross part's tax is already inside G.
    expect($data['period_total']['amount_minor'])->toBe(-16_000 + 32_000 + pn_round_half_away(-16_000 * 2_700, 10_000));
});

it('tulajdonság: a period_total mindig period_net + a bizonylat adója, bármilyen nettó/bruttó keverékre', function () {
    mt_srand(20261226);

    for ($i = 0; $i < 12; $i++) {
        // The request in the previous round released the tenant binding.
        $this->context->bind($this->tenant->id, Mode::Test);
        Carbon::setTestNow(Carbon::parse('2026-03-01T00:00:00', 'Europe/Budapest'));
        $this->plan = $this->catalogue->createPlan('ventstudio', 'p'.$i, 'P'.$i)->id;
        $b1 = mt_rand(0, 1) ? TaxBehavior::Inclusive : TaxBehavior::Exclusive;
        $b2 = mt_rand(0, 1) ? TaxBehavior::Inclusive : TaxBehavior::Exclusive;
        $v1 = pn_version($this, mt_rand(1_000, 90_000), $b1);
        $v2 = pn_version($this, mt_rand(1_000, 90_000), $b2);

        $data = pn_preview($this, pn_subscription($this, $v1), $v2);

        $net = 0;
        $gross = 0;

        foreach ($data['lines'] as $line) {
            $line['tax_behavior'] === 'inclusive'
                ? $gross += $line['amount']['amount_minor']
                : $net += $line['amount']['amount_minor'];
        }

        $taxAdded = pn_round_half_away($net * 2_700, 10_000);
        $taxInside = pn_round_half_away($gross * 2_700, 12_700);

        expect($data['period_net']['amount_minor'])->toBe($net + $gross - $taxInside)
            ->and($data['period_total']['amount_minor'])->toBe($net + $gross + $taxAdded)
            ->and($data['period_total'])->not->toHaveKey('amount')
            ->and($data['period_total_determined'])->toBeTrue();
    }
});

it('ha az adó nem dönthető el (nincs cím), a period_total null és a period_total_determined hamis — bruttó soroknál is, nettó soroknál is', function () {
    foreach ([TaxBehavior::Inclusive, TaxBehavior::Exclusive] as $behavior) {
        $this->context->bind($this->tenant->id, Mode::Test);
        Carbon::setTestNow(Carbon::parse('2026-03-01T00:00:00', 'Europe/Budapest'));
        $this->plan = $this->catalogue->createPlan('ventstudio', 'u'.$behavior->value, 'U')->id;
        $v1 = pn_version($this, 31_000, $behavior);
        $v2 = pn_version($this, 62_000, $behavior);

        $data = pn_preview($this, pn_subscription($this, $v1, withAddress: false), $v2);

        expect($data['period_total'])->toBeNull()
            ->and($data['period_total_determined'])->toBeFalse()
            // The existing pair is untouched.
            ->and($data['period_net']['amount_minor'])->toBe(16_000)
            ->and($data['period_net_determined'])->toBe($behavior === TaxBehavior::Exclusive);
    }
});

it('vegyes nettó és bruttó soron a period_total a ténylegesen kiállított bizonylat arányosítási részének végösszege', function () {
    $v1 = pn_version($this, 31_000, TaxBehavior::Exclusive);
    $v2 = pn_version($this, 62_000, TaxBehavior::Inclusive);
    $subscription = pn_subscription($this, $v1);

    $preview = pn_preview($this, $subscription, $v2);

    // The preview ran at 16 March; the change is recorded at the same instant, then the sweep bills the period.
    $this->context->bind($this->tenant->id, Mode::Test);
    $this->subscriptions->changeNow($subscription, $v2, ChangeReason::CustomerRequest);
    Carbon::setTestNow(Carbon::parse('2026-04-01T00:05:00', 'Europe/Budapest'));
    app(BillingRun::class)->execute(Carbon::now());

    $document = DB::table('billing_documents')->where('subscription_id', $subscription)->first();
    $lines = DB::table('billing_document_lines')->where('billing_document_id', $document->id)->orderBy('line_number')->get()->collect();

    // The document also carries the period's own fee line (31 000 + 8 370 tax); what the preview
    // answers for is the proration part. Per line a stored amount is net (the gross line's tax is
    // extracted into `tax_amount_minor`), so net + tax per proration line is what the customer pays.
    $proration = $lines->whereIn('kind', ['proration_credit', 'proration_debit']);
    $prorationTotal = $proration->sum(fn (object $line): int => (int) $line->amount_minor + (int) $line->tax_amount_minor);
    $fee = $lines->firstWhere('kind', 'subscription');

    // Same supply date, same address, same single-rounded tax: -20 320 + 32 000.
    expect($proration)->toHaveCount(2)
        ->and($prorationTotal)->toBe(11_680)
        ->and($preview['period_total']['amount_minor'])->toBe($prorationTotal)
        ->and((int) $document->total_minor)->toBe((int) $fee->amount_minor + (int) $fee->tax_amount_minor + $prorationTotal);
});

it('üres sorlistán a period_total nulla és eldöntött, adódöntés nélkül — cím nélkül is', function () {
    $v1 = pn_version($this, 31_000, TaxBehavior::Exclusive);
    // No billing address: any tax decision would be undecided, so a determined zero proves none was asked.
    $subscription = pn_subscription($this, $v1, withAddress: false);

    $figures = app(ProrationPlanner::class)->periodFigures($subscription, new ProrationResult([], $this->huf));

    expect($figures->total->amountMinor)->toBe(0)
        ->and($figures->net->amountMinor)->toBe(0)
        ->and($figures->netDetermined)->toBeTrue()
        ->and($figures->total->currency->code)->toBe('HUF');
});
