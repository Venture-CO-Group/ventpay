<?php

declare(strict_types=1);

use App\Modules\Platform\Domain\Contracts\TenantContext;
use App\Modules\Platform\Domain\Money\Currency;
use App\Modules\Platform\Domain\Money\Money;
use App\Modules\Platform\Infrastructure\Eloquent\Tenant;
use App\Modules\Tax\Domain\Contracts\TaxEngine;
use App\Modules\Tax\Domain\DecisionGrounds;
use App\Modules\Tax\Domain\Evidence;
use App\Modules\Tax\Domain\EvidenceKind;
use App\Modules\Tax\Domain\ReviewReason;
use App\Modules\Tax\Domain\TaxContext;
use App\Modules\Tax\Domain\TaxTreatment;
use Illuminate\Support\Carbon;
use Tests\Concerns\LoadsTaxRates;
use Tests\Concerns\RefreshesSchema;

uses(RefreshesSchema::class, LoadsTaxRates::class);

/**
 * TÁBLÁZAT-VEZÉRELT teszt az ország × bizonyíték-készlet mátrixon
 * (HUMAN-QUEUE #46, tulajdonosi döntés 2026-10-01).
 *
 * Ez mérnöki keret, nem adótanács (HUMAN-QUEUE #4). A mátrix célja annak
 * bizonyítása, hogy a szűkítés PONTOSAN ott köt, ahol a döntés mondja — a
 * határon átnyúló uniós szabály és a belföldi/üzleti ág változatlan marad, és
 * sehol nem keveredik a kettő.
 *
 * A bizonyíték-készlet a datasetben [kind, country] párok listája, NEM kész
 * `Evidence` objektum: egy Pest `->with()` tömb a fájl betöltésekor épül fel,
 * az alkalmazás konténere előtt — és az `Evidence` konstruktora (a
 * `CountryCode`-on keresztül) a `Config` fasádot hívja. Objektumként adva a
 * dataset sosem futna le, hanem néma `DatasetMissing` hibát adna.
 */
beforeEach(function () {
    $this->context = app(TenantContext::class);
    $this->tenant = Tenant::create(['slug' => 'alpha', 'name' => 'Alpha', 'timezone' => 'Europe/Budapest']);
    $this->context->bind($this->tenant->id);

    Carbon::setTestNow(Carbon::parse('2026-04-10T09:00:00Z'));

    $this->loadTaxRate('HU', 'standard', 2_700);
    $this->loadTaxRate('AT', 'standard', 2_000);

    $this->engine = app(TaxEngine::class);
});

afterEach(fn () => Carbon::setTestNow());

it('EVIDENCE MÁTRIX: ország × bizonyíték-készlet → elbánás, ok és alap', function (
    string $country,
    bool $business,
    array $evidenceSpecs,
    TaxTreatment $expectedTreatment,
    ?ReviewReason $expectedReason,
    ?DecisionGrounds $expectedGrounds,
) {
    $evidence = array_map(
        fn (array $spec): Evidence => new Evidence($spec[0], $spec[1]),
        $evidenceSpecs,
    );

    $decision = $this->engine->determine(new TaxContext(
        customerCountry: $country,
        isBusiness: $business,
        vatNumber: null,
        evidence: $evidence,
        amount: Money::of(10_000, new Currency('EUR', 2)),
        suppliedOn: '2026-04-10',
    ));

    expect($decision->treatment)->toBe($expectedTreatment)
        ->and($decision->reviewReason)->toBe($expectedReason)
        ->and($decision->grounds)->toBe($expectedGrounds);
})->with([
    'belföldi fogyasztó, bizonyíték nélkül — a vevő szavára, változatlan' => [
        'HU', false, [], TaxTreatment::Domestic, null, DecisionGrounds::CustomerDeclaration,
    ],
    'belföldi fogyasztó, EGYEZŐ számlázási cím — bizonyíték, változatlan' => [
        'HU', false, [[EvidenceKind::BillingAddress, 'HU']], TaxTreatment::Domestic, null, DecisionGrounds::Evidence,
    ],

    'határon átnyúló UNIÓS fogyasztó, EGY bizonyíték kevés — változatlan' => [
        'AT', false, [[EvidenceKind::BillingAddress, 'AT']], TaxTreatment::ManualReview, ReviewReason::InsufficientEvidence, null,
    ],
    'határon átnyúló UNIÓS fogyasztó, KÉT EGYEZŐ bizonyíték dönt — változatlan' => [
        'AT', false, [
            [EvidenceKind::BillingAddress, 'AT'],
            [EvidenceKind::PaymentMethodCountry, 'AT'],
        ], TaxTreatment::Oss, null, DecisionGrounds::Evidence,
    ],
    'határon átnyúló UNIÓS fogyasztó, ELLENTMONDÓ bizonyíték — elbírálás, változatlan' => [
        'AT', false, [
            [EvidenceKind::BillingAddress, 'AT'],
            [EvidenceKind::PaymentMethodCountry, 'DE'],
        ], TaxTreatment::ManualReview, ReviewReason::ContradictingEvidence, null,
    ],

    'EU-n KÍVÜLI fogyasztó, bizonyíték NÉLKÜL — ÚJ: elbírálásra megy' => [
        'US', false, [], TaxTreatment::ManualReview, ReviewReason::InsufficientEvidence, null,
    ],
    'EU-n KÍVÜLI fogyasztó, CSAK a számlázási cím — ÚJ: nem független, elbírálásra megy' => [
        'US', false, [[EvidenceKind::BillingAddress, 'US']], TaxTreatment::ManualReview, ReviewReason::InsufficientEvidence, null,
    ],
    'EU-n KÍVÜLI fogyasztó, FÜGGETLEN bizonyíték (kártya-ország) a cím MELLETT — ÚJ: áll' => [
        'US', false, [
            [EvidenceKind::BillingAddress, 'US'],
            [EvidenceKind::PaymentMethodCountry, 'US'],
        ], TaxTreatment::OutsideScope, null, DecisionGrounds::Evidence,
    ],
    'EU-n KÍVÜLI fogyasztó, FÜGGETLEN bizonyíték (IP-ország) ÖNMAGÁBAN — ÚJ: áll' => [
        'US', false, [[EvidenceKind::IpCountry, 'US']], TaxTreatment::OutsideScope, null, DecisionGrounds::Evidence,
    ],
    'EU-n KÍVÜLI fogyasztó, FÜGGETLEN bizonyíték ELLENTMOND — elbírálás, mint eddig' => [
        'US', false, [
            [EvidenceKind::BillingAddress, 'US'],
            [EvidenceKind::PaymentMethodCountry, 'DE'],
        ], TaxTreatment::ManualReview, ReviewReason::ContradictingEvidence, null,
    ],

    'EU-n KÍVÜLI ÜZLETI vevő, bizonyíték nélkül — B2B változatlan, a #46 nem köti' => [
        'US', true, [], TaxTreatment::OutsideScope, null, DecisionGrounds::CustomerDeclaration,
    ],
    'EU-n KÍVÜLI ÜZLETI vevő, ELLENTMONDÓ bizonyítékkal — a KÖVETKEZETESSÉG B2B-re is köt' => [
        'US', true, [
            [EvidenceKind::BillingAddress, 'US'],
            [EvidenceKind::PaymentMethodCountry, 'DE'],
        ], TaxTreatment::ManualReview, ReviewReason::ContradictingEvidence, null,
    ],
]);
