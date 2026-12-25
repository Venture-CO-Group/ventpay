<?php

declare(strict_types=1);

use App\Modules\Billing\Domain\Contracts\BillingCycleDocuments;
use App\Modules\Billing\Domain\Contracts\BillingRun;
use App\Modules\Billing\Domain\Contracts\ProrationPlanner;
use App\Modules\Catalog\Domain\Contracts\Catalogue;
use App\Modules\Catalog\Domain\Contracts\PriceOverrides;
use App\Modules\Catalog\Domain\Pricing\PriceDefinition;
use App\Modules\Catalog\Domain\Pricing\PricingModel;
use App\Modules\Catalog\Domain\TaxBehavior;
use App\Modules\Customers\Domain\Contracts\Customers;
use App\Modules\Metering\Domain\Contracts\UsageRecords;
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
 * M7.4 (ADR 0008 2., 7.): a gross (inclusive) price on the document.
 *
 * ONE calculator. The tax is extracted from the gross with ONE rounding, the net
 * is the gross minus it, and the parts across the lines sum to the whole bit for
 * bit. The document states net, tax and gross; the customer pays exactly the
 * listed amount. An exclusive price behaves as it always did.
 */
beforeEach(function () {
    config(['ventpay.billing.timing' => 'arrears']);

    $this->context = app(TenantContext::class);
    $this->catalogue = app(Catalogue::class);
    $this->overrides = app(PriceOverrides::class);
    $this->subscriptions = app(Subscriptions::class);
    $this->customers = app(Customers::class);
    $this->run = app(BillingRun::class);
    $this->planner = app(ProrationPlanner::class);

    $this->tenant = Tenant::create(['slug' => 'alpha', 'name' => 'Alpha Kft.', 'timezone' => 'Europe/Budapest']);
    $this->context->bind($this->tenant->id, Mode::Test);

    $this->eur = new Currency('EUR', 2);
    $this->huf = new Currency('HUF', 0);
    $this->loadTaxRate('DE', 'standard', 1900);
    $this->loadTaxRate('HU', 'standard', 2700);

    Carbon::setTestNow(Carbon::parse('2026-03-01T00:00:00', 'Europe/Budapest'));
});

afterEach(fn () => Carbon::setTestNow());

/** @param array<string, int> $overrides country => amount_minor */
function incl_version(object $test, Currency $currency, int $base, TaxBehavior $behavior, array $overrides = [], ?string $planId = null, PricingModel $model = PricingModel::PerUnit): array
{
    $planId ??= $test->catalogue->createPlan('ventstudio', 'p'.Str::lower(Str::random(6)), 'Plan')->id;
    $version = $test->catalogue->draftVersion($planId);
    $price = $test->catalogue->addPrice($version->id, $currency, 'month', $model, Money::of($base, $currency), taxBehavior: $behavior);

    foreach ($overrides as $country => $amount) {
        $test->overrides->set($price->id, $country, Money::of($amount, $currency));
    }

    $test->catalogue->publish($version->id);

    return [$version->id, $planId];
}

/** Billing address, card and mandate all in `$country`: the tax and the price resolver both place the customer there. */
function incl_customer(string $country, string $currency): string
{
    $customers = app(Customers::class);
    $id = $customers->create('Vevő '.Str::random(6))->id;
    $address = $customers->setBillingAddress($id, $country, '1051', 'Város', 'Fő utca 1.');
    $customers->setBillingProfile($id, $currency, $address, null);

    $payments = app(Payments::class);
    $method = $payments->storePaymentMethod($id, 'pm_'.Str::random(10), 'visa', '4242', $country);
    $payments->acceptMandate($method->id, 'v1', 'I agree.', $country);

    return $id;
}

function incl_subscribe(object $test, string $customerId, string $version, string $currency, int $quantity = 1): string
{
    $subscription = $test->subscriptions->create($customerId, $version, $currency, quantity: $quantity);
    $test->subscriptions->transition($subscription->id, SubscriptionState::Active, 'fizetve');

    return $subscription->id;
}

function incl_sweep(string $moment): int
{
    Carbon::setTestNow(Carbon::parse($moment, 'Europe/Budapest'));

    return app(BillingRun::class)->execute(Carbon::now());
}

function incl_document(string $subscriptionId, int $nth = 0): object
{
    return DB::table('billing_documents')->where('subscription_id', $subscriptionId)->orderBy('period_start')->get()->all()[$nth];
}

/** @return list<array{kind: string, quantity: int, unit: int, amount: int, tax: int, gross: ?int}> */
function incl_lines(string $documentId): array
{
    return DB::table('billing_document_lines')->where('billing_document_id', $documentId)->orderBy('line_number')->get()
        ->map(fn ($l): array => [
            'kind' => (string) $l->kind,
            'quantity' => (int) $l->quantity,
            'unit' => (int) $l->unit_amount_minor,
            'amount' => (int) $l->amount_minor,
            'tax' => (int) $l->tax_amount_minor,
            'gross' => $l->gross_amount_minor === null ? null : (int) $l->gross_amount_minor,
        ])->all();
}

/** The independent oracle: the exact rational, rounded half up. */
function incl_tax_within(int $gross, int $bps): int
{
    $divisor = 10_000 + $bps;

    return intdiv(2 * $gross * $bps + $divisor, 2 * $divisor);
}

it('a bruttó ár a számlán nettó + adó = bruttó: az ügyfél pontosan a kiírt összeget fizeti', function () {
    [$version] = incl_version($this, $this->huf, 10_000, TaxBehavior::Inclusive);
    $subscription = incl_subscribe($this, incl_customer('HU', 'HUF'), $version, 'HUF');

    incl_sweep('2026-04-01T00:05:00');

    $document = incl_document($subscription);

    expect((int) $document->subtotal_minor)->toBe(7_874)
        ->and((int) $document->tax_minor)->toBe(2_126)
        ->and((int) $document->total_minor)->toBe(10_000)
        ->and(incl_lines($document->id))->toBe([
            ['kind' => 'subscription', 'quantity' => 1, 'unit' => 7_874, 'amount' => 7_874, 'tax' => 2_126, 'gross' => 10_000],
        ]);
});

it('az exclusive (alap) ár viselkedése változatlan', function () {
    [$version] = incl_version($this, $this->huf, 10_000, TaxBehavior::Exclusive);
    $subscription = incl_subscribe($this, incl_customer('HU', 'HUF'), $version, 'HUF');

    incl_sweep('2026-04-01T00:05:00');

    $document = incl_document($subscription);

    expect((int) $document->subtotal_minor)->toBe(10_000)
        ->and((int) $document->tax_minor)->toBe(2_700)
        ->and((int) $document->total_minor)->toBe(12_700)
        ->and(incl_lines($document->id))->toBe([
            ['kind' => 'subscription', 'quantity' => 1, 'unit' => 10_000, 'amount' => 10_000, 'tax' => 2_700, 'gross' => null],
        ]);
});

it('több darabnál az egész bruttó összegből EGY kerekítéssel vonódik ki az adó', function () {
    // 3 seats at a gross 3 333: the whole is 9 999, tax 9 999 × 27/127 = 2 125.74 → 2 126, net 7 873.
    [$version] = incl_version($this, $this->huf, 3_333, TaxBehavior::Inclusive);
    $subscription = incl_subscribe($this, incl_customer('HU', 'HUF'), $version, 'HUF', 3);

    incl_sweep('2026-04-01T00:05:00');

    $document = incl_document($subscription);

    expect((int) $document->subtotal_minor)->toBe(7_873)
        ->and((int) $document->tax_minor)->toBe(2_126)
        ->and((int) $document->total_minor)->toBe(9_999);
});

it('az ország-felülírás az alapár bruttó viselkedését örökli, és az adó sosem kerül rá kétszer', function () {
    [$version] = incl_version($this, $this->eur, 2_900, TaxBehavior::Inclusive, ['DE' => 2_500]);
    $subscription = incl_subscribe($this, incl_customer('DE', 'EUR'), $version, 'EUR');

    incl_sweep('2026-04-01T00:05:00');

    $document = incl_document($subscription);

    // The override's 25.00 is the GROSS the customer pays: 2 500 × 19/119 = 399.16 → 399; net 2 101.
    expect(DB::table('subscription_phases')->where('subscription_id', $subscription)->value('price_country'))->toBe('DE')
        ->and((int) $document->total_minor)->toBe(2_500)
        ->and((int) $document->tax_minor)->toBe(399)
        ->and((int) $document->subtotal_minor)->toBe(2_101)
        ->and(incl_lines($document->id)[0]['gross'])->toBe(2_500);
});

it('előre számlázásnál ugyanaz', function () {
    config(['ventpay.billing.timing' => 'advance']);

    [$version] = incl_version($this, $this->huf, 10_000, TaxBehavior::Inclusive);
    $subscription = incl_subscribe($this, incl_customer('HU', 'HUF'), $version, 'HUF');

    incl_sweep('2026-03-01T00:05:00');

    $document = incl_document($subscription);

    expect([(int) $document->subtotal_minor, (int) $document->tax_minor, (int) $document->total_minor])->toBe([7_874, 2_126, 10_000]);
});

it('property: az előnézet és a számlázás bitre ugyanazt adja bruttó áron — HUF (kitevő 0) és EUR (kitevő 2), előre és utólag', function (string $timing) {
    config(['ventpay.billing.timing' => $timing]);
    mt_srand($timing === 'advance' ? 20261227 : 20261228);
    $cases = [];

    foreach ([[$this->huf, 'HUF', 'HU', 2_700], [$this->eur, 'EUR', 'DE', 1_900]] as [$currency, $code, $country, $bps]) {
        for ($i = 0; $i < 8; $i++) {
            $price = mt_rand(100, 900_000);
            $quantity = mt_rand(1, 40);
            [$version] = incl_version($this, $currency, $price, TaxBehavior::Inclusive);
            $cases[] = [incl_subscribe($this, incl_customer($country, $code), $version, $code, $quantity), $price * $quantity, $bps];
        }
    }

    Carbon::setTestNow(Carbon::parse($timing === 'advance' ? '2026-03-01T00:01:00' : '2026-03-20T00:00:00', 'Europe/Budapest'));

    $previews = [];

    foreach ($cases as [$subscription]) {
        $preview = $this->run->previewNext($subscription);
        expect($preview)->not->toBeNull();
        $previews[$subscription] = [
            $preview->subtotal->amountMinor,
            $preview->tax->amountMinor,
            $preview->total->amountMinor,
            array_map(fn ($line): int => $line->amount->amountMinor, $preview->lines),
        ];
    }

    expect(DB::table('billing_documents')->count())->toBe(0);

    incl_sweep($timing === 'advance' ? '2026-03-01T00:05:00' : '2026-04-01T00:05:00');

    foreach ($cases as [$subscription, $gross, $bps]) {
        $document = incl_document($subscription);
        $billed = [
            (int) $document->subtotal_minor,
            (int) $document->tax_minor,
            (int) $document->total_minor,
            array_map(fn (array $line): int => $line['amount'], incl_lines($document->id)),
        ];

        $tax = incl_tax_within($gross, $bps);

        // The preview IS the invoice; both are the oracle's extraction from the listed gross.
        expect($billed)->toBe($previews[$subscription])
            ->and($billed[2])->toBe($gross)
            ->and($billed[1])->toBe($tax)
            ->and($billed[0])->toBe($gross - $tax)
            ->and($billed[0] + $billed[1])->toBe($billed[2]);
    }
})->with(['arrears', 'advance']);

it('a csomagváltás: az előnézet és a végrehajtott arányosítás ugyanazt adja bruttó áron, és a számla a bruttó részeken zárul', function () {
    mt_srand(20261229);

    foreach ([[$this->huf, 'HUF', 'HU', 2_700], [$this->eur, 'EUR', 'DE', 1_900]] as [$currency, $code, $country, $bps]) {
        for ($i = 0; $i < 4; $i++) {
            $oldPrice = mt_rand(1_000, 90_000);
            $newPrice = mt_rand(1_000, 90_000);

            [$v1, $plan] = incl_version($this, $currency, $oldPrice, TaxBehavior::Inclusive);
            [$v2] = incl_version($this, $currency, $newPrice, TaxBehavior::Inclusive, planId: $plan);

            Carbon::setTestNow(Carbon::parse('2026-03-01T00:00:00', 'Europe/Budapest'));
            $quantity = mt_rand(1, 9);
            $subscription = incl_subscribe($this, incl_customer($country, $code), $v1, $code, $quantity);

            Carbon::setTestNow(Carbon::parse(sprintf('2026-03-%02dT00:00:00', mt_rand(2, 9)), 'Europe/Budapest'));
            $preview = $this->planner->preview($subscription, $v2);
            $this->subscriptions->changeNow($subscription, $v2, ChangeReason::CustomerRequest);
            $applied = $this->planner->forRecordedChange($subscription);

            $shape = fn ($result): array => array_map(fn ($l): array => [$l->kind->value, $l->amount->amountMinor, $l->taxBehavior->value], $result->lines);

            expect($shape($preview))->toBe($shape($applied))
                ->and($shape($applied)[0][2])->toBe('inclusive');

            incl_sweep('2026-04-01T00:05:00');

            $document = incl_document($subscription);
            $lines = incl_lines($document->id);

            // The document's gross is the listed gross of every line: the fee, the credit and the charge.
            $gross = $oldPrice * $quantity + array_sum(array_map(fn ($l): int => $l->amount->amountMinor, $applied->lines));
            $tax = incl_tax_within($gross, $bps);

            expect((int) $document->total_minor)->toBe($gross)
                ->and((int) $document->tax_minor)->toBe($tax)
                ->and((int) $document->subtotal_minor)->toBe($gross - $tax)
                ->and(array_sum(array_column($lines, 'tax')))->toBe($tax)
                ->and(array_sum(array_column($lines, 'amount')))->toBe($gross - $tax);

            foreach ($lines as $line) {
                // Each line states net, tax and gross; the database's amount = unit × quantity holds.
                expect($line['amount'] + $line['tax'])->toBe($line['gross'])
                    ->and($line['amount'])->toBe($line['unit'] * $line['quantity']);
            }
        }
    }
});

it('vegyes számla: exclusive → inclusive csomagváltásnál mindkét rész a SAJÁT szabálya szerint, egy-egy kerekítéssel', function () {
    [$v1, $plan] = incl_version($this, $this->huf, 31_000, TaxBehavior::Exclusive);
    [$v2] = incl_version($this, $this->huf, 62_000, TaxBehavior::Inclusive, planId: $plan);
    $subscription = incl_subscribe($this, incl_customer('HU', 'HUF'), $v1, 'HUF');

    Carbon::setTestNow(Carbon::parse('2026-03-17T00:00:00', 'Europe/Budapest'));
    $this->subscriptions->changeNow($subscription, $v2, ChangeReason::CustomerRequest);

    incl_sweep('2026-04-01T00:05:00');

    $document = incl_document($subscription);

    // 15 of 31 days left: credit -15 000 (exclusive, net), charge 30 000 (inclusive, gross); the fee 31 000 (exclusive).
    $net = 31_000 - 15_000;
    $gross = 30_000;
    $taxOnNet = intdiv(2 * $net * 2_700 + 10_000, 20_000);
    $taxInGross = incl_tax_within($gross, 2_700);

    expect((int) $document->subtotal_minor)->toBe($net + $gross - $taxInGross)
        ->and((int) $document->tax_minor)->toBe($taxOnNet + $taxInGross)
        ->and((int) $document->total_minor)->toBe($net + $gross + $taxOnNet)
        ->and((int) $document->subtotal_minor + (int) $document->tax_minor)->toBe((int) $document->total_minor);
});

it('adó nélküli (függő) bizonylaton a bruttó áll, az utólagos értékelés a nettót és az adót kihúzza', function () {
    [$version] = incl_version($this, $this->huf, 10_000, TaxBehavior::Inclusive);
    // No address yet: nothing to decide the tax on.
    $customer = $this->customers->create('Cím nélkül')->id;
    $subscription = incl_subscribe($this, $customer, $version, 'HUF');

    incl_sweep('2026-04-01T00:05:00');

    $document = incl_document($subscription);

    expect($document->tax_review_reason)->not->toBeNull()
        ->and((int) $document->tax_minor)->toBe(0)
        ->and((int) $document->total_minor)->toBe(10_000);

    $address = $this->customers->setBillingAddress($customer, 'HU', '1051', 'Budapest', 'Fő utca 2.');
    $this->customers->setBillingProfile($customer, 'HUF', $address, null);

    expect(app(BillingCycleDocuments::class)->reassessTax($document->id))->toBeTrue();

    $after = incl_document($subscription);

    expect($after->tax_review_reason)->toBeNull()
        ->and([(int) $after->subtotal_minor, (int) $after->tax_minor, (int) $after->total_minor])->toBe([7_874, 2_126, 10_000])
        ->and(incl_lines($after->id))->toBe([
            ['kind' => 'subscription', 'quantity' => 1, 'unit' => 7_874, 'amount' => 7_874, 'tax' => 2_126, 'gross' => 10_000],
        ]);
});

it('nulla kulcsnál a bruttó ár a kiírt összeg, adó 0 és nettó = bruttó (döntés c)', function () {
    $this->loadTaxRate('AT', 'standard', 0);
    [$version] = incl_version($this, $this->eur, 2_900, TaxBehavior::Inclusive);
    $subscription = incl_subscribe($this, incl_customer('AT', 'EUR'), $version, 'EUR', 2);

    incl_sweep('2026-04-01T00:05:00');

    $document = incl_document($subscription);

    expect([(int) $document->subtotal_minor, (int) $document->tax_minor, (int) $document->total_minor])->toBe([5_800, 0, 5_800])
        ->and(incl_lines($document->id)[0])->toMatchArray(['amount' => 5_800, 'tax' => 0, 'gross' => 5_800]);
});

it('az Unión kívüli (hatályon kívüli) vevőnél a bruttó ár a kiírt összeg, adó 0', function () {
    [$version] = incl_version($this, $this->huf, 10_000, TaxBehavior::Inclusive);
    $customerId = $this->customers->create('Acme Inc.')->id;
    $address = $this->customers->setBillingAddress($customerId, 'US', '10001', 'New York', '1 Main St');
    $identityId = $this->customers->setTaxIdentity($customerId, 'ein', '12-3456789', 'US');
    $this->customers->setBillingProfile($customerId, 'HUF', $address, $identityId);
    DB::table('tax_identities')->where('id', $identityId)->update(['validated_at' => now()]);
    $subscription = incl_subscribe($this, $customerId, $version, 'HUF');

    incl_sweep('2026-04-01T00:05:00');

    $document = incl_document($subscription);

    expect($document->tax_review_reason)->toBeNull()
        ->and([(int) $document->subtotal_minor, (int) $document->tax_minor, (int) $document->total_minor])->toBe([10_000, 0, 10_000]);
});

it('mért bruttó ár: a használat bruttója az adó kivonása után a nettó, a darabszám 1', function () {
    $planId = $this->catalogue->createPlan('ventstudio', 'm'.Str::lower(Str::random(6)), 'Metered')->id;
    $version = $this->catalogue->draftVersion($planId);
    $this->catalogue->addPrice($version->id, $this->huf, 'month', PricingModel::Metered, definition: PriceDefinition::metered(Money::of(5, $this->huf), 'api_calls'), taxBehavior: TaxBehavior::Inclusive);
    $this->catalogue->publish($version->id);
    app(UsageRecords::class)->defineMeter('api_calls', unit: 'hívás');

    $subscription = incl_subscribe($this, incl_customer('HU', 'HUF'), $version->id, 'HUF');
    app(UsageRecords::class)->record($subscription, 'api_calls', 2_000, Carbon::parse('2026-03-10T12:00:00', 'Europe/Budapest'), 'batch-1');

    incl_sweep('2026-04-01T00:05:00');

    $document = incl_document($subscription);

    // 2 000 calls × a gross 5 = 10 000 gross: tax 2 126, net 7 874.
    expect([(int) $document->subtotal_minor, (int) $document->tax_minor, (int) $document->total_minor])->toBe([7_874, 2_126, 10_000])
        ->and(incl_lines($document->id)[0])->toMatchArray(['kind' => 'usage', 'quantity' => 1, 'amount' => 7_874, 'tax' => 2_126, 'gross' => 10_000]);
});

it('ellentétes előjelű bruttó sorok: a régi bruttó csomag jóváírása és az új terhelése EGY kerekített adóban zárul', function () {
    [$v1, $plan] = incl_version($this, $this->huf, 31_000, TaxBehavior::Inclusive);
    [$v2] = incl_version($this, $this->huf, 62_000, TaxBehavior::Inclusive, planId: $plan);
    $subscription = incl_subscribe($this, incl_customer('HU', 'HUF'), $v1, 'HUF');

    Carbon::setTestNow(Carbon::parse('2026-03-17T00:00:00', 'Europe/Budapest'));
    $this->subscriptions->changeNow($subscription, $v2, ChangeReason::CustomerRequest);

    incl_sweep('2026-04-01T00:05:00');

    $document = incl_document($subscription);
    $lines = incl_lines($document->id);

    // 15 of 31 days left: the fee 31 000, the credit -15 000, the charge +30 000: gross 46 000 in all.
    $gross = 31_000 - 15_000 + 30_000;
    $tax = incl_tax_within($gross, 2_700);

    expect(array_column($lines, 'gross'))->toBe([31_000, -15_000, 30_000])
        ->and((int) $document->total_minor)->toBe($gross)
        ->and((int) $document->tax_minor)->toBe($tax)
        ->and(array_sum(array_column($lines, 'tax')))->toBe($tax)
        ->and(array_sum(array_column($lines, 'amount')))->toBe($gross - $tax);
});

it('a bruttó sor listázott összege a gross_amount_minor-ból jön, és LogicException, ha a sor összege eltér tőle (nincs kétszeri kivonás)', function () {
    $documents = app(BillingCycleDocuments::class);
    $listed = new ReflectionMethod($documents, 'listedAmount');

    $net = (object) ['id' => 'l1', 'amount_minor' => 10_000, 'gross_amount_minor' => null];
    $parked = (object) ['id' => 'l2', 'amount_minor' => 10_000, 'gross_amount_minor' => 10_000];
    // The tax was already taken out of this line, and it is still treated as undecided.
    $extracted = (object) ['id' => 'l3', 'amount_minor' => 7_874, 'gross_amount_minor' => 10_000];

    expect($listed->invoke($documents, $net))->toBe(10_000)
        ->and($listed->invoke($documents, $parked))->toBe(10_000)
        ->and(fn () => $listed->invoke($documents, $extracted))->toThrow(LogicException::class);
});
