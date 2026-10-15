<?php

declare(strict_types=1);

use App\Modules\Platform\Domain\Contracts\TenantContext;
use App\Modules\Platform\Domain\Money\Currency;
use App\Modules\Platform\Domain\Money\Money;
use App\Modules\Platform\Domain\Tenancy\Mode;
use App\Modules\Platform\Infrastructure\Eloquent\Tenant;
use App\Modules\Tax\Domain\Contracts\TaxDeterminations;
use App\Modules\Tax\Domain\Contracts\TaxEngine;
use App\Modules\Tax\Domain\Contracts\Vies;
use App\Modules\Tax\Domain\DecisionGrounds;
use App\Modules\Tax\Domain\Evidence;
use App\Modules\Tax\Domain\EvidenceKind;
use App\Modules\Tax\Domain\ReviewReason;
use App\Modules\Tax\Domain\TaxContext;
use App\Modules\Tax\Domain\TaxTreatment;
use App\Modules\Tax\Domain\UndeterminableTax;
use App\Modules\Tax\Domain\VatNumber;
use App\Modules\Tax\Domain\ViesOutcome;
use App\Modules\Tax\Domain\ViesUnavailable;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;
use Tests\Concerns\LoadsTaxRates;
use Tests\Concerns\RefreshesSchema;

uses(RefreshesSchema::class, LoadsTaxRates::class);

/**
 * Specifikáció 11.1, a döntési fa MINDEN ága.
 *
 * Ez a fájl mérnöki keretet mér, nem adótanácsot (HUMAN-QUEUE #4). Épp ezért
 * minden ág külön teszt: ha egy szabály adótanácsadói megerősítés után
 * változik, pontosan látszik, melyik állítás dől meg vele.
 */
beforeEach(function () {
    $this->context = app(TenantContext::class);
    $this->tenant = Tenant::create(['slug' => 'alpha', 'name' => 'Alpha', 'timezone' => 'Europe/Budapest']);
    $this->context->bind($this->tenant->id, Mode::Test);

    Carbon::setTestNow(Carbon::parse('2026-04-10T09:00:00Z'));

    $this->engine = app(TaxEngine::class);
});

afterEach(fn () => Carbon::setTestNow());

function tax_rate(string $country, string $kind, int $bps, string $from = '2020-01-01', ?string $to = null): string
{
    return test()->loadTaxRate($country, $kind, $bps, $from, $to);
}

/**
 * A stubbed verification service.
 *
 * Stubbed rather than faked over HTTP, because these tests are about the
 * decision TREE: routing the answer through a SOAP fixture would make every
 * branch depend on the adapter's parsing, and a change there would fail
 * fourteen tests that have nothing to do with it.
 */
function vies_says(string $vatNumber, bool $valid, ?string $traderName = null): void
{
    app()->instance(Vies::class, new class($vatNumber, $valid, $traderName) implements Vies
    {
        public function __construct(private string $number, private bool $valid, private ?string $traderName = null) {}

        public function check(string $vatNumber): ViesOutcome
        {
            if ($vatNumber !== $this->number) {
                throw ViesUnavailable::because('this stub only knows '.$this->number);
            }

            // Valódi sort ír, mint az éles adapter. Kitalált azonosítót adva a
            // döntés egy nem létező ellenőrzésre hivatkozna — amit az idegen
            // kulcs helyesen elutasít, és amit ez a stub korábban elfedett.
            $id = (string) Str::uuid();

            DB::table('vies_checks')->insert([
                'id' => $id,
                'tenant_id' => app(TenantContext::class)->id(),
                'vat_number' => $this->number,
                'country' => VatNumber::parse($this->number)->country(),
                'requested_at' => Carbon::now(),
                'valid' => $this->valid,
                'consultation_number' => 'WAPI-TESZT',
                'created_at' => Carbon::now(),
                'updated_at' => Carbon::now(),
            ]);

            return new ViesOutcome($this->valid, Carbon::now(), 'WAPI-TESZT', $id, traderName: $this->traderName);
        }
    });

    app()->forgetInstance(TaxEngine::class);
    test()->engine = app(TaxEngine::class);
}

function vies_is_down(): void
{
    app()->instance(Vies::class, new class implements Vies
    {
        public function check(string $vatNumber): ViesOutcome
        {
            throw ViesUnavailable::because('a teszt szerint nem válaszol');
        }
    });

    app()->forgetInstance(TaxEngine::class);
    test()->engine = app(TaxEngine::class);
}

/**
 * A `null` bizonyíték „nem adtam meg, használd az alapértelmezett kettőt", az
 * üres tömb „SZÁNDÉKOSAN nulla". A két eset korábban összemosódott, és ezzel a
 * nulla bizonyítékos ág soha nem futott le egyetlen tesztben sem — pont az,
 * amit a review körkörösnek talált.
 *
 * @param  list<Evidence>|null  $evidence
 */
function tax_context(
    string $country,
    bool $business = false,
    ?string $vatNumber = null,
    ?array $evidence = null,
    bool $businessVerified = false,
    ?string $buyerName = null,
): TaxContext {
    return new TaxContext(
        customerCountry: $country,
        isBusiness: $business,
        vatNumber: $vatNumber,
        evidence: $evidence ?? [
            new Evidence(EvidenceKind::BillingAddress, $country),
            new Evidence(EvidenceKind::PaymentMethodCountry, $country),
        ],
        amount: Money::of(10_000, new Currency('EUR', 2)),
        suppliedOn: '2026-04-10',
        businessIdentityVerified: $businessVerified,
        buyerName: $buyerName,
    );
}

it('EU-n kívüli vevő: nincs EU ÁFA, outside scope hivatkozással', function () {
    tax_rate('HU', 'standard', 2_700);

    $decision = $this->engine->determine(tax_context('US'));

    expect($decision->treatment)->toBe(TaxTreatment::OutsideScope)
        ->and($decision->rateBps)->toBe(0)
        ->and($decision->taxAmount->amountMinor)->toBe(0)
        ->and($decision->taxRateId)->toBeNull()
        ->and($decision->reference())->toBe('outside scope');
});

it('EU B2B érvényes VIES: fordított adózás, 0%, reverse charge hivatkozással', function () {
    tax_rate('HU', 'standard', 2_700);
    tax_rate('DE', 'standard', 1_900);

    vies_says('DE123456789', valid: true);

    $decision = $this->engine->determine(tax_context('DE', business: true, vatNumber: 'DE123456789'));

    expect($decision->treatment)->toBe(TaxTreatment::ReverseCharge)
        ->and($decision->rateBps)->toBe(0)
        ->and($decision->taxAmount->amountMinor)->toBe(0)
        ->and($decision->reference())->toBe('reverse charge');
});

it('EU B2B érvényes VIES, de MÁS cég nevén: kézi elbírálás, nem 0% (#75)', function (?string $reported, string $billing, TaxTreatment $expected) {
    tax_rate('HU', 'standard', 2_700);
    tax_rate('DE', 'standard', 1_900);

    vies_says('DE123456789', valid: true, traderName: $reported);

    $decision = $this->engine->determine(tax_context('DE', business: true, vatNumber: 'DE123456789', buyerName: $billing));

    expect($decision->treatment)->toBe($expected);

    if ($expected === TaxTreatment::ManualReview) {
        expect($decision->reviewReason)->toBe(ReviewReason::ViesNameMismatch);
    }
})->with([
    'ugyanaz a cég, más írásmóddal' => ['BEISPIEL GMBH', 'Beispiel GmbH.', TaxTreatment::ReverseCharge],
    'ugyanaz, ékezettel és jogi formával' => ['MÜLLER & SÖHNE KG', 'Muller & Sohne', TaxTreatment::ReverseCharge],
    'a tagállam nem adja meg a nevet' => [null, 'Beispiel GmbH', TaxTreatment::ReverseCharge],
    'egy egészen más cég' => ['GROSSHANDEL NORD GMBH', 'Kovács János', TaxTreatment::ManualReview],
    'részben más név' => ['BEISPIEL TECHNIK GMBH', 'Beispiel Handel GmbH', TaxTreatment::ManualReview],
]);

it('EU B2B ÉRVÉNYTELEN VIES: B2C-ként kezelve, a vevő tagállamának kulcsával', function () {
    // Nem hiba és nem elutasítás: a spec 11.1 szerint az érvénytelen közösségi
    // adószámú üzleti vevő ugyanúgy fogyasztó, mint aki nem is adott meg egyet.
    tax_rate('HU', 'standard', 2_700);
    $de = tax_rate('DE', 'standard', 1_900);

    vies_says('DE999999999', valid: false);

    $decision = $this->engine->determine(tax_context('DE', business: true, vatNumber: 'DE999999999'));

    expect($decision->treatment)->toBe(TaxTreatment::Oss)
        ->and($decision->rateBps)->toBe(1_900)
        ->and($decision->taxRateId)->toBe($de)
        ->and($decision->taxAmount->amountMinor)->toBe(1_900);
});

it('EU B2C más tagállam: a VEVŐ tagállamának kulcsa, OSS jelöléssel', function () {
    tax_rate('HU', 'standard', 2_700);
    $at = tax_rate('AT', 'standard', 2_000);

    $decision = $this->engine->determine(tax_context('AT'));

    expect($decision->treatment)->toBe(TaxTreatment::Oss)
        ->and($decision->rateBps)->toBe(2_000)
        ->and($decision->taxRateId)->toBe($at)
        ->and($decision->placeOfSupply)->toBe('AT')
        ->and($decision->taxAmount->amountMinor)->toBe(2_000);
});

it('belföldi B2C: magyar kulcs, belföldi ÁFA', function () {
    $hu = tax_rate('HU', 'standard', 2_700);

    $decision = $this->engine->determine(tax_context('HU'));

    expect($decision->treatment)->toBe(TaxTreatment::Domestic)
        ->and($decision->rateBps)->toBe(2_700)
        ->and($decision->taxRateId)->toBe($hu)
        ->and($decision->taxAmount->amountMinor)->toBe(2_700);
});

it('belföldi B2B: magyar kulcs, NEM fordított adózás', function () {
    // A fordított adózás határon átnyúló; belföldön a magyar ÁFA áll, akkor is,
    // ha a vevőnek érvényes közösségi adószáma van.
    $hu = tax_rate('HU', 'standard', 2_700);

    vies_says('HU12345678', valid: true);

    $decision = $this->engine->determine(tax_context('HU', business: true, vatNumber: 'HU12345678'));

    expect($decision->treatment)->toBe(TaxTreatment::Domestic)
        ->and($decision->taxRateId)->toBe($hu);
});

it('az adókulcs SOHA nincs kódba égetve — kulcs nélkül nem talál ki egyet', function () {
    // A tizennégy tiltás egyike. Kulcs hiányában a válasz elutasítás, nem egy
    // „szokásos" 27%: egy kitalált kulcsú számla adóhatóság felé tett állítás.
    expect(fn () => $this->engine->determine(tax_context('AT')))
        ->toThrow(UndeterminableTax::class);
});

it('ellentmondó bizonyítékoknál emberi elbírálás, NEM a legvalószínűbb ország', function () {
    tax_rate('HU', 'standard', 2_700);
    tax_rate('AT', 'standard', 2_000);
    tax_rate('DE', 'standard', 1_900);

    $decision = $this->engine->determine(tax_context('AT', evidence: [
        new Evidence(EvidenceKind::BillingAddress, 'AT'),
        new Evidence(EvidenceKind::PaymentMethodCountry, 'DE'),
    ]));

    expect($decision->treatment)->toBe(TaxTreatment::ManualReview)
        ->and($decision->taxRateId)->toBeNull()
        // Kettő közül a „valószínűbb" választása pont az a döntés, amit nem
        // szabad gépre bízni: a különbség egy adóhatóság felé tett állítás.
        ->and($decision->placeOfSupply)->toBeNull();
});

it('B2C-nél KÉT bizonyíték kell — egy nem elég', function () {
    tax_rate('AT', 'standard', 2_000);

    $decision = $this->engine->determine(tax_context('AT', evidence: [
        new Evidence(EvidenceKind::BillingAddress, 'AT'),
    ]));

    expect($decision->treatment)->toBe(TaxTreatment::ManualReview);
});

it('B2B-nél a VIES a bizonyíték, nem kell kettő', function () {
    // A fordított adózásnál a vevő helyét az érvényes közösségi adószám
    // azonosítja; a két bizonyíték a fogyasztói ügylet szabálya.
    tax_rate('HU', 'standard', 2_700);

    vies_says('DE123456789', valid: true);

    $decision = $this->engine->determine(tax_context('DE', business: true, vatNumber: 'DE123456789', evidence: [
        new Evidence(EvidenceKind::BillingAddress, 'DE'),
    ]));

    expect($decision->treatment)->toBe(TaxTreatment::ReverseCharge);
});

it('a bizonyítékok között NINCS nyers IP — csak országkód', function () {
    // A tizennégy tiltás: nyers IP sehol. Az `Evidence` konstruktora ezt
    // szerkezetileg zárja, nem csak a hívó fegyelmére bízza.
    expect(fn () => new Evidence(EvidenceKind::IpCountry, '203.0.113.7'))
        ->toThrow(InvalidArgumentException::class);
});

it('a kulcsváltozás a régi bizonylatot nem írja át — a teljesítés napja dönt', function () {
    // A `tax_rates` append-only: kulcsváltozás új sor. A bizonylat a konkrét
    // sort hivatkozza, tehát visszamenőleg rekonstruálható, mivel számoltunk.
    $old = tax_rate('HU', 'standard', 2_700, from: '2020-01-01', to: '2026-06-30');
    $new = tax_rate('HU', 'standard', 2_500, from: '2026-07-01');

    $before = $this->engine->determine(tax_context('HU'));

    expect($before->taxRateId)->toBe($old)->and($before->rateBps)->toBe(2_700);

    $after = $this->engine->determine(new TaxContext(
        customerCountry: 'HU',
        isBusiness: false,
        vatNumber: null,
        evidence: [
            new Evidence(EvidenceKind::BillingAddress, 'HU'),
            new Evidence(EvidenceKind::PaymentMethodCountry, 'HU'),
        ],
        amount: Money::of(10_000, new Currency('EUR', 2)),
        suppliedOn: '2026-08-01',
    ));

    expect($after->taxRateId)->toBe($new)->and($after->rateBps)->toBe(2_500);
});

it('a döntési fa a KONFIGURÁCIÓBÓL jön, nem a kódból', function () {
    // HUMAN-QUEUE #4: a szabályok adótanácsadói megerősítést igényelnek. Ha
    // egy megerősítés mást mond, az konfigurációs változás legyen, ne kódé.
    tax_rate('HU', 'standard', 2_700);
    tax_rate('NO', 'standard', 2_500);

    expect($this->engine->determine(tax_context('NO'))->treatment)->toBe(TaxTreatment::OutsideScope);

    // Norvégia az EU-tagállamok listájára véve — a kód egy sorát sem érintve.
    config()->set('ventpay.tax.eu_member_states', [...config('ventpay.tax.eu_member_states'), 'NO']);

    expect(app(TaxEngine::class)->determine(tax_context('NO'))->treatment)->toBe(TaxTreatment::Oss);
});

it('ismeretlen alakú országkódra nem dönt', function () {
    expect(fn () => $this->engine->determine(tax_context('Magyarorszag')))
        ->toThrow(InvalidArgumentException::class);
});

it('a VIES KIMARADÁSA nem érvénytelenség — emberi elbírálásra megy', function () {
    // A kettő összemosása egy kimaradás hosszáig MINDEN fordított adózású
    // vevőnek ÁFÁ-t számláz, és mindegyik számlát utólag helyesbíteni kell.
    // A `vies_unavailable_treatment` alapértéke ezért `manual_review`
    // (HUMAN-QUEUE #44): a hibás adóügyi állítás drágább, mint a késedelem.
    tax_rate('HU', 'standard', 2_700);
    tax_rate('DE', 'standard', 1_900);

    vies_is_down();

    $decision = $this->engine->determine(tax_context('DE', business: true, vatNumber: 'DE123456789'));

    expect($decision->treatment)->toBe(TaxTreatment::ManualReview)
        ->and($decision->taxAmount->amountMinor)->toBe(0)
        ->and($decision->taxRateId)->toBeNull();
});

it('a kimaradás kezelése KONFIGURÁCIÓ, nem kód — B2C-re állítva az OSS ág fut', function () {
    tax_rate('HU', 'standard', 2_700);
    $de = tax_rate('DE', 'standard', 1_900);

    config()->set('ventpay.tax.vies_unavailable_treatment', 'oss');
    vies_is_down();

    $decision = $this->engine->determine(tax_context('DE', business: true, vatNumber: 'DE123456789'));

    expect($decision->treatment)->toBe(TaxTreatment::Oss)
        ->and($decision->taxRateId)->toBe($de)
        // És NEM hivatkozik ellenőrzésre, ami nem történt meg.
        ->and($decision->viesCheckId)->toBeNull();
});

it('belföldi B2B-nél a VIES-t meg sem kérdezi', function () {
    // A belföldi elbánás nem függ a választól, tehát a kérdés egy hálózati
    // hívás, aminek az eredményét eldobjuk — és egy kimaradás, ami egy
    // belföldi számlát semmiért állít meg.
    $hu = tax_rate('HU', 'standard', 2_700);

    vies_is_down();

    expect($this->engine->determine(tax_context('HU', business: true, vatNumber: 'HU12345678'))->taxRateId)
        ->toBe($hu);
});

it('ÉRVÉNYTELEN VIES után visszatér a két bizonyíték szabálya', function () {
    // A kimentés indoklása az, hogy „a VIES a bizonyíték". Ez csak akkor áll,
    // ha a VIES ÉRVÉNYESET mondott. Az érvénytelen szám a spec 11.1 szerint
    // fogyasztóvá teszi a vevőt — és a 11.2 szabálya ezzel együtt jön, nem
    // marad le róla.
    tax_rate('HU', 'standard', 2_700);
    tax_rate('DE', 'standard', 1_900);

    vies_says('DE999999999', valid: false);

    $decision = $this->engine->determine(tax_context('DE', business: true, vatNumber: 'DE999999999', evidence: [
        new Evidence(EvidenceKind::BillingAddress, 'DE'),
    ]));

    expect($decision->treatment)->toBe(TaxTreatment::ManualReview);
});

it('a bizonyítéknak AZT az országot kell alátámasztania, amin a döntés áll', function () {
    // Ez volt a rés: a bizonyítékok egymással egyeztek, csak épp mással, mint a
    // vevő önbevallott országa. A döntés osztrák kulccsal számolt volna, és a
    // MELLÉ rögzített bizonyíték Németországot mondja — pont az a sor, amit egy
    // adóellenőrzés elolvas.
    tax_rate('HU', 'standard', 2_700);
    tax_rate('AT', 'standard', 2_000);

    $decision = $this->engine->determine(tax_context('AT', evidence: [
        new Evidence(EvidenceKind::BillingAddress, 'DE'),
        new Evidence(EvidenceKind::PaymentMethodCountry, 'DE'),
    ]));

    expect($decision->treatment)->toBe(TaxTreatment::ManualReview)
        ->and($decision->placeOfSupply)->toBeNull();
});

it('EU-n KÍVÜLI állítás sem áll, ha a bizonyíték az Unióba mutat', function () {
    // Itt a tét a legnagyobb: elfogadva nulla ÁFÁ-t számláznánk egy uniós
    // fogyasztónak.
    //
    // KÉT bizonyítékkal, hogy a darabszám-szabályon ne akadjon meg: eggyel a
    // teszt átment volna akkor is, ha a KÖVETKEZETESSÉG ellenőrzése hiányzik —
    // vagyis nem azt mérte volna, amit a címe állít. A testvérén (a fordított
    // adózás ország-egyezése) ugyanez a hiba volt.
    tax_rate('HU', 'standard', 2_700);

    $decision = $this->engine->determine(tax_context('US', evidence: [
        new Evidence(EvidenceKind::BillingAddress, 'DE'),
        new Evidence(EvidenceKind::PaymentMethodCountry, 'DE'),
    ]));

    expect($decision->treatment)->toBe(TaxTreatment::ManualReview)
        ->and($decision->reviewReason)->toBe(ReviewReason::ContradictingEvidence);
});

it('EU-n KÍVÜLI FOGYASZTÓ bizonyíték nélkül MÁR NEM áll — a puszta nyilatkozat elbírálásra megy', function () {
    // Tulajdonosi döntés (#46, eredetileg 2026-09-15, ÚJRANYITVA és SZŰKÍTVE
    // 2026-10-01): a két bizonyíték szabálya továbbra is csak a határon
    // átnyúló uniós ügyletre köt — EU-n kívül nem számolunk EU-ÁFÁ-t, tehát egy
    // MÁSODIK jelzés egyetlen számot sem változtatna.
    //
    // De az ELSŐ, a vevőtől FÜGGETLEN jelzés mostantól kell egy EU-n kívüli
    // FOGYASZTÓNAK: a 282/2011/EU vhr. 24b-24f cikke a vevő helyét bizonyítékkal
    // kéri, a „harmadik ország" állításnál is, és egy puszta önbevallás nem az.
    // Számlázási cím önmagában nem elég, mert az éppen ez az önbevallás.
    tax_rate('HU', 'standard', 2_700);

    $decision = $this->engine->determine(tax_context('US', evidence: []));

    expect($decision->treatment)->toBe(TaxTreatment::ManualReview)
        ->and($decision->reviewReason)->toBe(ReviewReason::InsufficientEvidence)
        ->and($decision->placeOfSupply)->toBeNull();
});

it('EU-n KÍVÜLI FOGYASZTÓNÁL a számlázási cím ÖNMAGÁBAN sem elég — nem független a vevőtől', function () {
    // A számlázási cím a vevő saját állítása, pontosan az, amit a #46
    // szűkítése kiszűrni akar — tehát egyetlen ilyen jelzés sem elég, még akkor
    // sem, ha technikailag "bizonyítékként" érkezik.
    tax_rate('HU', 'standard', 2_700);

    $decision = $this->engine->determine(tax_context('US', evidence: [
        new Evidence(EvidenceKind::BillingAddress, 'US'),
    ]));

    expect($decision->treatment)->toBe(TaxTreatment::ManualReview)
        ->and($decision->reviewReason)->toBe(ReviewReason::InsufficientEvidence);
});

it('EU-n KÍVÜLI FOGYASZTÓ EGYETLEN FÜGGETLEN bizonyítékkal (kártya- vagy IP-ország) áll, outside scope', function () {
    // A kártya kibocsátó országa vagy az IP-ből képzett ország — a vevőtől
    // FÜGGETLEN jelzés — a számlázási cím MELLETT (vagy akár önmagában) elég:
    // itt nem a darabszám dönt, hanem hogy van-e legalább egy, ami nem a vevő
    // saját szava.
    tax_rate('HU', 'standard', 2_700);

    $decision = $this->engine->determine(tax_context('US', evidence: [
        new Evidence(EvidenceKind::BillingAddress, 'US'),
        new Evidence(EvidenceKind::PaymentMethodCountry, 'US'),
    ]));

    expect($decision->treatment)->toBe(TaxTreatment::OutsideScope)
        ->and($decision->grounds)->toBe(DecisionGrounds::Evidence);

    // A számlázási cím NÉLKÜL, pusztán a független jelzéssel is.
    $decisionWithoutAddress = $this->engine->determine(tax_context('US', evidence: [
        new Evidence(EvidenceKind::IpCountry, 'US'),
    ]));

    expect($decisionWithoutAddress->treatment)->toBe(TaxTreatment::OutsideScope)
        ->and($decisionWithoutAddress->grounds)->toBe(DecisionGrounds::Evidence);
});

it('EU-n KÍVÜLI FOGYASZTÓNÁL a FÜGGETLEN bizonyíték ELLENTMONDÁSA is elbírálásra megy — mint eddig', function () {
    // A KÖVETKEZETESSÉG ellenőrzése nem új — ez már ma is mindenhol köt. Itt
    // csak megerősíti, hogy a #46 szűkítése nem gyengítette. IP-országgal: a
    // kártya országa az Unión kívül 2026-10-15 óta csak megerősítő.
    tax_rate('HU', 'standard', 2_700);

    $decision = $this->engine->determine(tax_context('US', evidence: [
        new Evidence(EvidenceKind::BillingAddress, 'US'),
        new Evidence(EvidenceKind::IpCountry, 'DE'),
    ]));

    expect($decision->treatment)->toBe(TaxTreatment::ManualReview)
        ->and($decision->reviewReason)->toBe(ReviewReason::ContradictingEvidence);
});

it('EU-n KÍVÜLI, ELLENŐRZÖTT azonosítójú ÜZLETI vevőnél a #46 szűkítése NEM köt — bizonyíték nélkül is áll', function () {
    // A tulajdonosi döntés kifejezetten a FOGYASZTÓRÓL (B2C) szól. Egy EU-n
    // kívüli üzleti vevő a magáét kapja (itt: nincs ellenőrizhető közösségi
    // adószáma, tehát ugyanúgy outside_scope-ra fut, mint egy fogyasztó) — de a
    // gazda nélkül nem küldjük elbírálásra pusztán azért, mert üzleti vevő.
    //
    // ELLENŐRZÖTT azonosítóval, szándékosan (B1, PR #104 második review,
    // 2026-10-02): az ELLENŐRIZETLEN eset a KÖVETKEZŐ teszt, és a kettő együtt
    // mondja ki, hogy itt tényleg az ellenőrzöttség dönt, nem az, hogy a vevő
    // üzleti-e.
    tax_rate('HU', 'standard', 2_700);

    $decision = $this->engine->determine(tax_context('US', business: true, evidence: [], businessVerified: true));

    expect($decision->treatment)->toBe(TaxTreatment::OutsideScope)
        ->and($decision->grounds)->toBe(DecisionGrounds::CustomerDeclaration);
});

it('EU-n KÍVÜLI, ELLENŐRIZETLEN azonosítójú ÜZLETI vevő MÁR NEM áll bizonyíték nélkül', function () {
    // B1 (PR #104 második review, 2026-10-02): az `isBusiness` pusztán azt
    // jelenti, hogy VALAMILYEN azonosítót rögzítettek — a `setTaxIdentity()`
    // ezt szándékosan ellenőrzés nélkül teszi (specifikáció 11.3). Egy
    // ellenőrizetlen azonosító a vevő szava, semmi több: a #46 döntése szerint
    // egy puszta nyilatkozat EU-n kívül sem ad 0%-ot — se fogyasztónak, se
    // üzleti vevőnek, akinek a "céges mivolta" senki által meg nem erősített.
    tax_rate('HU', 'standard', 2_700);

    $decision = $this->engine->determine(tax_context('US', business: true, evidence: []));

    expect($decision->treatment)->toBe(TaxTreatment::ManualReview)
        ->and($decision->reviewReason)->toBe(ReviewReason::InsufficientEvidence);
});

it('EGY EU-ALAKÚ adószám NEM EU-s címmel, ELLENŐRIZETLENÜL, szintén elbírálásra megy', function () {
    // A másik fele ugyanannak a résnek: egy `DE…`-alakú szám formailag átmegy
    // a `looksValid()`-on, a vevő mégis amerikai — és a VIES (ha egyáltalán
    // lekérdeznénk) csak azt mondaná meg, hogy a SZÁM valódi-e, nem azt, hogy
    // EZÉ a vevőé, és nem azt, hogy a vevő országa egyezik vele. Amíg nincs
    // konkrétan erre az országra szóló megerősítés, ez is csak nyilatkozat.
    tax_rate('HU', 'standard', 2_700);

    $decision = $this->engine->determine(tax_context(
        'US',
        business: true,
        vatNumber: 'DE123456789',
        evidence: [new Evidence(EvidenceKind::BillingAddress, 'US')],
    ));

    expect($decision->treatment)->toBe(TaxTreatment::ManualReview)
        ->and($decision->reviewReason)->toBe(ReviewReason::InsufficientEvidence);
});

it('a BELFÖLDI fogyasztó is áll egy bizonyítékkal — vagy bizonyíték nélkül', function () {
    // Ugyanaz a döntés a másik végén: egy magyar magánszemély, akiről csak a
    // számlázási cím van meg (banki átutalásnál ez a tipikus eset), nem megy
    // emberi elbírálásra. A teljesítés helye belföldön amúgy is ugyanaz.
    $hu = tax_rate('HU', 'standard', 2_700);

    expect($this->engine->determine(tax_context('HU', evidence: [
        new Evidence(EvidenceKind::BillingAddress, 'HU'),
    ]))->taxRateId)->toBe($hu);

    expect($this->engine->determine(tax_context('HU', evidence: []))->grounds)
        ->toBe(DecisionGrounds::CustomerDeclaration);
});

it('a HATÁRON ÁTNYÚLÓ uniós ügyletre viszont továbbra is KÉT bizonyíték kell', function () {
    // Ez az az eset, amiről a spec 11.2 szabálya szól: melyik tagállam kulcsa
    // alkalmazandó. Itt a második jelzés valódi számot dönt el.
    tax_rate('HU', 'standard', 2_700);
    tax_rate('AT', 'standard', 2_000);

    expect($this->engine->determine(tax_context('AT', evidence: [
        new Evidence(EvidenceKind::BillingAddress, 'AT'),
    ]))->treatment)->toBe(TaxTreatment::ManualReview);

    expect($this->engine->determine(tax_context('AT', evidence: []))->treatment)
        ->toBe(TaxTreatment::ManualReview);
});

it('EU-n kívüli ügylet KÉT bizonyítékkal áll, outside scope-ként', function () {
    tax_rate('HU', 'standard', 2_700);

    expect($this->engine->determine(tax_context('US'))->treatment)->toBe(TaxTreatment::OutsideScope);
});

it('a GÖRÖG adószám EL-lel kezdődik, az ország mégis GR', function () {
    // Az ISO 3166 szerint GR, a közösségi adószámon EL. A kettőt közvetlenül
    // összehasonlítva EGYETLEN görög üzleti vevő sem mentesülhetne a
    // darabszám-szabály alól — és fordítva, a prefixből vett ország `EL`-t
    // adna, ami nem tagállam, tehát egy uniós ügylet NULLA százalékra futna.
    tax_rate('HU', 'standard', 2_700);

    vies_says('EL123456789', valid: true);

    $decision = $this->engine->determine(tax_context('GR', business: true, vatNumber: 'EL123456789', evidence: [
        new Evidence(EvidenceKind::BillingAddress, 'GR'),
    ]));

    expect($decision->treatment)->toBe(TaxTreatment::ReverseCharge);
});

it('a megerősített adószámot egy ELTÉRŐ jelzés nem üti ki', function () {
    // VPN-ről vásárló német cég, osztrák IP-vel — de német számlázási címmel.
    // A megerősített adószám az erősebb alap; ezeket emberi elbírálásra küldve
    // tökéletesen megmagyarázható számlák folyama menne oda. A jelzés attól még
    // rögzül, csak nem üti ki a számot.
    tax_rate('HU', 'standard', 2_700);

    vies_says('DE123456789', valid: true);

    $decision = $this->engine->determine(tax_context('DE', business: true, vatNumber: 'DE123456789', evidence: [
        new Evidence(EvidenceKind::BillingAddress, 'DE'),
        new Evidence(EvidenceKind::IpCountry, 'AT'),
    ]));

    expect($decision->treatment)->toBe(TaxTreatment::ReverseCharge)
        ->and($decision->evidence)->toHaveCount(2);
});

it('de ha EGYETLEN jelzés sem egyezik, a megerősített szám sem elég', function () {
    // Ez a másik vég. Egy vevő, akinek MINDEN jelzése más országba mutat,
    // miközben a bejelentett ország adószámát hozza — ott épp a szám a
    // legvalószínűbben hibás adat. A Revolut-eset nem ilyen: ott a cím egyezik.
    tax_rate('HU', 'standard', 2_700);
    tax_rate('DE', 'standard', 1_900);

    vies_says('DE123456789', valid: true);

    $decision = $this->engine->determine(tax_context('DE', business: true, vatNumber: 'DE123456789', evidence: [
        new Evidence(EvidenceKind::BillingAddress, 'AT'),
        new Evidence(EvidenceKind::PaymentMethodCountry, 'AT'),
    ]));

    expect($decision->treatment)->toBe(TaxTreatment::ManualReview)
        ->and($decision->reviewReason)->toBe(ReviewReason::ContradictingEvidence);
});

it('a KIMARADÁS ága sem kerüli meg a bizonyíték-szabályt', function () {
    // A kimaradási ág korábban innen tért vissza, a bizonyíték-vizsgálat előtt.
    // OSS-re állított kapcsolóval ez azt jelentette, hogy ellentmondó jelzések
    // mellett a vevő SAJÁT állítása szerinti kulcsot számláztuk — a leggyengébb
    // jelzés nyert, pont azon az ágon, ahol az erősebb hiányzik.
    tax_rate('HU', 'standard', 2_700);
    tax_rate('DE', 'standard', 1_900);

    config()->set('ventpay.tax.vies_unavailable_treatment', 'oss');
    vies_is_down();

    $decision = $this->engine->determine(tax_context('DE', business: true, vatNumber: 'DE123456789', evidence: [
        new Evidence(EvidenceKind::BillingAddress, 'AT'),
        new Evidence(EvidenceKind::PaymentMethodCountry, 'HU'),
    ]));

    expect($decision->treatment)->toBe(TaxTreatment::ManualReview)
        ->and($decision->reviewReason)->toBe(ReviewReason::ContradictingEvidence);
});

it('a kimaradás ága bizonyíték NÉLKÜL sem gyárt rögzíthetetlen döntést', function () {
    // Nulla bizonyítékkal az OSS-ág olyan döntést adott, amit a rögzítő
    // kivétellel utasít el — és ez pont akkor derült volna ki, amikor a
    // szolgáltatás már amúgy is áll.
    tax_rate('HU', 'standard', 2_700);
    tax_rate('DE', 'standard', 1_900);

    config()->set('ventpay.tax.vies_unavailable_treatment', 'oss');
    vies_is_down();

    $decision = $this->engine->determine(tax_context('DE', business: true, vatNumber: 'DE123456789', evidence: []));

    expect($decision->treatment)->toBe(TaxTreatment::ManualReview)
        ->and($decision->reviewReason)->toBe(ReviewReason::InsufficientEvidence);
});

it('a fordított adózáshoz az adószám ORSZÁGA is egyeznie kell', function () {
    // Egy német adószám nem támasztja alá, hogy a vevő Ausztriában van. Egy
    // osztrák fióktelepű német cég teljesen hétköznapi adatállapot — nem
    // támadás —, és enélkül NULLA ÁFÁ-t kapna egy osztrák teljesítésre, a
    // bizonylat pedig egy `country='DE'` ellenőrzésre hivatkozna.
    //
    // KÉT bizonyítékkal, szándékosan: az előző változat eggyel futott, tehát a
    // darabszám-szabályon akadt meg, nem azon, amit a címe állít — és átment
    // volna akkor is, ha az ország-egyezés hiányzik.
    tax_rate('HU', 'standard', 2_700);
    $at = tax_rate('AT', 'standard', 2_000);

    vies_says('DE123456789', valid: true);

    $decision = $this->engine->determine(tax_context('AT', business: true, vatNumber: 'DE123456789'));

    // Fogyasztóként kezelve: a szám nem igazolja az országot, tehát a két
    // bizonyíték dönt, és azok egyeznek az osztrák állítással.
    expect($decision->treatment)->toBe(TaxTreatment::Oss)
        ->and($decision->taxRateId)->toBe($at)
        ->and($decision->rateBps)->toBe(2_000);
});

it('EGY bizonyítékkal ugyanez emberi elbírálás — a két ok NEM keverendő', function () {
    tax_rate('HU', 'standard', 2_700);
    tax_rate('AT', 'standard', 2_000);

    vies_says('DE123456789', valid: true);

    $decision = $this->engine->determine(tax_context('AT', business: true, vatNumber: 'DE123456789', evidence: [
        new Evidence(EvidenceKind::BillingAddress, 'AT'),
    ]));

    expect($decision->treatment)->toBe(TaxTreatment::ManualReview)
        ->and($decision->reviewReason)->toBe(ReviewReason::InsufficientEvidence);
});

it('belföldi B2B-t egy KÜLFÖLDI kártyakibocsátó nem visz elbírálásra', function () {
    // Egy Revolut vagy Wise kártya kibocsátója LT vagy BE, és ezt a rendszer
    // bizonyítékként hozza. Ellentmondásnak véve MINDEN ilyen belföldi cég
    // MINDEN bizonylata emberi sorba állna — miközben ugyanaz a cég határon
    // átnyúlóan automatikusan eldőlne.
    //
    // A belföldi adószám az alap: a teljesítés helye ugyanaz így is, úgy is, és
    // aki kitalál egy magyar adószámot, TÖBB adót fizet, nem kevesebbet.
    $hu = tax_rate('HU', 'standard', 2_700);

    $decision = $this->engine->determine(tax_context('HU', business: true, vatNumber: 'HU12345678', evidence: [
        new Evidence(EvidenceKind::BillingAddress, 'HU'),
        new Evidence(EvidenceKind::PaymentMethodCountry, 'LT'),
    ]));

    expect($decision->treatment)->toBe(TaxTreatment::Domestic)
        ->and($decision->taxRateId)->toBe($hu);
});

it('az EL mint ORSZÁGKÓD elutasítva — nem csendben leképezve', function () {
    // Az alakellenőrzésen átmegy, a tagállamlistán nincs rajta: elfogadva egy
    // görög fogyasztói számla 24% helyett NULLA százalékon állna ki, „outside
    // scope" hivatkozással, elbírálás nélkül. A csendes leképezés azért nem jó,
    // mert a hívónál marad egy EL, amit országnak hisz.
    expect(fn () => tax_context('EL'))
        ->toThrow(InvalidArgumentException::class, 'is a VAT number prefix');
});

it('a MEGERŐSÍTETT adószám bizonyíték nélkül is elég — és rögzíthető', function () {
    // A motor és a rögzítő ugyanazt kell mondja. A motor szerint a megerősített
    // szám önmagában áll; ha a rögzítő ezt kivétellel utasítja el, az első ilyen
    // fordított adózású számla kezeletlen hibával viszi el a futást.
    tax_rate('HU', 'standard', 2_700);

    vies_says('DE123456789', valid: true);

    $decision = $this->engine->determine(tax_context('DE', business: true, vatNumber: 'DE123456789', evidence: []));

    expect($decision->treatment)->toBe(TaxTreatment::ReverseCharge);

    $id = app(TaxDeterminations::class)
        ->record(null, $decision);

    expect(DB::table('tax_determinations')->where('id', $id)->value('treatment'))->toBe('reverse_charge');
});

it('az elbírálás OKA is rögzül, nem csak a ténye', function () {
    // Aki az elbírálási sort dolgozza fel, különben minden tételnél újra
    // levezeti, miért került oda — és az „ellentmondanak" meg a „kevés van
    // belőlük" más teendőt kíván.
    tax_rate('AT', 'standard', 2_000);

    $decision = $this->engine->determine(tax_context('AT', evidence: [
        new Evidence(EvidenceKind::BillingAddress, 'AT'),
        new Evidence(EvidenceKind::PaymentMethodCountry, 'DE'),
    ]));

    // Az OK külön oszlopban, a bizonylat szövegétől elválasztva: az egyiket egy
    // számla idézi, a másikat az olvassa, aki a sort feldolgozza. Egymáshoz
    // fűzve egy mérnöki szó („contradicting") került volna a bizonylatra, és az
    // oszlop hossza a következő ok megfogalmazásán múlt volna.
    expect($decision->reviewReason)->toBe(ReviewReason::ContradictingEvidence)
        ->and($decision->reference())->toBe('manual review');

    $id = app(TaxDeterminations::class)->record(null, $decision);

    /** @var object{reference: string, review_reason: string} $row */
    $row = DB::table('tax_determinations')->where('id', $id)->first();

    expect($row->reference)->toBe('manual review')
        ->and($row->review_reason)->toBe('contradicting_evidence');
});

it('ugyanaz a bizonyítékfajta kétszer NEM két bizonyíték', function () {
    // Két számlázási cím egy jelzés kétszer leírva. A spec „egymásnak nem
    // ellentmondó" fordulata független forrásokat ért — egy cím önmagát
    // megerősítve semmit nem erősít meg.
    tax_rate('AT', 'standard', 2_000);

    $decision = $this->engine->determine(tax_context('AT', evidence: [
        new Evidence(EvidenceKind::BillingAddress, 'AT'),
        new Evidence(EvidenceKind::BillingAddress, 'AT'),
    ]));

    expect($decision->treatment)->toBe(TaxTreatment::ManualReview);
});

it('a KIMARADÁS alatt hozott OSS-döntés megkülönböztethető marad', function () {
    // A #44 épp arra hivatkozva nevezi üzleti döntésnek a kapcsolót, hogy a
    // kimaradás alatt kiállított bizonylatokat utólag HELYESBÍTENI kell. Jelölés
    // nélkül a sor semmiben nem különbözik egy olyan OSS-döntéstől, ami teljes
    // válaszon alapult — és utólag nem eldönthető, melyiket kell helyesbíteni.
    tax_rate('HU', 'standard', 2_700);
    $de = tax_rate('DE', 'standard', 1_900);

    config()->set('ventpay.tax.vies_unavailable_treatment', 'oss');
    vies_is_down();

    $decision = $this->engine->determine(tax_context('DE', business: true, vatNumber: 'DE123456789'));

    expect($decision->treatment)->toBe(TaxTreatment::Oss)
        ->and($decision->taxRateId)->toBe($de)
        ->and($decision->reviewReason)->toBe(ReviewReason::VerificationUnavailable);

    $id = app(TaxDeterminations::class)->record(null, $decision);

    /** @var object{treatment: string, review_reason: string} $row */
    $row = DB::table('tax_determinations')->where('id', $id)->first();

    expect($row->treatment)->toBe('oss')
        ->and($row->review_reason)->toBe('verification_unavailable');
});

it('az ALAP megnevezése követi a valóságot, nem egy alapértelmezést', function () {
    // A `grounds` oszlop annak a kérdésnek a válasza, hogy „mi alapozta meg ezt
    // a teljesítési helyet". Ha a motor mindenre ugyanazt írja, az oszlop
    // hazudik minden hétköznapi bizonylaton — és sem a rögzítő, sem a séma nem
    // szól érte, mert mindkettő csak a szókincset nézi.
    tax_rate('HU', 'standard', 2_700);
    $at = tax_rate('AT', 'standard', 2_000);

    // Fogyasztó: a bizonyíték az alap.
    expect($this->engine->determine(tax_context('AT'))->grounds)
        ->toBe(DecisionGrounds::Evidence);

    // Belföldi cég: a saját adószáma, ellenőrzés nélkül.
    expect($this->engine->determine(tax_context('HU', business: true, vatNumber: 'HU12345678'))->grounds)
        ->toBe(DecisionGrounds::DomesticVatNumber);

    // Határon átnyúló cég: a megerősített adószám.
    vies_says('DE123456789', valid: true);

    expect($this->engine->determine(tax_context('DE', business: true, vatNumber: 'DE123456789'))->grounds)
        ->toBe(DecisionGrounds::VerifiedVatNumber);

    // És az osztrák fogyasztó tényleg az osztrák kulcsot kapta — a bizonyíték
    // mint alap nem jelent kulcs nélküli döntést.
    expect($this->engine->determine(tax_context('AT'))->taxRateId)->toBe($at);
});

it('IDEGEN országú adószám a belföldi rövidítést sem nyitja ki', function () {
    // Egy német adószámmal magyar országot állító cég: a rövidítés alapja az,
    // hogy a SAJÁT országa adószámát hozza. Enélkül nem az adószám alapozza meg
    // a döntést, hanem a vevő állítása — és a sor ezt mondja is, ahelyett hogy
    // megerősített számra hivatkozna.
    tax_rate('HU', 'standard', 2_700);

    $decision = $this->engine->determine(
        tax_context('HU', business: true, vatNumber: 'DE123456789', evidence: [])
    );

    expect($decision->treatment)->toBe(TaxTreatment::Domestic)
        ->and($decision->grounds)->toBe(DecisionGrounds::CustomerDeclaration);
});

it('a kimaradás NEM téríti el az EU-n kívüli, ELLENŐRZÖTT üzleti vevőt', function () {
    // A kimaradási ág megkerüli a döntési fát. A #46 szűkítése előtt a
    // darabszám-szabály minden EU-n kívüli, bizonyíték nélküli vevőt elbírálásra
    // küldött, mielőtt idáig ért volna — utána viszont egy svájci cég az OSS
    // ágra futott: EU-ÁFA egy hatályon kívüli ügyleten, vagy (svájci kulcs
    // híján) egy elutasítás, ami azt tanácsolja, töltsünk be svájci ÁFA-kulcsot.
    //
    // ELLENŐRZÖTT azonosítóval (B1, PR #104 második review): ez a teszt a
    // kimaradás-ágról szól, nem a B1-ről, tehát az ellenőrzöttséget adottnak
    // veszi — az ellenőrizetlen eset a fenti, új tesztekben áll.
    tax_rate('HU', 'standard', 2_700);

    config()->set('ventpay.tax.vies_unavailable_treatment', 'oss');
    vies_is_down();

    $decision = $this->engine->determine(
        tax_context('CH', business: true, vatNumber: 'CH123456789', evidence: [], businessVerified: true)
    );

    expect($decision->treatment)->toBe(TaxTreatment::OutsideScope)
        ->and($decision->taxAmount->amountMinor)->toBe(0)
        ->and($decision->grounds)->toBe(DecisionGrounds::CustomerDeclaration);
});

it('a kimaradás a BELFÖLDI üzleti vevőt sem téríti el', function () {
    $hu = tax_rate('HU', 'standard', 2_700);

    config()->set('ventpay.tax.vies_unavailable_treatment', 'oss');
    vies_is_down();

    expect($this->engine->determine(
        tax_context('HU', business: true, vatNumber: 'HU12345678', evidence: [])
    )->taxRateId)->toBe($hu);
});
