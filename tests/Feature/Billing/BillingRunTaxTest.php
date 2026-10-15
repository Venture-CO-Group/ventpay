<?php

declare(strict_types=1);

use App\Modules\Billing\Domain\Contracts\BillingDocuments;
use App\Modules\Billing\Domain\Contracts\BillingRun;
use App\Modules\Catalog\Domain\Contracts\Catalogue;
use App\Modules\Catalog\Domain\Pricing\PricingModel;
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
use App\Modules\Tax\Domain\Contracts\TaxEngine;
use App\Modules\Tax\Domain\Contracts\Vies;
use App\Modules\Tax\Domain\VatNumber;
use App\Modules\Tax\Domain\ViesOutcome;
use App\Modules\Tax\Domain\ViesUnavailable;
use Illuminate\Database\QueryException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Concerns\LoadsTaxRates;
use Tests\Concerns\RefreshesSchema;

uses(RefreshesSchema::class, LoadsTaxRates::class);

/**
 * HUMAN-QUEUE #73: a számlázási futás az adómotoron keresztül írja az adót a
 * bizonylatra. Eddig minden sorra beégetett nulla került.
 */
beforeEach(function () {
    $this->context = app(TenantContext::class);
    $this->catalogue = app(Catalogue::class);
    $this->subscriptions = app(Subscriptions::class);
    $this->customers = app(Customers::class);
    $this->run = app(BillingRun::class);

    $this->tenant = Tenant::create(['slug' => 'alpha', 'name' => 'Alpha Kft.', 'timezone' => 'Europe/Budapest']);
    $this->context->bind($this->tenant->id, Mode::Test);

    $this->huf = new Currency('HUF', 0);

    $plan = $this->catalogue->createPlan('ventstudio', 'pro', 'Pro');

    $pro = $this->catalogue->draftVersion($plan->id);
    $this->catalogue->addPrice($pro->id, $this->huf, 'month', PricingModel::Flat, Money::of(31_000, $this->huf));
    $this->catalogue->publish($pro->id);

    $business = $this->catalogue->draftVersion($plan->id);
    $this->catalogue->addPrice($business->id, $this->huf, 'month', PricingModel::Flat, Money::of(62_000, $this->huf));
    $this->catalogue->publish($business->id);

    $this->pro = $pro->id;
    $this->business = $business->id;

    Carbon::setTestNow(Carbon::parse('2026-03-01T00:00:00', 'Europe/Budapest'));
});

afterEach(fn () => Carbon::setTestNow());

function taxed_customer(string $name, ?string $country, ?array $taxIdentity = null): string
{
    $customers = app(Customers::class);
    $id = $customers->create($name)->id;

    if ($country === null) {
        return $id;
    }

    $address = $customers->setBillingAddress($id, $country, '1011', 'Budapest', 'Fő utca 1.');
    $identity = $taxIdentity === null ? null : $customers->setTaxIdentity($id, $taxIdentity[0], $taxIdentity[1], $country);
    $customers->setBillingProfile($id, 'HUF', $address, $identity);

    return $id;
}

function taxed_subscription(string $customerId, string $version): string
{
    $subscription = test()->subscriptions->create($customerId, $version, 'HUF');
    test()->subscriptions->transition($subscription->id, SubscriptionState::Active, 'fizetve');

    return $subscription->id;
}

function taxed_sweep(string $moment): int
{
    Carbon::setTestNow(Carbon::parse($moment, 'Europe/Budapest'));

    return test()->run->execute(Carbon::now());
}

function document_of(string $subscriptionId): object
{
    return DB::table('billing_documents')->where('subscription_id', $subscriptionId)->first();
}

function line_taxes_of(string $documentId): array
{
    return DB::table('billing_document_lines')
        ->where('billing_document_id', $documentId)
        ->orderBy('line_number')
        ->pluck('tax_amount_minor')
        ->map(fn ($v): int => (int) $v)
        ->all();
}

it('belföldi vevőnél a 27%-os kulcs kerül a bizonylatra, és a döntés rögzül', function () {
    $rate = $this->loadTaxRate('HU', 'standard', 2700);
    $subscription = taxed_subscription(taxed_customer('Kovács Bt.', 'HU'), $this->pro);

    expect(taxed_sweep('2026-04-01T00:05:00'))->toBe(1);

    $document = document_of($subscription);

    expect((int) $document->subtotal_minor)->toBe(31_000)
        ->and((int) $document->tax_minor)->toBe(8_370)
        ->and((int) $document->total_minor)->toBe(39_370)
        ->and($document->tax_review_reason)->toBeNull()
        ->and(line_taxes_of($document->id))->toBe([8_370]);

    expect(DB::table('billing_document_lines')->where('billing_document_id', $document->id)->value('tax_rate_id'))->toBe($rate);

    $determination = DB::table('tax_determinations')->where('billing_document_id', $document->id)->first();

    expect($determination->treatment)->toBe('domestic')
        ->and((int) $determination->rate_bps)->toBe(2_700)
        ->and($determination->tax_rate_id)->toBe($rate);
});

it('számlázási cím nélkül a bizonylat adó nélkül, felülvizsgálatra vár — és döntés nem rögzül', function () {
    $this->loadTaxRate('HU', 'standard', 2700);
    $subscription = taxed_subscription(taxed_customer('Cím Nélküli Kft.', null), $this->pro);

    expect(taxed_sweep('2026-04-01T00:05:00'))->toBe(1);

    $document = document_of($subscription);

    expect($document->status)->toBe('draft')
        ->and((int) $document->tax_minor)->toBe(0)
        ->and($document->tax_review_reason)->toBe('insufficient_evidence')
        ->and(DB::table('tax_determinations')->where('billing_document_id', $document->id)->exists())->toBeFalse();
});

it('betöltött kulcs nélkül a motor elutasít, és a bizonylat felülvizsgálatra vár', function () {
    $subscription = taxed_subscription(taxed_customer('Kovács Bt.', 'HU'), $this->pro);

    expect(taxed_sweep('2026-04-01T00:05:00'))->toBe(1);

    expect(document_of($subscription)->tax_review_reason)->toBe('no_rate');
});

it('a harmadik országbeli FOGYASZTÓ önbevallása ÖNMAGÁBAN már nem elég — felülvizsgálatra megy', function () {
    // Tulajdonosi döntés (#46, újranyitva és szűkítve 2026-10-01): a vevőtől
    // FÜGGETLEN bizonyíték nélkül (kártya- vagy IP-ország) egy EU-n kívüli
    // fogyasztó számlázási címe önmagában nem ad 0%-ot — a bizonylat
    // felülvizsgálatra megy, nem áll adó nélkül csendben.
    $subscription = taxed_subscription(taxed_customer('Jane Smith', 'US'), $this->pro);

    taxed_sweep('2026-04-01T00:05:00');

    $document = document_of($subscription);

    expect((int) $document->tax_minor)->toBe(0)
        ->and($document->tax_review_reason)->toBe('insufficient_evidence')
        ->and(DB::table('tax_determinations')->where('billing_document_id', $document->id)->exists())->toBeFalse();
});

it('a harmadik országbeli fogyasztó a MEGBÍZÁS országával (független bizonyíték) mégis 0%-on áll', function () {
    // Ugyanaz a vevő, de egy elfogadott megbízással: a megbízás országa a
    // kérés országa, nem a számlázási cím (specifikáció 21.4) — tehát a
    // vevőtől FÜGGETLEN jelzés. Ha egyezik az önbevallott országgal, a
    // bizonylat outside_scope-ra fut, nem elbírálásra.
    $customerId = taxed_customer('Jane Smith', 'US');
    $payments = app(Payments::class);
    $method = $payments->storePaymentMethod($customerId, 'pm_teszt', 'visa', '4242');
    $payments->acceptMandate($method->id, 'v1', 'I agree.', 'US');
    $subscription = taxed_subscription($customerId, $this->pro);

    taxed_sweep('2026-04-01T00:05:00');

    $document = document_of($subscription);

    expect((int) $document->tax_minor)->toBe(0)
        ->and($document->tax_review_reason)->toBeNull()
        ->and(DB::table('tax_determinations')->where('billing_document_id', $document->id)->value('treatment'))->toBe('outside_scope');
});

it('uniós fogyasztónál egy bizonyíték kevés; a megbízás országa a második', function () {
    $this->loadTaxRate('DE', 'standard', 1900);
    $this->loadTaxRate('HU', 'standard', 2700);

    $alone = taxed_subscription(taxed_customer('Müller', 'DE'), $this->pro);

    $withMandate = taxed_customer('Schmidt', 'DE');
    $payments = app(Payments::class);
    $method = $payments->storePaymentMethod($withMandate, 'pm_teszt', 'visa', '4242');
    $payments->acceptMandate($method->id, 'v1', 'Hozzájárulok.', 'DE');
    $second = taxed_subscription($withMandate, $this->pro);

    taxed_sweep('2026-04-01T00:05:00');

    expect(document_of($alone)->tax_review_reason)->toBe('insufficient_evidence');

    $document = document_of($second);

    expect($document->tax_review_reason)->toBeNull()
        ->and((int) $document->tax_minor)->toBe(5_890)
        ->and(DB::table('tax_determinations')->where('billing_document_id', $document->id)->value('treatment'))->toBe('oss');
});

it('arányosításnál az adó EGYSZER kerekedik a nettóra, és a sorok adója bitre kiadja', function () {
    // 31 000 − 16 000 + 32 000 = 47 000 → 12 690.
    $this->loadTaxRate('HU', 'standard', 2700);
    $subscription = taxed_subscription(taxed_customer('Kovács Bt.', 'HU'), $this->pro);

    Carbon::setTestNow(Carbon::parse('2026-03-16T00:00:00', 'Europe/Budapest'));
    $this->subscriptions->changeNow($subscription, $this->business, ChangeReason::CustomerRequest);

    taxed_sweep('2026-04-01T00:05:00');

    $document = document_of($subscription);
    $taxes = line_taxes_of($document->id);

    expect((int) $document->tax_minor)->toBe(12_690)
        ->and(array_sum($taxes))->toBe(12_690)
        ->and($taxes)->toBe([8_370, -4_320, 8_640]);
});

it('ha a bizonylat sorai más-más kulcs alá esnek, ember dönt', function () {
    // Kulcsváltás a periódus közepén: az alapdíj adópontja március 1., a
    // terhelésé március 16. Egy kulcsot választani bármelyik helyett hamis
    // állítás lenne a másik sorról.
    $this->loadTaxRate('HU', 'standard', 2700, '2020-01-01', '2026-03-15');
    $this->loadTaxRate('HU', 'standard', 2500, '2026-03-16');
    $subscription = taxed_subscription(taxed_customer('Kovács Bt.', 'HU'), $this->pro);

    Carbon::setTestNow(Carbon::parse('2026-03-16T00:00:00', 'Europe/Budapest'));
    $this->subscriptions->changeNow($subscription, $this->business, ChangeReason::CustomerRequest);

    taxed_sweep('2026-04-01T00:05:00');

    $document = document_of($subscription);

    expect($document->tax_review_reason)->toBe('rate_changed_within_document')
        ->and((int) $document->tax_minor)->toBe(0);
});

it('az adópont a bérlő naptári napja, nem az UTC-é', function () {
    // Budapesti éjfél UTC-ben még az előző nap 23:00-ja. Az UTC-dátum a
    // február 28-i kulcsot kérdezné, ami itt nincs is.
    $this->loadTaxRate('HU', 'standard', 2700, '2026-03-01');
    $subscription = taxed_subscription(taxed_customer('Kovács Bt.', 'HU'), $this->pro);

    taxed_sweep('2026-04-01T00:05:00');

    expect(document_of($subscription)->tax_review_reason)->toBeNull()
        ->and((int) document_of($subscription)->tax_minor)->toBe(8_370);
});

it('felülvizsgálatra váró bizonylat nem véglegesíthető', function () {
    $subscription = taxed_subscription(taxed_customer('Cím Nélküli Kft.', null), $this->pro);

    taxed_sweep('2026-04-01T00:05:00');

    expect(fn () => app(BillingDocuments::class)->finalize(document_of($subscription)->id))
        ->toThrow(InvalidArgumentException::class, 'tax review');
});

it('a kulcsot arra a napra kérdezi, amit a számla teljesítési napként kiír — egysoros bizonylaton is', function () {
    // Második reviewer, PR #63 (B1): az alapdíj adópontja az időszak ELSŐ
    // napja, a számla viszont az időszak UTOLSÓ napját írja ki. Kulcsváltás a
    // kettő között: régen a régi kulcs került a számlára, az új napjával.
    $this->loadTaxRate('HU', 'standard', 2700, '2020-01-01', '2026-03-15');
    $this->loadTaxRate('HU', 'standard', 2500, '2026-03-16');
    $subscription = taxed_subscription(taxed_customer('Kovács Bt.', 'HU'), $this->pro);

    taxed_sweep('2026-04-01T00:05:00');

    expect(document_of($subscription)->tax_review_reason)->toBe('rate_changed_within_document');
});

it('a sor napjára hiányzó kulcs „no_rate", nem kulcsváltás', function () {
    $this->loadTaxRate('HU', 'standard', 2700, '2026-03-20');
    $subscription = taxed_subscription(taxed_customer('Kovács Bt.', 'HU'), $this->pro);

    taxed_sweep('2026-04-01T00:05:00');

    expect(document_of($subscription)->tax_review_reason)->toBe('no_rate');
});

it('a magyar adószám belföldi címmel belföldi üzleti vevő, 27%-kal', function () {
    $this->loadTaxRate('HU', 'standard', 2700);
    $subscription = taxed_subscription(taxed_customer('Adószámos Kft.', 'HU', ['hu_tax_number', '12345678-2-42']), $this->pro);

    taxed_sweep('2026-04-01T00:05:00');

    $document = document_of($subscription);
    $determination = DB::table('tax_determinations')->where('billing_document_id', $document->id)->first();

    expect((int) $document->tax_minor)->toBe(8_370)
        ->and($determination->treatment)->toBe('domestic')
        // A számlázási cím bizonyíték, nem puszta nyilatkozat.
        ->and($determination->grounds)->toBe('evidence');
});

it('a nem közösségi formátumú azonosító másik tagállamban felülvizsgálatra megy', function () {
    $this->loadTaxRate('DE', 'standard', 1900);
    $subscription = taxed_subscription(taxed_customer('Müller GmbH', 'DE', ['de_steuernummer', '123/456/78901']), $this->pro);

    taxed_sweep('2026-04-01T00:05:00');

    expect(document_of($subscription)->tax_review_reason)->toBe('invalid_tax_identity');
});

it('a magyar adószám külföldi címmel felülvizsgálatra megy, nem OSS', function () {
    // Régen: isBusiness=true, vatNumber=null → OSS AT 20%: egy adóalany
    // fogyasztóként, 27% helyett 20%-kal.
    $this->loadTaxRate('AT', 'standard', 2000);
    $customers = app(Customers::class);
    $id = $customers->create('Határon Kft.')->id;
    $address = $customers->setBillingAddress($id, 'AT', '1010', 'Wien', 'Ring 1');
    $identity = $customers->setTaxIdentity($id, 'hu_tax_number', '12345678-2-42', 'HU');
    $customers->setBillingProfile($id, 'HUF', $address, $identity);
    $subscription = taxed_subscription($id, $this->pro);

    taxed_sweep('2026-04-01T00:05:00');

    expect(document_of($subscription)->tax_review_reason)->toBe('invalid_tax_identity');
});

it('az Unión kívüli cég ELLENŐRIZETLEN, nem közösségi azonosítóval MÁR NEM áll — felülvizsgálatra megy', function () {
    // B1 (PR #104 második review, 2026-10-02): az `ein` itt rögzített, de soha
    // senki nem erősítette meg — `setTaxIdentity()` ezt szándékosan
    // ellenőrzés nélkül teszi (specifikáció 11.3). Egy ellenőrizetlen üzleti
    // azonosító is csak a vevő szava, és a #46 döntése szerint egy puszta
    // nyilatkozat EU-n kívül sem ad 0%-ot többé — se fogyasztónak, se annak,
    // aki üzletinek vallja magát anélkül, hogy bárki ezt megerősítette volna.
    $subscription = taxed_subscription(taxed_customer('Acme Inc.', 'US', ['ein', '12-3456789']), $this->pro);

    taxed_sweep('2026-04-01T00:05:00');

    $document = document_of($subscription);

    expect((int) $document->tax_minor)->toBe(0)
        ->and($document->tax_review_reason)->toBe('insufficient_evidence')
        ->and(DB::table('tax_determinations')->where('billing_document_id', $document->id)->exists())->toBeFalse();
});

it('az Unión kívüli cég ELLENŐRZÖTT azonosítóval viszont outside_scope-ra áll, bizonyíték nélkül is', function () {
    // Ugyanaz a cég, de valaki (a jövőbeli, specifikáció 11.3 szerinti
    // megerősítő aktus) megerősítette az azonosítót — és pont ERRE az
    // országra, nem csak valamelyikre. A `validated_at`-et ma semmi nem
    // állítja élesben (az az aktus még nincs megépítve); ez a teszt azt méri,
    // amit a Tax modul a `validated_at`-ből kiolvas, a kézi beállítás a jövőbeli
    // megerősítő lépés helyén áll.
    $customers = app(Customers::class);
    $customerId = $customers->create('Acme Inc.')->id;
    $address = $customers->setBillingAddress($customerId, 'US', '10001', 'New York', '1 Main St');
    $identityId = $customers->setTaxIdentity($customerId, 'ein', '12-3456789', 'US');
    $customers->setBillingProfile($customerId, 'HUF', $address, $identityId);

    DB::table('tax_identities')->where('id', $identityId)->update(['validated_at' => now()]);

    $subscription = taxed_subscription($customerId, $this->pro);

    taxed_sweep('2026-04-01T00:05:00');

    $document = document_of($subscription);

    expect($document->tax_review_reason)->toBeNull()
        ->and(DB::table('tax_determinations')->where('billing_document_id', $document->id)->value('treatment'))->toBe('outside_scope');
});

it('a VIES-ben megerősített uniós adószám fordított adózás, nulla adóval és kulcs nélküli sorral', function () {
    app()->instance(Vies::class, new class implements Vies
    {
        public function check(string $vatNumber): ViesOutcome
        {
            if ($vatNumber !== 'DE123456789') {
                throw ViesUnavailable::because('ez a dublőr csak egy számot ismer');
            }

            $id = (string) Str::uuid();
            DB::table('vies_checks')->insert([
                'id' => $id, 'tenant_id' => app(TenantContext::class)->id(), 'vat_number' => $vatNumber,
                'country' => VatNumber::parse($vatNumber)->country(), 'requested_at' => Carbon::now(),
                'valid' => true, 'consultation_number' => 'WAPI-TESZT', 'created_at' => Carbon::now(), 'updated_at' => Carbon::now(),
            ]);

            return new ViesOutcome(true, Carbon::now(), 'WAPI-TESZT', $id);
        }
    });
    // Everything that captured the old one: the engine and the run are
    // resolved once and kept.
    app()->forgetInstance(TaxEngine::class);
    app()->forgetInstance(BillingRun::class);
    $this->run = app(BillingRun::class);

    $subscription = taxed_subscription(taxed_customer('Müller GmbH', 'DE', ['eu_vat', 'DE123456789']), $this->pro);

    taxed_sweep('2026-04-01T00:05:00');

    $document = document_of($subscription);

    expect($document->tax_review_reason)->toBeNull()
        ->and((int) $document->tax_minor)->toBe(0)
        ->and(DB::table('tax_determinations')->where('billing_document_id', $document->id)->value('treatment'))->toBe('reverse_charge')
        ->and(DB::table('billing_document_lines')->where('billing_document_id', $document->id)->value('tax_rate_id'))->toBeNull();
});

it('az adatbázis sem enged felülvizsgálatra váró bizonylatot nyitottá tenni', function () {
    $subscription = taxed_subscription(taxed_customer('Cím Nélküli Kft.', null), $this->pro);

    taxed_sweep('2026-04-01T00:05:00');

    expect(fn () => DB::table('billing_documents')->where('id', document_of($subscription)->id)
        ->update(['status' => 'open', 'finalized_at' => now()]))
        ->toThrow(QueryException::class, 'billing_documents_tax_review_only_on_draft');
});

it('a véglegesítés megtagadja, ha a sorok adója nem adja ki a fejet', function () {
    $this->loadTaxRate('HU', 'standard', 2700);
    $subscription = taxed_subscription(taxed_customer('Kovács Bt.', 'HU'), $this->pro);

    taxed_sweep('2026-04-01T00:05:00');

    $document = document_of($subscription);
    DB::table('billing_document_lines')->where('billing_document_id', $document->id)->update(['tax_amount_minor' => 8_369]);

    expect(fn () => app(BillingDocuments::class)->finalize($document->id))
        ->toThrow(InvalidArgumentException::class, 'its lines carry 8369');
});

it('az eldöntött adójú bizonylat véglegesíthető, és a fej adója megy ki', function () {
    $this->loadTaxRate('HU', 'standard', 2700);
    $subscription = taxed_subscription(taxed_customer('Kovács Bt.', 'HU'), $this->pro);

    taxed_sweep('2026-04-01T00:05:00');

    $ref = app(BillingDocuments::class)->finalize(document_of($subscription)->id);

    expect($ref->tax->amountMinor)->toBe(8_370)
        ->and($ref->total->amountMinor)->toBe(39_370);
});

it('ELŐRE számlázva a kulcs a KIÁLLÍTÁS napjáé — a periódus végi kulcsváltás nem viszi elbírálásra (#119 d)', function () {
    // Tulajdonosi döntés (2026-10-15, B4): az előre kiállított számla
    // teljesítési napja a kiállítás napja. A kulcsot is arra a napra kell
    // kérdezni, amit a számla kiír — a periódus vége itt nem a teljesítés.
    config()->set('ventpay.billing.timing', 'advance');
    $this->loadTaxRate('HU', 'standard', 2700, '2020-01-01', '2026-03-15');
    $this->loadTaxRate('HU', 'standard', 2500, '2026-03-16');
    $subscription = taxed_subscription(taxed_customer('Kovács Bt.', 'HU'), $this->pro);

    taxed_sweep('2026-03-01T00:05:00');

    $document = document_of($subscription);

    expect($document)->not->toBeNull()
        ->and($document->tax_review_reason)->toBeNull()
        ->and((int) $document->tax_minor)->toBe(8_370);
});
