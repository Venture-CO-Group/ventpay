<?php

declare(strict_types=1);

use App\Modules\Platform\Domain\Contracts\TenantContext;
use App\Modules\Platform\Domain\Money\Currency;
use App\Modules\Platform\Domain\Money\Money;
use App\Modules\Platform\Domain\Tenancy\Mode;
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
    $this->context->bind($this->tenant->id, Mode::Test);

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
    bool $businessVerified = false,
    ?string $vatNumber = null,
) {
    $evidence = array_map(
        fn (array $spec): Evidence => new Evidence($spec[0], $spec[1]),
        $evidenceSpecs,
    );

    $decision = $this->engine->determine(new TaxContext(
        customerCountry: $country,
        isBusiness: $business,
        vatNumber: $vatNumber,
        evidence: $evidence,
        amount: Money::of(10_000, new Currency('EUR', 2)),
        suppliedOn: '2026-04-10',
        businessIdentityVerified: $businessVerified,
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
    'EU-n KÍVÜLI fogyasztó, az IP-ország ELLENTMOND — elbírálás, mint eddig' => [
        'US', false, [
            [EvidenceKind::BillingAddress, 'US'],
            [EvidenceKind::IpCountry, 'DE'],
        ], TaxTreatment::ManualReview, ReviewReason::ContradictingEvidence, null,
    ],
    // Tulajdonosi döntés (2026-10-15): belföldön és az Unión kívül a kártya
    // országa CSAK MEGERŐSÍTŐ — ahol egyezik, számít, ahol nem, nem számít,
    // de ellentmondásnak sem. Itt tehát nem ellentmondás, hanem kevés: a cím
    // egyedül nem független.
    'EU-n KÍVÜLI fogyasztó, ELTÉRŐ, NEM uniós kártya-ország a cím mellett — ÚJ: nem ellentmondás, de kevés' => [
        'US', false, [
            [EvidenceKind::BillingAddress, 'US'],
            [EvidenceKind::PaymentMethodCountry, 'GB'],
        ], TaxTreatment::ManualReview, ReviewReason::InsufficientEvidence, null,
    ],
    // A12 security review: az Unióba mutató kártya az Unión kívüli állításnál
    // ELLENTMONDÁS marad — VPN és begépelt cím mögött ez lehet az egyetlen igaz
    // jel, és elfogadva nulla ÁFA menne egy uniós fogyasztóra.
    'EU-n KÍVÜLI fogyasztó, egyező IP, UNIÓS kártya — ellentmondás marad' => [
        'US', false, [
            [EvidenceKind::BillingAddress, 'US'],
            [EvidenceKind::IpCountry, 'US'],
            [EvidenceKind::PaymentMethodCountry, 'DE'],
        ], TaxTreatment::ManualReview, ReviewReason::ContradictingEvidence, null,
    ],
    'EU-n KÍVÜLI fogyasztó, ELTÉRŐ kártya-ország, EGYEZŐ IP-ország — ÚJ: áll' => [
        'US', false, [
            [EvidenceKind::BillingAddress, 'US'],
            [EvidenceKind::IpCountry, 'US'],
            [EvidenceKind::PaymentMethodCountry, 'GB'],
        ], TaxTreatment::OutsideScope, null, DecisionGrounds::Evidence,
    ],

    'belföldi fogyasztó, KÜLFÖLDI kibocsátású kártya (Revolut) — ÚJ: nem ellentmondás, áll' => [
        'HU', false, [
            [EvidenceKind::BillingAddress, 'HU'],
            [EvidenceKind::PaymentMethodCountry, 'LT'],
        ], TaxTreatment::Domestic, null, DecisionGrounds::Evidence,
    ],
    'belföldi fogyasztó, CSAK az eltérő kártya-ország — ÚJ: áll, a vevő szavára' => [
        'HU', false, [[EvidenceKind::PaymentMethodCountry, 'IE']], TaxTreatment::Domestic, null, DecisionGrounds::CustomerDeclaration,
    ],
    'belföldi fogyasztó, ELTÉRŐ IP-ország — a lazítás csak a kártyáé, elbírálás' => [
        'HU', false, [
            [EvidenceKind::BillingAddress, 'HU'],
            [EvidenceKind::IpCountry, 'DE'],
        ], TaxTreatment::ManualReview, ReviewReason::ContradictingEvidence, null,
    ],
    'határon átnyúló UNIÓS fogyasztó, ELTÉRŐ kártya + egyező IP — a kártya ITT ellentmondás marad' => [
        'AT', false, [
            [EvidenceKind::BillingAddress, 'AT'],
            [EvidenceKind::IpCountry, 'AT'],
            [EvidenceKind::PaymentMethodCountry, 'LT'],
        ], TaxTreatment::ManualReview, ReviewReason::ContradictingEvidence, null,
    ],

    'EU-n KÍVÜLI ÜZLETI vevő, ELLENŐRZÖTT azonosítóval, bizonyíték nélkül — B2B változatlan' => [
        'US', true, [], TaxTreatment::OutsideScope, null, DecisionGrounds::CustomerDeclaration, true,
    ],
    'EU-n KÍVÜLI ÜZLETI vevő, ELLENŐRZÖTT azonosítóval, ELLENTMONDÓ bizonyítékkal — a KÖVETKEZETESSÉG B2B-re is köt' => [
        'US', true, [
            [EvidenceKind::BillingAddress, 'US'],
            [EvidenceKind::IpCountry, 'DE'],
        ], TaxTreatment::ManualReview, ReviewReason::ContradictingEvidence, null, true,
    ],
    'EU-n KÍVÜLI ÜZLETI vevő, ELLENŐRZÖTT azonosítóval, ELTÉRŐ, nem uniós kártya-országgal — ÚJ: csak megerősítő, áll' => [
        'US', true, [
            [EvidenceKind::BillingAddress, 'US'],
            [EvidenceKind::PaymentMethodCountry, 'CA'],
        ], TaxTreatment::OutsideScope, null, DecisionGrounds::Evidence, true,
    ],
    'EU-n KÍVÜLI ÜZLETI vevő, ELLENŐRZÖTT azonosítóval, UNIÓS kártyával — ellentmondás marad' => [
        'US', true, [
            [EvidenceKind::BillingAddress, 'US'],
            [EvidenceKind::PaymentMethodCountry, 'DE'],
        ], TaxTreatment::ManualReview, ReviewReason::ContradictingEvidence, null, true,
    ],

    // B1 (PR #104 security review, 2026-10-02): egy ELLENŐRIZETLEN üzleti
    // azonosító is csak a vevő önbevallása — a #46 szűkítése ezért rá is köt.
    'EU-n KÍVÜLI ÜZLETI vevő, ELLENŐRIZETLEN azonosítóval, csak a számlázási cím — ÚJ: elbírálásra megy' => [
        'US', true, [[EvidenceKind::BillingAddress, 'US']], TaxTreatment::ManualReview, ReviewReason::InsufficientEvidence, null, false,
    ],
    'EU-n KÍVÜLI ÜZLETI vevő, ELLENŐRIZETLEN azonosítóval, bizonyíték nélkül — ÚJ: elbírálásra megy' => [
        'US', true, [], TaxTreatment::ManualReview, ReviewReason::InsufficientEvidence, null, false,
    ],
    'EU-n KÍVÜLI ÜZLETI vevő, ELLENŐRIZETLEN azonosítóval, FÜGGETLEN bizonyítékkal — áll, mint egy fogyasztó' => [
        'US', true, [
            [EvidenceKind::BillingAddress, 'US'],
            [EvidenceKind::PaymentMethodCountry, 'US'],
        ], TaxTreatment::OutsideScope, null, DecisionGrounds::Evidence, false,
    ],
    // Egy EU-alakú adószám nem uniós címmel: a szám formailag rendben, de az
    // ország nem egyezik — ez sem ad mentességet ellenőrzés nélkül.
    'EU-ALAKÚ adószám, NEM EU-s címmel, ELLENŐRIZETLEN — ÚJ: elbírálásra megy' => [
        'US', true, [[EvidenceKind::BillingAddress, 'US']], TaxTreatment::ManualReview, ReviewReason::InsufficientEvidence, null, false, 'DE123456789',
    ],

    // SHOULD (PR #104 review): a független bizonyíték ALLOWLIST, nem denylist
    // — a telefon-ország (és bármely jövőbeli fajta) nem számít, amíg valaki
    // külön nem dönt úgy.
    'EU-n KÍVÜLI fogyasztó, CSAK telefon-ország — nem független (allowlist), elbírálásra megy' => [
        'US', false, [[EvidenceKind::PhoneCountry, 'US']], TaxTreatment::ManualReview, ReviewReason::InsufficientEvidence, null,
    ],

    // NIT (PR #104 review) volt: két független bizonyíték egymásnak
    // ellentmondva elbírálásra ment. A 2026-10-15-i döntés óta az Unión kívül
    // az eltérő kártya-ország nem ellentmondás — az IP-ország dönt.
    'EU-n KÍVÜLI fogyasztó, egyező IP, ELTÉRŐ kártya — ÚJ: az IP dönt, áll' => [
        'US', false, [
            [EvidenceKind::IpCountry, 'US'],
            [EvidenceKind::PaymentMethodCountry, 'CA'],
        ], TaxTreatment::OutsideScope, null, DecisionGrounds::Evidence,
    ],
    // A cím ellentmond, miközben a FÜGGETLEN bizonyíték egyezik — ez sem áll:
    // a következetesség-ellenőrzés a teljes bizonyíték-listát nézi, nem csak a
    // független részét.
    'EU-n KÍVÜLI fogyasztó, a CÍM ellentmond, a FÜGGETLEN bizonyíték egyezik — mégis elbírálás' => [
        'US', false, [
            [EvidenceKind::BillingAddress, 'CA'],
            [EvidenceKind::IpCountry, 'US'],
        ], TaxTreatment::ManualReview, ReviewReason::ContradictingEvidence, null,
    ],
]);
