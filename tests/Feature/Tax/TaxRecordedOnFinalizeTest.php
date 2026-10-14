<?php

declare(strict_types=1);

use App\Modules\Platform\Domain\Contracts\TenantContext;
use App\Modules\Platform\Domain\Money\Currency;
use App\Modules\Platform\Domain\Money\Money;
use App\Modules\Platform\Domain\Tenancy\Mode;
use App\Modules\Platform\Infrastructure\Eloquent\Tenant;
use App\Modules\Tax\Domain\Contracts\TaxDeterminations;
use App\Modules\Tax\Domain\Contracts\TaxEngine;
use App\Modules\Tax\Domain\DecisionGrounds;
use App\Modules\Tax\Domain\Evidence;
use App\Modules\Tax\Domain\EvidenceKind;
use App\Modules\Tax\Domain\ReviewReason;
use App\Modules\Tax\Domain\TaxContext;
use App\Modules\Tax\Domain\TaxDecision;
use App\Modules\Tax\Domain\TaxTreatment;
use Illuminate\Database\QueryException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Concerns\CreatesBillingDocuments;
use Tests\Concerns\LoadsTaxRates;
use Tests\Concerns\RefreshesSchema;

uses(RefreshesSchema::class, LoadsTaxRates::class, CreatesBillingDocuments::class);

/**
 * Specifikáció 11: a döntés a véglegesítéskor RÖGZÜL, és onnantól nem számolódik
 * újra. A tizennégy tiltás egyike szerint nyílt dokumentumon utólag adót
 * újraszámolni tilos — egy kulcsváltozás nem írhatja át, mit mondott egy már
 * kiállított bizonylat.
 */
beforeEach(function () {
    $this->context = app(TenantContext::class);
    $this->tenant = Tenant::create(['slug' => 'alpha', 'name' => 'Alpha', 'timezone' => 'Europe/Budapest']);
    $this->context->bind($this->tenant->id, Mode::Test);

    Carbon::setTestNow(Carbon::parse('2026-04-10T09:00:00Z'));

    $this->determinations = app(TaxDeterminations::class);

    // Egyszer, a beforeEach-ben: a kizárási kényszer miatt két azonos ablakú
    // sor nem létezhet, tehát egy hívásonként töltő helper ÖNMAGÁVAL ütközne —
    // és a teszt akkor a rossz kényszert mérné.
    $this->atRate = recorded_tax_rate('AT', 'standard', 2_000);
    $this->huRate = recorded_tax_rate('HU', 'standard', 2_700);
});

afterEach(fn () => Carbon::setTestNow());

/**
 * Saját néven, nem a döntési fa tesztjének helperét használva: a Pest minden
 * tesztfájlt EGY folyamatba tölt, tehát egy másik fájl globális függvénye
 * véletlenül elérhető — és a fájl önmagában futtatva elhasal. Két fájl közti
 * ilyen kapcsolat akkor derül ki, amikor valaki az egyiket átnevezi.
 */
function recorded_tax_rate(string $country, string $kind, int $bps): string
{
    return test()->loadTaxRate($country, $kind, $bps);
}

/**
 * A rögzítő teszteléséhez elég alak — de csak OSS-re és elbírálásra használjuk.
 * Fordított adózást `grounds: Evidence`-szel a motor sosem ad (az mindig
 * megerősített számon áll), és egy fixtúra, ami ilyet tanít, rossz alakot
 * rögzít a következő olvasóban.
 */
function recorded_decision(TaxTreatment $treatment, ?string $rateId, int $bps): TaxDecision
{
    return new TaxDecision(
        treatment: $treatment,
        placeOfSupply: $treatment === TaxTreatment::ManualReview ? null : 'AT',
        taxRateId: $rateId,
        rateBps: $bps,
        taxAmount: Money::of($bps === 0 ? 0 : 2_000, new Currency('EUR', 2)),
        evidence: [
            new Evidence(EvidenceKind::BillingAddress, 'AT'),
            new Evidence(EvidenceKind::IpCountry, 'AT'),
        ],
        grounds: $treatment === TaxTreatment::ManualReview ? null : DecisionGrounds::Evidence,
        reviewReason: $treatment === TaxTreatment::ManualReview ? ReviewReason::ContradictingEvidence : null,
    );
}

it('a döntés és MINDEN bizonyítéka egy sorban rögzül', function () {
    // VALÓDI bizonylattal: az oszlop idegen kulccsal kötött, tehát egy találomra
    // vett uuid nem is menne be. A régi tesztek pont ilyet adtak, és emiatt nem
    // vette észre senki, hogy ez a hivatkozás horgonyzatlan volt.
    $documentId = $this->createBillingDocument($this->tenant->id);

    $id = $this->determinations->record($documentId, recorded_decision(TaxTreatment::Oss, $this->atRate, 2_000));

    /** @var object{treatment: string, place_of_supply: string, tax_rate_id: string, rate_bps: int} $row */
    $row = DB::table('tax_determinations')->where('id', $id)->first();

    expect($row->treatment)->toBe('oss')
        ->and($row->place_of_supply)->toBe('AT')
        ->and($row->tax_rate_id)->toBe($this->atRate)
        ->and((int) $row->rate_bps)->toBe(2_000);

    // A bizonyítékok a döntés mellett állnak: az „miért ezt az országot"
    // kérdésre egy év múlva ez a válasz.
    expect(DB::table('tax_evidences')->where('tax_determination_id', $id)->pluck('kind')->all())
        ->toEqualCanonicalizing(['billing_address', 'ip_country']);
});

it('a rögzített döntést nem lehet átírni vagy törölni', function () {
    $rateId = $this->atRate;
    $id = $this->determinations->record(null, recorded_decision(TaxTreatment::Oss, $rateId, 2_000));

    // A sor létezésének ellenőrzése ELŐRE: a Postgresben egy elbukott utasítás
    // megmérgezi a tranzakciót, tehát az elutasítás UTÁN minden további
    // lekérdezés 25P02-vel hasal el — és az úgy nézne ki, mintha a sor tűnt
    // volna el.
    expect(DB::table('tax_determinations')->where('id', $id)->exists())->toBeTrue();

    // Mindkettő beágyazott tranzakcióban, ami a Postgresben mentőpont: így az
    // elbukott utasítás oda áll vissza, nem a teszt külső tranzakcióját viszi.
    expect(fn () => DB::transaction(fn () => DB::update('update tax_determinations set rate_bps = 0')))
        ->toThrow(QueryException::class)
        ->and(fn () => DB::transaction(fn () => DB::delete('delete from tax_determinations')))
        ->toThrow(QueryException::class);

    expect(DB::table('tax_determinations')->where('id', $id)->exists())->toBeTrue();
});

/**
 * A beszúrás mentőpontban: a Postgresben egy elbukott utasítás megmérgezi a
 * tranzakciót, tehát egy teszten belüli MÁSODIK próba 25P02-vel hasalna el — és
 * akkor a második állítás nem a saját kényszerét mérné, hanem az elsőét.
 *
 * @param  array<string, mixed>  $row
 */
function insert_determination(array $row): void
{
    DB::transaction(fn () => DB::table('tax_determinations')->insert($row));
}

/**
 * Egy MINDEN MÁS szempontból érvényes sor, amiből egyetlen dolgot rontunk el.
 *
 * Ez a különbség a „van teszt" és a „a teszt bizonyít valamit" között. Két
 * kényszert egyszerre sértve mindkettő kivehető a sémából zöld CI mellett,
 * mert a másik felfogja — és pontosan így fordult elő négy kényszerrel.
 * Az állítás ezért a kényszer NEVÉRE is illeszkedik, nem csak a kivétel
 * típusára: a következő takarás így nem maradhat észrevétlen.
 *
 * @param  array<string, mixed>  $overrides
 * @return array<string, mixed>
 */
function valid_determination_row(string $tenantId, array $overrides = []): array
{
    return array_merge([
        'id' => (string) Str::uuid(),
        'tenant_id' => $tenantId,
        'billing_document_id' => (string) Str::uuid(),
        'treatment' => 'oss',
        'place_of_supply' => 'AT',
        // Egyszer töltve: a kizárási kényszer miatt két azonos ablakú AT sor
        // nem létezhet, tehát a helper hívásonkénti betöltése ÖNMAGÁVAL
        // ütközne — és a teszt akkor a rossz kényszert mérné.
        'tax_rate_id' => test()->atRate,
        'rate_bps' => 2_000,
        'vies_check_id' => null,
        'reference' => 'oss',
        'review_reason' => null,
        'grounds' => 'evidence',
        'decided_at' => now(),
        'created_at' => now(),
        'updated_at' => now(),
    ], $overrides);
}

it('adót számoló döntés NEM állhat kulcs-hivatkozás nélkül', function () {
    // A DB kényszere, nem az alkalmazásé: egy adatmigráció vagy egy konzolszkript
    // különben olyan sort hagyna, ami adót állít, de nem mondja meg, mi alapján.
    expect(fn () => insert_determination(
        valid_determination_row($this->tenant->id, ['tax_rate_id' => null])
    ))->toThrow(QueryException::class, 'tax_determinations_rate_cited');
});

it('teljesítési helyet állító döntés az ALAP megnevezése nélkül sem', function () {
    expect(fn () => insert_determination(
        valid_determination_row($this->tenant->id, ['grounds' => null])
    ))->toThrow(QueryException::class, 'tax_determinations_grounds_present');
});

it('ismeretlen ALAP, ELBÁNÁS vagy OK sem kerülhet a sorba', function () {
    expect(fn () => insert_determination(
        valid_determination_row($this->tenant->id, ['grounds' => 'jozan_esz'])
    ))->toThrow(QueryException::class, 'tax_determinations_grounds_allowed')
        ->and(fn () => insert_determination(
            valid_determination_row($this->tenant->id, ['treatment' => 'kedvezmenyes'])
        ))->toThrow(QueryException::class, 'tax_determinations_treatment_allowed')
        ->and(fn () => insert_determination(valid_determination_row($this->tenant->id, [
            'treatment' => 'manual_review',
            'place_of_supply' => null,
            'tax_rate_id' => null,
            'rate_bps' => 0,
            'grounds' => null,
            'review_reason' => 'mert',
        ])))->toThrow(QueryException::class, 'tax_determinations_reason_allowed');
});

it('emberi elbírálás NEM hordozhat teljesítési helyet vagy kulcsot', function () {
    // Ez a kényszer a „ne a legvalószínűbbet válaszd" szabály adatbázis-oldali
    // fele: egy elbírálásra váró sor, amiben mégis ott egy ország, előbb-utóbb
    // úgy olvasódik, mint a válasz.
    expect(fn () => insert_determination(valid_determination_row($this->tenant->id, [
        'treatment' => 'manual_review',
        'tax_rate_id' => null,
        'rate_bps' => 0,
        'grounds' => null,
        'review_reason' => 'contradicting_evidence',
    ])))->toThrow(QueryException::class, 'tax_determinations_review_undecided');
});

it('elbírálás OK nélkül, és döntés OK-kal máshol mint OSS-en, sem', function () {
    // A #44 utólagos helyesbítés-keresése ezen a jelölésen áll: ha bármely
    // döntött elbánás felveheti, a jelölés nem jelent egy dolgot.
    expect(fn () => insert_determination(valid_determination_row($this->tenant->id, [
        'treatment' => 'manual_review',
        'place_of_supply' => null,
        'tax_rate_id' => null,
        'rate_bps' => 0,
        'grounds' => null,
        'review_reason' => null,
    ])))->toThrow(QueryException::class, 'tax_determinations_reason_matches_treatment')
        ->and(fn () => insert_determination(valid_determination_row($this->tenant->id, [
            'treatment' => 'domestic',
            'place_of_supply' => 'HU',
            'tax_rate_id' => test()->huRate,
            'rate_bps' => 2_700,
            'grounds' => 'domestic_vat_number',
            'review_reason' => 'verification_unavailable',
        ])))->toThrow(QueryException::class, 'tax_determinations_reason_matches_treatment');
});

it('a bizonyíték oszlopa nyers IP-t nem fogad el — a DB sem', function () {
    // Az `Evidence` konstruktora már zárja; ez az az eset, amikor valaki
    // megkerüli a value objectet. A tizennégy tiltás nem a hívó fegyelmén áll.
    $rateId = $this->atRate;
    $id = $this->determinations->record(null, recorded_decision(TaxTreatment::Oss, $rateId, 2_000));

    expect(fn () => DB::table('tax_evidences')->insert([
        'id' => (string) Str::uuid(),
        'tenant_id' => $this->tenant->id,
        'tax_determination_id' => $id,
        'kind' => 'ip_country',
        'country' => '203.0.113.7',
        'created_at' => now(),
        'updated_at' => now(),
    ]))->toThrow(QueryException::class);
});

it('a fordított adózás nulla kulccsal, kulcs-hivatkozás nélkül rögzül', function () {
    // A valódi alakjában: megerősített adószámra hivatkozva, mert a motor csak
    // úgy ad fordított adózást.
    $checkId = (string) Str::uuid();

    DB::table('vies_checks')->insert([
        'id' => $checkId, 'tenant_id' => $this->tenant->id, 'vat_number' => 'AT123456789',
        'country' => 'AT', 'requested_at' => now(), 'valid' => true,
        'consultation_number' => 'WAPI-X', 'created_at' => now(), 'updated_at' => now(),
    ]);

    $id = $this->determinations->record(null, new TaxDecision(
        treatment: TaxTreatment::ReverseCharge,
        placeOfSupply: 'AT',
        taxRateId: null,
        rateBps: 0,
        taxAmount: Money::of(0, new Currency('EUR', 2)),
        evidence: [new Evidence(EvidenceKind::BillingAddress, 'AT')],
        viesCheckId: $checkId,
        grounds: DecisionGrounds::VerifiedVatNumber,
    ));

    /** @var object{treatment: string, rate_bps: int, reference: string} $row */
    $row = DB::table('tax_determinations')->where('id', $id)->first();

    expect($row->treatment)->toBe('reverse_charge')
        ->and((int) $row->rate_bps)->toBe(0)
        ->and($row->reference)->toBe('reverse charge');
});

it('egy bizonylatra CSAK EGY döntés állhat', function () {
    // A tábla append-only, tehát egy második döntést nem lehetne összeegyeztetni
    // az elsővel: mindkettő állna, és semmi nem mondaná meg, melyikkel számlázott
    // a bizonylat. Ha az adónak változnia kell, a bizonylat sztornózódik és
    // újra kiáll — így működik minden más javítás is ebben a rendszerben.
    $documentId = $this->createBillingDocument($this->tenant->id);

    $this->determinations->record($documentId, recorded_decision(TaxTreatment::Oss, $this->atRate, 2_000));

    expect(fn () => $this->determinations->record(
        $documentId,
        recorded_decision(TaxTreatment::Oss, $this->atRate, 2_000),
    ))->toThrow(QueryException::class, 'tax_determinations_one_per_document');
});

it('NEM LÉTEZŐ bizonylatra nem rögzíthető döntés', function () {
    // Ez volt a horgonyzatlan szem: minden teszt találomra vett uuid-t adott,
    // tehát semmi nem vette észre. Egy olyan bizonylatot hivatkozó adódöntés,
    // amit senki nem talál meg, tárgy nélküli.
    expect(fn () => $this->determinations->record(
        (string) Str::uuid(),
        recorded_decision(TaxTreatment::Oss, $this->atRate, 2_000),
    ))->toThrow(QueryException::class, 'tax_determinations_document_same_tenant');
});

it('teljesítési helyet állító döntés bizonyíték NÉLKÜL nem rögzíthető', function () {
    // Egy sor, ami országot nevez meg és nincs mögötte semmi, pont az, amit egy
    // adóellenőrzés válaszként olvas. A motor ilyet nem gyárt — előbb elutasít
    // —, de ez nem a tábla tulajdonsága, csak a motoré.
    $rateId = $this->atRate;

    $decision = new TaxDecision(
        treatment: TaxTreatment::Oss,
        placeOfSupply: 'AT',
        taxRateId: $rateId,
        rateBps: 2_000,
        taxAmount: Money::of(2_000, new Currency('EUR', 2)),
        evidence: [],
        // Bizonyítékra hivatkozik, de nincs bizonyíték. A `grounds` épp azt
        // teszi ellenőrizhetővé, amit a rögzítő korábban találgatott.
        grounds: DecisionGrounds::Evidence,
    );

    expect(fn () => $this->determinations->record(null, $decision))
        ->toThrow(LogicException::class);

    expect(DB::table('tax_determinations')->count())->toBe(0);
});

it('a NULLA kulcsú tétel hivatkozhat kulcssorra — a kényszer nem zárja ki', function () {
    // A spec 11.4 `zero` kulcsneme valódi sor, forrásmegjelöléssel, ahol épp a
    // hivatkozás a lényeg. Egy bikondicionális kényszer ezt kizárná.
    $zeroRate = recorded_tax_rate('AT', 'zero', 0);

    $id = $this->determinations->record(null, new TaxDecision(
        treatment: TaxTreatment::Oss,
        placeOfSupply: 'AT',
        taxRateId: $zeroRate,
        rateBps: 0,
        taxAmount: Money::of(0, new Currency('EUR', 2)),
        evidence: [new Evidence(EvidenceKind::BillingAddress, 'AT')],
        grounds: DecisionGrounds::Evidence,
    ));

    expect(DB::table('tax_determinations')->where('id', $id)->value('tax_rate_id'))->toBe($zeroRate);
});

it('a döntés AUDITSORT hagy — a „ki" kérdésre is van válasz', function () {
    // `.claude/rules/venture-platform.md`: minden domain-írás auditba. A Tax
    // modul egyetlen sort sem írt, pedig épp az ő sorait olvassa egy
    // adóellenőrzés. A tábla append-only és bérlőre szűrt — az a „mit" és a
    // „kié"; a „ki" erre a sorra tartozik.
    $id = $this->determinations->record(
        $this->createBillingDocument($this->tenant->id),
        recorded_decision(TaxTreatment::Oss, $this->atRate, 2_000),
    );

    /** @var object{action: string, resource_id: string, changes: string} $row */
    $row = DB::table('audit_logs')->where('resource_type', 'tax_determination')->first();

    expect($row->action)->toBe('tax.determined')
        ->and($row->resource_id)->toBe($id);

    /** @var array<string, mixed> $changes */
    $changes = json_decode((string) $row->changes, true);

    expect($changes['treatment'])->toBe('oss')
        ->and($changes['place_of_supply'])->toBe('AT')
        ->and($changes['grounds'])->toBe('evidence');

    // POZITÍV halmazállítás, nem „nincs benne ez a sztring". Az előző változat
    // olyan döntést mért, aminek nem is volt ellenőrzése — tehát a keresett
    // adószám sehol nem létezett abban a tesztben, és az állítás a kód BÁRMELY
    // viselkedése mellett igaz volt. Egy új kulcs így nem csúszhat be.
    expect(array_keys($changes))->toEqualCanonicalizing([
        'billing_document_id', 'treatment', 'place_of_supply', 'rate_bps', 'grounds', 'review_reason',
    ]);
});

it('az auditsor akkor sem hordoz adószámot, ha a döntés ELLENŐRZÉSRE hivatkozik', function () {
    // Itt már létezik az adószám a rendszerben, tehát az állítás mérni is tud.
    // Egyéni vállalkozónál a közösségi adószám személyes azonosító (#47), a
    // nyers IP pedig a tizennégy tiltás egyike — egyik sem kerülhet abba a
    // sorba, ami épp azért van, hogy sokáig megmaradjon.
    $checkId = (string) Str::uuid();

    DB::table('vies_checks')->insert([
        'id' => $checkId, 'tenant_id' => $this->tenant->id, 'vat_number' => 'AT987654321',
        'country' => 'AT', 'requested_at' => now(), 'valid' => true,
        'consultation_number' => 'WAPI-TESZT', 'created_at' => now(), 'updated_at' => now(),
    ]);

    app(TaxDeterminations::class)->record($this->createBillingDocument($this->tenant->id), new TaxDecision(
        treatment: TaxTreatment::ReverseCharge,
        placeOfSupply: 'AT',
        taxRateId: null,
        rateBps: 0,
        taxAmount: Money::of(0, new Currency('EUR', 2)),
        evidence: [new Evidence(EvidenceKind::BillingAddress, 'AT')],
        viesCheckId: $checkId,
        grounds: DecisionGrounds::VerifiedVatNumber,
    ));

    $audited = (string) DB::table('audit_logs')->where('resource_type', 'tax_determination')->value('changes');

    expect($audited)->not->toContain('987654321')
        ->and($audited)->not->toContain('AT987')
        ->and($audited)->not->toContain('203.0.113')
        // És a kulcshalmaz itt is zárt.
        ->and(array_keys((array) json_decode($audited, true)))->toEqualCanonicalizing([
            'billing_document_id', 'treatment', 'place_of_supply', 'rate_bps', 'grounds', 'review_reason',
        ]);
});

it('a vevő szavára alapozott döntés TÉNYLEG rögzíthető — motortól a sorig', function () {
    // A `customer_declaration` egész írási útja mérés nélkül volt: minden
    // állítás az in-memory döntésobjektumon állt, sort soha nem írt. Ha a
    // séma CHECK-listájából kimaradna ez az érték, MINDEN bizonyíték nélküli
    // belföldi számla — épp az az eset, amiért a #46 megszületett — a
    // beszúrásnál halna el, és a CI nem venné észre.
    $decision = app(TaxEngine::class)->determine(new TaxContext(
        customerCountry: 'HU',
        isBusiness: false,
        vatNumber: null,
        evidence: [],
        amount: Money::of(10_000, new Currency('HUF', 0)),
        suppliedOn: '2026-04-10',
    ));

    expect($decision->grounds)->toBe(DecisionGrounds::CustomerDeclaration);

    $id = $this->determinations->record($this->createBillingDocument($this->tenant->id, 'HUF'), $decision);

    expect(DB::table('tax_determinations')->where('id', $id)->value('grounds'))
        ->toBe('customer_declaration');
});

it('de MÁS tagállamra hivatkozva nem — ott a bizonyíték-szabály köt', function () {
    // A rögzítő `inUnion()` ága eddig nulla százalékos fedettségű volt.
    expect(fn () => $this->determinations->record(null, new TaxDecision(
        treatment: TaxTreatment::Oss,
        placeOfSupply: 'AT',
        taxRateId: $this->atRate,
        rateBps: 2_000,
        taxAmount: Money::of(2_000, new Currency('EUR', 2)),
        evidence: [],
        grounds: DecisionGrounds::CustomerDeclaration,
    )))->toThrow(LogicException::class);
});

it('EU-n kívülre viszont igen — ott nincs EU-ÁFA', function () {
    $id = $this->determinations->record(null, new TaxDecision(
        treatment: TaxTreatment::OutsideScope,
        placeOfSupply: 'US',
        taxRateId: null,
        rateBps: 0,
        taxAmount: Money::of(0, new Currency('EUR', 2)),
        evidence: [],
        grounds: DecisionGrounds::CustomerDeclaration,
    ));

    expect(DB::table('tax_determinations')->where('id', $id)->value('place_of_supply'))->toBe('US');
});

it('a rögzítő a KONFIGURÁLT honos országot olvassa, nem egy beégetettet', function () {
    // Egyetlen teszt sem futtatta nem-HU honos országgal.
    config()->set('ventpay.tax.home_country', 'AT');

    $id = $this->determinations->record(null, new TaxDecision(
        treatment: TaxTreatment::Domestic,
        placeOfSupply: 'AT',
        taxRateId: $this->atRate,
        rateBps: 2_000,
        taxAmount: Money::of(2_000, new Currency('EUR', 2)),
        evidence: [],
        grounds: DecisionGrounds::CustomerDeclaration,
    ));

    expect(DB::table('tax_determinations')->where('id', $id)->value('grounds'))
        ->toBe('customer_declaration');

    // És a régi honos ország mostantól elutasítva.
    expect(fn () => $this->determinations->record(null, new TaxDecision(
        treatment: TaxTreatment::Domestic,
        placeOfSupply: 'HU',
        taxRateId: $this->huRate,
        rateBps: 2_700,
        taxAmount: Money::of(2_700, new Currency('HUF', 0)),
        evidence: [],
        grounds: DecisionGrounds::CustomerDeclaration,
    )))->toThrow(LogicException::class);
});
