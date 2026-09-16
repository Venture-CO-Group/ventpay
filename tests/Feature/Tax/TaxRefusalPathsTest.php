<?php

declare(strict_types=1);

use App\Modules\Platform\Domain\Contracts\TenantContext;
use App\Modules\Platform\Domain\Money\Currency;
use App\Modules\Platform\Domain\Money\Money;
use App\Modules\Platform\Infrastructure\Eloquent\Tenant;
use App\Modules\Tax\Domain\Contracts\TaxDeterminations;
use App\Modules\Tax\Domain\Contracts\TaxEngine;
use App\Modules\Tax\Domain\Contracts\TaxRates;
use App\Modules\Tax\Domain\Contracts\Vies;
use App\Modules\Tax\Domain\CountryCode;
use App\Modules\Tax\Domain\DecisionGrounds;
use App\Modules\Tax\Domain\Evidence;
use App\Modules\Tax\Domain\EvidenceKind;
use App\Modules\Tax\Domain\ReviewReason;
use App\Modules\Tax\Domain\TaxContext;
use App\Modules\Tax\Domain\TaxDecision;
use App\Modules\Tax\Domain\TaxTreatment;
use App\Modules\Tax\Domain\UndeterminableTax;
use App\Modules\Tax\Domain\VatNumber;
use App\Modules\Tax\Domain\ViesOutcome;
use App\Modules\Tax\Domain\ViesUnavailable;
use App\Modules\Tax\Infrastructure\NullVies;
use App\Modules\Tax\Infrastructure\RuleTaxEngine;
use App\Modules\Tax\Infrastructure\ViesFactory;
use App\Support\Drivers\LiveDriverDisabled;
use Illuminate\Database\QueryException;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Tests\Concerns\CreatesBillingDocuments;
use Tests\Concerns\LoadsTaxRates;
use Tests\Concerns\RefreshesSchema;

uses(RefreshesSchema::class, LoadsTaxRates::class, CreatesBillingDocuments::class);

/**
 * A visszautasítási utak.
 *
 * Ezek az ágak élesben ritkán futnak, és pont ezért kell rájuk teszt: egy
 * elrontott elutasítás nem hibaként jelentkezik, hanem úgy, hogy a rendszer
 * MÉGIS ad egy választ — és az a válasz egy adóhatóság felé tett állítás.
 */
beforeEach(function () {
    $this->context = app(TenantContext::class);
    $this->tenant = Tenant::create(['slug' => 'alpha', 'name' => 'Alpha', 'timezone' => 'Europe/Budapest']);
    $this->context->bind($this->tenant->id);

    Carbon::setTestNow(Carbon::parse('2026-04-10T09:00:00Z'));
});

afterEach(fn () => Carbon::setTestNow());

function refusal_context(string $country = 'HU'): TaxContext
{
    return new TaxContext(
        customerCountry: $country,
        isBusiness: false,
        vatNumber: null,
        evidence: [
            new Evidence(EvidenceKind::BillingAddress, $country),
            new Evidence(EvidenceKind::PaymentMethodCountry, $country),
        ],
        amount: Money::of(10_000, new Currency('EUR', 2)),
        suppliedOn: '2026-04-10',
    );
}

it('a fa ismeretlen TÉNYRE megáll, nem lépi át a szabályt', function () {
    // Egy elgépelt tény némán sosem illeszkedne, és az alatta lévő szabály
    // venné át a döntést — csendben, egy másik adókulccsal.
    config()->set('ventpay.tax.decision_tree', [
        ['when' => ['in_eu_' => true], 'then' => 'domestic'],
    ]);

    expect(fn () => app(TaxEngine::class)->determine(refusal_context()))
        ->toThrow(RuntimeException::class, 'in_eu_');
});

it('a fa ismeretlen ELBÁNÁSRA is megáll, megnevezve a szabályt', function () {
    // Nem nyers `ValueError`: a fa többi hibája megmondja, HÁNYADIK szabály
    // rossz és mi a megengedett halmaz. Egy fájlt, amit emberek szerkesztenek,
    // nem szabad úgy elutasítani, hogy a hibaüzenet nem mutat a sorra.
    config()->set('ventpay.tax.decision_tree', [
        ['when' => [], 'then' => 'kedvezmenyes'],
    ]);

    expect(fn () => app(TaxEngine::class)->determine(refusal_context()))
        ->toThrow(RuntimeException::class, "rule 0 names the treatment 'kedvezmenyes'");
});

it('a fa nem BOOL értékű feltételére is megáll', function () {
    // Az összehasonlítás szigorú, tehát a `'true'` sztring SOSEM illeszkedne —
    // a szabály némán kikapcsolna, és az alatta lévő venné át. Ha ez a
    // fordított adózás szabályával történik, minden határon átnyúló B2B vevőnek
    // ÁFÁ-t számlázunk, amíg valaki észre nem veszi.
    config()->set('ventpay.tax.decision_tree', [
        ['when' => ['in_eu' => 'true'], 'then' => 'domestic'],
        ['when' => [], 'then' => 'oss'],
    ]);

    expect(fn () => app(TaxEngine::class)->determine(refusal_context()))
        ->toThrow(RuntimeException::class, 'every fact this engine establishes is a boolean');
});

it('elbánás nélküli szabály nem szabály', function () {
    config()->set('ventpay.tax.decision_tree', [['when' => []]]);

    expect(fn () => app(TaxEngine::class)->determine(refusal_context()))
        ->toThrow(RuntimeException::class, 'no treatment');
});

it('rosszul formált feltételhalmazra megáll', function () {
    config()->set('ventpay.tax.decision_tree', [['when' => 'domestic', 'then' => 'domestic']]);

    expect(fn () => app(TaxEngine::class)->determine(refusal_context()))
        ->toThrow(RuntimeException::class, 'malformed');
});

it('ha EGYETLEN szabály sem illeszkedik, az elutasítás — nem alapértelmezés', function () {
    // Egy „ha idáig eljutottunk, akkor belföldi" ág pont az a kitalált válasz,
    // ami ellen az egész modul készült.
    config()->set('ventpay.tax.decision_tree', [
        ['when' => ['in_eu' => false, 'domestic' => true], 'then' => 'domestic'],
    ]);

    expect(fn () => app(TaxEngine::class)->determine(refusal_context()))
        ->toThrow(UndeterminableTax::class, 'without a rule matching');
});

it('üres fa nem jelent szabad utat', function () {
    config()->set('ventpay.tax.decision_tree', []);

    expect(fn () => app(TaxEngine::class)->determine(refusal_context()))->toThrow(UndeterminableTax::class);
});

it('a lezárt érvényességű kulcsot a lezárás UTÁN nem alkalmazza', function () {
    $this->ownedTaxRates()->insert([
        'id' => (string) Str::uuid(), 'country' => 'HU', 'kind' => 'standard', 'rate_bps' => 2_700,
        'valid_from' => '2020-01-01', 'valid_to' => '2026-03-31', 'source' => 'teszt',
        'created_at' => now(), 'updated_at' => now(),
    ]);

    expect(app(TaxRates::class)->inForce('HU', 'standard', '2026-03-31')?->rateBps)->toBe(2_700)
        ->and(app(TaxRates::class)->inForce('HU', 'standard', '2026-04-01'))->toBeNull();

    // És a motor sem talál ki egyet a helyére.
    expect(fn () => app(TaxEngine::class)->determine(refusal_context()))->toThrow(UndeterminableTax::class);
});

it('az érvényesség KEZDETE előtt sem alkalmazza', function () {
    $this->ownedTaxRates()->insert([
        'id' => (string) Str::uuid(), 'country' => 'HU', 'kind' => 'standard', 'rate_bps' => 2_500,
        'valid_from' => '2026-07-01', 'valid_to' => null, 'source' => 'teszt',
        'created_at' => now(), 'updated_at' => now(),
    ]);

    expect(app(TaxRates::class)->inForce('HU', 'standard', '2026-06-30'))->toBeNull()
        ->and(app(TaxRates::class)->inForce('HU', 'standard', '2026-07-01')?->rateBps)->toBe(2_500);
});

it('két nyitott végű kulcs ugyanarra az országra és fajtára NEM létezhet', function () {
    // Enélkül a „melyik kulcs volt érvényes" kérdésre két válasz lenne, és a
    // rendezés döntené el — nem a szabály.
    $row = [
        'country' => 'HU', 'kind' => 'standard', 'rate_bps' => 2_700,
        'valid_from' => '2020-01-01', 'valid_to' => null, 'source' => 'teszt',
        'created_at' => now(), 'updated_at' => now(),
    ];

    $this->ownedTaxRates()->insert(['id' => (string) Str::uuid()] + $row);

    expect(fn () => $this->ownedTaxRates()->insert(['id' => (string) Str::uuid()] + $row))
        ->toThrow(QueryException::class);
});

it('a lezárás nem eshet a kezdet elé', function () {
    expect(fn () => $this->ownedTaxRates()->insert([
        'id' => (string) Str::uuid(), 'country' => 'HU', 'kind' => 'standard', 'rate_bps' => 2_700,
        'valid_from' => '2026-07-01', 'valid_to' => '2026-01-01', 'source' => 'teszt',
        'created_at' => now(), 'updated_at' => now(),
    ]))->toThrow(QueryException::class);
});

it('kétszáz százalék fölötti kulcsot a séma sem enged', function () {
    // Nem a szám a lényeg, hanem hogy egy elcsúszott tizedesjegy ne érjen el
    // bizonylatig: 27% helyett 2700% ugyanúgy „szám".
    expect(fn () => $this->ownedTaxRates()->insert([
        'id' => (string) Str::uuid(), 'country' => 'HU', 'kind' => 'standard', 'rate_bps' => 270_000,
        'valid_from' => '2020-01-01', 'valid_to' => null, 'source' => 'teszt',
        'created_at' => now(), 'updated_at' => now(),
    ]))->toThrow(QueryException::class);
});

it('ismeretlen VIES driverre nevesített hiba', function () {
    config()->set('ventpay.tax.vies_driver', 'valami');
    config()->set('ventpay.live.invoicing', true);

    expect(fn () => app(ViesFactory::class)->make())
        ->toThrow(RuntimeException::class, "No VAT verification driver named 'valami'");
});

it('az éles VIES driver kapcsoló nélkül nem indul', function () {
    config()->set('ventpay.tax.vies_driver', 'eu');
    config()->set('ventpay.live.invoicing', false);

    expect(fn () => app(ViesFactory::class)->make())->toThrow(LiveDriverDisabled::class);
});

it('a null driver a szabálytalan adószámot is elutasítja', function () {
    expect(fn () => (new NullVies)->check('nem adószám'))->toThrow(InvalidArgumentException::class);
});

it('a null driver nem ad konzultációs azonosítót', function () {
    // Egy kitalált azonosító egy adóellenőrzésen bizonyítéknak látszana.
    $outcome = (new NullVies)->check('DE123456789');

    expect($outcome->consultationNumber)->toBeNull()
        ->and($outcome->checkId)->toBeNull()
        ->and($outcome->fromCache)->toBeFalse();
});

it('a VIES kapcsolathiba is kimaradás, nem érvénytelenség', function () {
    config()->set('ventpay.tax.vies_driver', 'eu');
    config()->set('ventpay.live.invoicing', true);
    config()->set('ventpay.tax.vies_endpoint', 'https://vies.example/x');

    Http::fake(fn () => throw new ConnectionException('idő túllépés'));

    expect(fn () => app(Vies::class)->check('DE123456789'))->toThrow(ViesUnavailable::class);
});

it('a túl nagy választ a VIES adapter sem olvassa el', function () {
    config()->set('ventpay.tax.vies_driver', 'eu');
    config()->set('ventpay.live.invoicing', true);
    config()->set('ventpay.tax.vies_endpoint', 'https://vies.example/x');

    Http::fake(['vies.example/*' => Http::response(str_repeat('x', 70_000))]);

    expect(fn () => app(Vies::class)->check('DE123456789'))->toThrow(ViesUnavailable::class);
});

it('a „valid" elem nélküli választ sem értelmezi nemleges válasznak', function () {
    // Egy SOAP Fault nem azt jelenti, hogy az adószám rossz.
    config()->set('ventpay.tax.vies_driver', 'eu');
    config()->set('ventpay.live.invoicing', true);
    config()->set('ventpay.tax.vies_endpoint', 'https://vies.example/x');

    Http::fake(['vies.example/*' => Http::response(
        '<?xml version="1.0"?><soap:Envelope xmlns:soap="http://schemas.xmlsoap.org/soap/envelope/">'
        .'<soap:Body><soap:Fault><faultstring>MS_UNAVAILABLE</faultstring></soap:Fault></soap:Body></soap:Envelope>'
    )]);

    expect(fn () => app(Vies::class)->check('DE123456789'))->toThrow(ViesUnavailable::class);
});

it('az elbánás megmondja magáról, hogy eldőlt-e', function () {
    expect(TaxTreatment::ManualReview->isDecided())->toBeFalse()
        ->and(TaxTreatment::Domestic->isDecided())->toBeTrue()
        ->and(TaxTreatment::ReverseCharge->isDecided())->toBeTrue()
        ->and(TaxTreatment::Oss->isDecided())->toBeTrue()
        ->and(TaxTreatment::OutsideScope->isDecided())->toBeTrue();
});

it('minden elbánásnak van hivatkozási szövege', function () {
    foreach (TaxTreatment::cases() as $treatment) {
        expect($treatment->reference())->not->toBe('');
    }
});

it('a szabálytalan teljesítési dátumot a kontextus sem fogadja el', function () {
    expect(fn () => new TaxContext(
        customerCountry: 'HU',
        isBusiness: false,
        vatNumber: null,
        evidence: [],
        amount: Money::of(1, new Currency('EUR', 2)),
        suppliedOn: 'tegnap',
    ))->toThrow(InvalidArgumentException::class);
});

it('a VIES végpont csak https lehet', function () {
    // Ami itt utazik, az egy adószám; ami visszajön, az eldönti, hogy a számla
    // számol-e ÁFÁ-t. Titkosítatlan csatornán mindkettőt az útvonalon lévő
    // választja meg. Az alapérték https — az M3.1 megtanulta, hogy egy
    // alapérték nem garancia.
    config()->set('ventpay.tax.vies_driver', 'eu');
    config()->set('ventpay.live.invoicing', true);
    config()->set('ventpay.tax.vies_endpoint', 'http://vies.example/x');

    Http::preventStrayRequests();

    expect(fn () => app(Vies::class)->check('DE123456789'))->toThrow(InvalidArgumentException::class);
});

it('a nem kanonikus adószámot NORMALIZÁLJA, nem ejti el a hívás után', function () {
    // Ahogy egy ügyfél beírja: kisbetűvel, szóközzel. A nyers alakot a DB CHECK
    // elutasítja — a VIES viszont már válaszolt, tehát a hiba a hálózati hívás
    // UTÁN jön, nyers QueryException-ként, amire az adómotornak nincs ága.
    config()->set('ventpay.tax.vies_driver', 'eu');
    config()->set('ventpay.live.invoicing', true);
    config()->set('ventpay.tax.vies_endpoint', 'https://vies.example/x');

    Http::fake(['vies.example/*' => Http::response(
        '<?xml version="1.0"?><soap:Envelope xmlns:soap="http://schemas.xmlsoap.org/soap/envelope/">'
        .'<soap:Body><checkVatResponse xmlns="urn:ec.europa.eu:taxud:vies:services:checkVat:types">'
        .'<valid>true</valid><requestIdentifier>WAPI-1</requestIdentifier>'
        .'</checkVatResponse></soap:Body></soap:Envelope>'
    )]);

    expect(app(Vies::class)->check(' de 123456789 ')->valid)->toBeTrue()
        ->and(DB::table('vies_checks')->value('vat_number'))->toBe('DE123456789');
});

it('a nem kanonikus alakra a gyorsítótár is talál', function () {
    config()->set('ventpay.tax.vies_driver', 'eu');
    config()->set('ventpay.live.invoicing', true);
    config()->set('ventpay.tax.vies_endpoint', 'https://vies.example/x');

    $service = new ArrayObject(['up' => true]);

    Http::fake(fn () => $service['up']
        ? Http::response(
            '<?xml version="1.0"?><soap:Envelope xmlns:soap="http://schemas.xmlsoap.org/soap/envelope/">'
            .'<soap:Body><checkVatResponse xmlns="urn:ec.europa.eu:taxud:vies:services:checkVat:types">'
            .'<valid>true</valid><requestIdentifier>WAPI-1</requestIdentifier>'
            .'</checkVatResponse></soap:Body></soap:Envelope>'
        )
        : Http::response('', 503));

    app(Vies::class)->check('DE123456789');

    $service['up'] = false;

    // Kisbetűvel, szóközzel — ugyanaz a szám. Enélkül a #44 döntése úgy sülne
    // el, hogy a kimaradás mindig emberi elbírálás, a tárolt bizonyíték pedig
    // olvasatlanul ül a táblában.
    expect(app(Vies::class)->check(' de 123456789 ')->fromCache)->toBeTrue();
});

it('a listán kívüli HOME_COUNTRY megállítja a motort, nem nullkulcsosít', function () {
    // A fa az `in_eu`-t a `domestic` ELŐTT vizsgálja, tehát egy tagállamlistán
    // kívüli honos ország esetén MINDEN belföldi ügylet az outside_scope ágra
    // fut: nulla százalék, „outside scope" hivatkozással, hiba nélkül. Egy
    // elgépelt környezeti változó, vagy egy második telephely a lista
    // frissítése nélkül — és a számlázás csendben ÁFA nélkül megy tovább.
    $this->loadTaxRate('HU', 'standard', 2_700);

    config()->set('ventpay.tax.home_country', 'CH');

    expect(fn () => app(TaxEngine::class)->determine(refusal_context('CH')))
        ->toThrow(RuntimeException::class, 'not in ventpay.tax.eu_member_states');

    // És nem csak a honos országra kérdezve: bármely belföldi döntés útjába esik.
    expect(fn () => app(TaxEngine::class)->determine(refusal_context('HU')))
        ->toThrow(RuntimeException::class, 'not in ventpay.tax.eu_member_states');
});

it('MINDEN átfedő érvényességi időszakot elutasít, nem csak az azonos kezdetűeket', function () {
    // A kidobott részleges unique index CSAK az azonos `valid_from`-ú, nyitott
    // végű párt fogta. Az alábbi két alak átcsúszott rajta, és mindkettő azt
    // eredményezte, hogy „melyik kulcs volt érvényes" kérdésre két válasz van —
    // amit a lekérdezés sorrendje dönt el, nem a szabály.
    $this->loadTaxRate('HU', 'standard', 2_700, '2020-01-01');

    // Nyitott vég, MÁS kezdettel.
    expect(fn () => $this->loadTaxRate('HU', 'standard', 2_500, '2026-07-01'))
        ->toThrow(QueryException::class, 'tax_rates_no_overlap');

    // Zárt sor, ami belelóg a nyitottba.
    expect(fn () => $this->loadTaxRate('HU', 'standard', 500, '2021-01-01', '2021-12-31'))
        ->toThrow(QueryException::class, 'tax_rates_no_overlap');
});

it('két ZÁRT időszak egyetlen közös napon is ütközik', function () {
    $this->loadTaxRate('HU', 'standard', 2_700, '2026-01-01', '2026-06-30');

    expect(fn () => $this->loadTaxRate('HU', 'standard', 2_500, '2026-06-30', '2026-12-31'))
        ->toThrow(QueryException::class, 'tax_rates_no_overlap');
});

it('a SZOMSZÉDOS időszakok viszont megengedettek — ez a kulcsváltás alakja', function () {
    // Ha ez ütközne, egy kulcsváltást nem lehetne rögzíteni. A `valid_to`
    // inkluzív, a daterange felső vége exkluzív: a +1 köti össze a kettőt.
    $this->loadTaxRate('HU', 'standard', 2_700, '2020-01-01', '2026-06-30');
    $this->loadTaxRate('HU', 'standard', 2_500, '2026-07-01');

    expect($this->ownedTaxRates()->count())->toBe(2);
});

it('más ország vagy más kulcsnem ugyanabban az ablakban rendben van', function () {
    $this->loadTaxRate('HU', 'standard', 2_700, '2020-01-01');
    $this->loadTaxRate('AT', 'standard', 2_000, '2020-01-01');
    $this->loadTaxRate('HU', 'reduced', 500, '2020-01-01');

    expect($this->ownedTaxRates()->count())->toBe(3);
});

it('az alkalmazás-szerep NEM írhat a globális kulcstáblába', function () {
    // Globális tábla: egy sor minden bérlő ÁFÁ-ját megváltoztatja. Ha egy
    // kérés-útról elérhető lenne, egy bérlő hibája mindenki számláit átírná.
    expect(fn () => DB::table('tax_rates')->insert([
        'id' => (string) Str::uuid(), 'country' => 'HU', 'kind' => 'standard', 'rate_bps' => 100,
        'valid_from' => '2020-01-01', 'valid_to' => null, 'source' => 'teszt',
        'created_at' => now(), 'updated_at' => now(),
    ]))->toThrow(QueryException::class, 'permission denied');
});

it('a null driver UGYANÚGY kanonizál, mint az éles', function () {
    // A két implementáció külön megírva elcsúszott: ez csak a széleket vágta,
    // az éles a belső szóközt is. Egy „HU 12345678" — ahogy az emberek írják —
    // átment a kontextuson és az éles adapteren, és kivétellel szállt el az
    // ALAPÉRTELMEZETT driverből, ami minden `INVOICING_LIVE=false` környezetben
    // fut. Vagyis a hibaalak ugyanaz maradt, csak arrébb költözött.
    $outcome = (new NullVies)->check(' hu 12345678 ');

    expect($outcome->valid)->toBeFalse();

    // És amit a kontextus elfogad, azt mindkét driver elfogadja — a három
    // alakszabály egy helyen él.
    foreach ([' hu 12345678 ', 'HU12345678', 'de 123456789'] as $written) {
        expect(fn () => new TaxContext(
            customerCountry: 'HU',
            isBusiness: true,
            vatNumber: $written,
            evidence: [],
            amount: Money::of(1, new Currency('EUR', 2)),
            suppliedOn: '2026-04-10',
        ))->not->toThrow(InvalidArgumentException::class)
            ->and(fn () => (new NullVies)->check($written))->not->toThrow(InvalidArgumentException::class);
    }
});

it('a döntés nem hivatkozhat MÁS bérlő ellenőrzésére', function () {
    // Minden MÁS szempontból érvényes sor — és a bizonylat is VALÓDI, mert egy
    // találomra vett uuid a nyolcadik körben bevezetett bizonylat-idegenkulcsot
    // is sértené, tehát a sor két kényszeren bukna, és a vies-horgony
    // törölhetővé válna zöld CI mellett. Ez a hibaosztály harmadszor jött elő;
    // az állítás ezért a kényszer NEVÉRE illeszkedik.
    // Ez a lánc egyetlen szeme volt horgonyzatlan — és épp az, ami a
    // konzultációs számot hordozza, vagyis amit egy adóellenőrzés bizonyítékként
    // elfogad.
    $rateId = $this->loadTaxRate('AT', 'standard', 2_000);

    expect(fn () => DB::table('tax_determinations')->insert([
        'id' => (string) Str::uuid(),
        'tenant_id' => $this->tenant->id,
        'billing_document_id' => $this->createBillingDocument($this->tenant->id),
        'treatment' => 'oss',
        'place_of_supply' => 'AT',
        'tax_rate_id' => $rateId,
        'rate_bps' => 2_000,
        // Nem létező ellenőrzés — egy másik bérlőé ugyanígy viselkedik, mert a
        // kulcs a (tenant_id, id) páron megy.
        'vies_check_id' => (string) Str::uuid(),
        'reference' => 'oss',
        'grounds' => 'verified_vat_number',
        'decided_at' => now(),
        'created_at' => now(),
        'updated_at' => now(),
    ]))->toThrow(QueryException::class, 'tax_determinations_vies_same_tenant');
});

it('a bizonyíték nem lóghat MÁS bérlő döntésén', function () {
    // Ez a horgony egyáltalán nem volt mérve. Nélküle a `tax_determination_id`
    // semmilyen idegen kulccsal nem rendelkezik: a bizonyíték nem létező vagy
    // idegen döntésen lóghat, és a kaszkádos törlés is elvész.
    expect(fn () => DB::table('tax_evidences')->insert([
        'id' => (string) Str::uuid(),
        'tenant_id' => $this->tenant->id,
        'tax_determination_id' => (string) Str::uuid(),
        'kind' => 'billing_address',
        'country' => 'AT',
        'created_at' => now(),
        'updated_at' => now(),
    ]))->toThrow(QueryException::class, 'tax_evidences_determination_same_tenant');
});

it('a döntés nem hivatkozhat NEM LÉTEZŐ kulcssorra', function () {
    // Ez teszi a spec „a bizonylat a tax_rate_id-t tárolja, nem a százalékot"
    // ígéretét rekonstruálhatóvá. Horgony nélkül a döntés soha nem létezett
    // sorra mutathat.
    expect(fn () => DB::table('tax_determinations')->insert([
        'id' => (string) Str::uuid(),
        'tenant_id' => $this->tenant->id,
        'billing_document_id' => $this->createBillingDocument($this->tenant->id),
        'treatment' => 'oss',
        'place_of_supply' => 'AT',
        'tax_rate_id' => (string) Str::uuid(),
        'rate_bps' => 2_000,
        'vies_check_id' => null,
        'reference' => 'oss',
        'review_reason' => null,
        'grounds' => 'evidence',
        'decided_at' => now(),
        'created_at' => now(),
        'updated_at' => now(),
    ]))->toThrow(QueryException::class, 'tax_rate_id');
});

/*
 * Ide tartozna egy teszt arra, hogy egy HIVATKOZOTT kulcssort nem lehet
 * kihúzni a döntés alól (`restrictOnDelete`). Nem írható meg ebben a
 * készletben, és az ok maga is tanulság:
 *
 * a kulcstáblát csak a tulajdonosi kapcsolat írhatja, az viszont a teszt
 * tranzakcióján KÍVÜL van — a DELETE ezért egy másik kapcsolat még nyitott
 * tranzakciójára várna, ami épp a rá mutató `tax_determinations` sort tartja.
 * Egyik oldal sem tud lépni, és a készlet NEM elbukik, hanem beáll. Ez a
 * legrosszabb mód, ahogy egy tesztsegéd hibás lehet, és egyszer már órákat vitt
 * el belőle.
 *
 * A beszúrás oldali fele (nem létező kulcsra nem hivatkozhat döntés) mérve van
 * fent; a törlés oldali a `ventpay:verify-deployment` hatókörébe tartozik, ami
 * valódi adatbázison, tranzakció nélkül fut.
 */

it('a PDF-ből másolt nem törhető szóközt és a kötőjelet is kezeli', function () {
    // „Ahogy az emberek írják" — és a PDF-ből másolt szám U+00A0-t hordoz, a
    // kézzel írt pedig kötőjelet. A sima `\s+` egyiket sem vágta, tehát a
    // docblock többet ígért, mint amit a kód tett.
    foreach (["HU\u{00A0}12345678", 'HU-12345678', 'HU.12345678', 'hu 12345678'] as $written) {
        expect(VatNumber::parse($written)->value)->toBe('HU12345678');
    }
});

it('a hibás prefix-leképzés is a HÍVÁS ELŐTT derül ki', function () {
    config()->set('ventpay.tax.vat_prefix_countries', ['EL' => 'GRC']);

    expect(fn () => VatNumber::parse('EL123456789')->country())
        ->toThrow(InvalidArgumentException::class, 'not an ISO 3166-1 alpha-2 country code');
});

it('a nem hozzárendelt országkódokat is elutasítja — nem csak a VAT-prefixeket', function () {
    // Az `EL` elutasítása egyelemű tiltólista volt. Minden MÁS kétbetűs pár
    // átment, és mivel egyik sincs a tagállamlistán, mind az `outside_scope`
    // ágra futott: NULLA százalék, önmagával konzisztens bizonyítékkal, soha
    // el nem bírálva. Egy spanyol fogyasztó, akinek az országa `SP`-ként
    // érkezik — elterjedt nem-ISO alias —, 21% helyett 0%-ot kapna.
    foreach (['SP', 'UK', 'XI', 'ZZ', 'QQ'] as $notACountry) {
        expect(fn () => refusal_context($notACountry))
            ->toThrow(InvalidArgumentException::class, 'ISO 3166-1');
    }

    // A valódiak viszont átmennek.
    foreach (['ES', 'GB', 'GR', 'HU', 'US'] as $country) {
        expect(refusal_context($country)->customerCountry)->toBe($country);
    }
});

it('a bizonyíték országa is a szabvány ellen ellenőrzött', function () {
    // Enélkül minden görög vevő, akinek a bizonyíték-csővezetéke a VAT-prefixet
    // adja, örökre az elbírálási sorban áll: EL bizonyíték GR ország mellett.
    expect(fn () => new Evidence(EvidenceKind::BillingAddress, 'EL'))
        ->toThrow(InvalidArgumentException::class, 'VAT number prefix')
        ->and(fn () => new Evidence(EvidenceKind::BillingAddress, 'XI'))
        ->toThrow(InvalidArgumentException::class, 'ISO 3166-1');
});

it('az ír örökölt adószámalakot elfogadja', function () {
    // IE1+23456A: kivezetés alatt, de a meglévő regisztrációk élnek, és a
    // Bizottság formátumleírása ma is tartalmazza. Elutasítva az ilyen vevőt
    // EGYÁLTALÁN nem lehetne kiszámlázni — a kontextus dobna, mielőtt a motor
    // elindul.
    expect(VatNumber::parse('IE1+23456A')->value)->toBe('IE1+23456A')
        ->and(VatNumber::parse('IE1*23456A')->country())->toBe('IE');
});

/**
 * Egy hivatkozott ellenőrzés, megadott tartalommal.
 */
function cited_check(string $tenantId, bool $valid, string $country): string
{
    $id = (string) Str::uuid();

    DB::table('vies_checks')->insert([
        'id' => $id,
        'tenant_id' => $tenantId,
        'vat_number' => $country.'123456789',
        'country' => $country,
        'requested_at' => now(),
        'valid' => $valid,
        'consultation_number' => 'WAPI-X',
        'created_at' => now(),
        'updated_at' => now(),
    ]);

    return $id;
}

function reverse_charge_citing(string $checkId): TaxDecision
{
    return new TaxDecision(
        treatment: TaxTreatment::ReverseCharge,
        placeOfSupply: 'AT',
        taxRateId: null,
        rateBps: 0,
        taxAmount: Money::of(0, new Currency('EUR', 2)),
        evidence: [],
        viesCheckId: $checkId,
        grounds: DecisionGrounds::VerifiedVatNumber,
    );
}

it('a rögzítő elutasítja a MÁS ORSZÁG ellenőrzésére hivatkozó döntést', function () {
    // Külön teszt az őr két feléhez. Az előző változat egyetlen sort írt be,
    // ami EGYSZERRE volt érvénytelen ÉS más országé — tehát bármelyik feltétel
    // törölhető volt a kódból, és ez a teszt zöld maradt. Mutációval mérve: két
    // külön eset kell hozzá.
    $checkId = cited_check($this->tenant->id, valid: true, country: 'DE');

    expect(fn () => app(TaxDeterminations::class)->record(null, reverse_charge_citing($checkId)))
        ->toThrow(LogicException::class);
});

it('a rögzítő elutasítja az ÉRVÉNYTELEN ellenőrzésre hivatkozó döntést', function () {
    $checkId = cited_check($this->tenant->id, valid: false, country: 'AT');

    expect(fn () => app(TaxDeterminations::class)->record(null, reverse_charge_citing($checkId)))
        ->toThrow(LogicException::class);
});

it('a megfelelő ellenőrzésre hivatkozó döntést viszont elfogadja', function () {
    $checkId = cited_check($this->tenant->id, valid: true, country: 'AT');

    $id = app(TaxDeterminations::class)->record(null, reverse_charge_citing($checkId));

    expect(DB::table('tax_determinations')->where('id', $id)->value('grounds'))
        ->toBe('verified_vat_number');
});

it('a BELFÖLDI adószámra alapozott döntés bizonyíték nélkül is rögzíthető', function () {
    // A motor szerint a belföldi adószám önmagában alap; a rögzítő korábban
    // ezt nem tudta felismerni, mert csak bizonyítéksort vagy VIES-sort
    // keresett — belföldön viszont egyik sincs. A motor és a rögzítő így
    // ellentmondott egymásnak, és az első magyar B2B bizonylat, amihez a hívó
    // nem gyűjt jelzést, kezeletlen kivétellel vitte volna el a futást.
    $id = app(TaxDeterminations::class)->record(null, new TaxDecision(
        treatment: TaxTreatment::Domestic,
        placeOfSupply: 'HU',
        taxRateId: $this->loadTaxRate('HU', 'standard', 2_700),
        rateBps: 2_700,
        taxAmount: Money::of(2_700, new Currency('EUR', 2)),
        evidence: [],
        grounds: DecisionGrounds::DomesticVatNumber,
    ));

    expect(DB::table('tax_determinations')->where('id', $id)->value('grounds'))
        ->toBe('domestic_vat_number');
});

it('de a belföldi alapra hivatkozó döntés MÁS országra nem rögzíthető', function () {
    expect(fn () => app(TaxDeterminations::class)->record(null, new TaxDecision(
        treatment: TaxTreatment::Oss,
        placeOfSupply: 'AT',
        taxRateId: $this->loadTaxRate('AT', 'standard', 2_000),
        rateBps: 2_000,
        taxAmount: Money::of(2_000, new Currency('EUR', 2)),
        evidence: [],
        grounds: DecisionGrounds::DomesticVatNumber,
    )))->toThrow(LogicException::class);
});

it('az ISO-lista mérete rögzített — egy kieső sor nem csúszhat át', function () {
    // Egy merge-konfliktusban elveszett ország csak akkor bukna ki, ha
    // történetesen szerepel egy tesztben. A darabszám olcsó őr: a lista az
    // ISO 3166-1 alpha-2 hivatalosan hozzárendelt kódjait tartalmazza.
    $assigned = (new ReflectionClass(CountryCode::class))->getConstant('ASSIGNED');

    expect($assigned)->toHaveCount(249)
        ->and($assigned)->toBe(array_values(array_unique($assigned)))
        ->and($assigned)->toBe([...$assigned]);

    $sorted = $assigned;
    sort($sorted);

    expect($assigned)->toBe($sorted);
});

it('a kisbetűs országkód NORMALIZÁLVA tárolódik, nem hamis okkal bukik el', function () {
    // Érvényesítve, de nyersen eltárolva a `de` semmivel nem egyezett — sem a
    // tagállamlistával, sem a bizonyítékkal, ami nagybetűt követel —, tehát a
    // bizonylat elbírálásra ment egy HAMIS okkal: „ellentmondó bizonyíték",
    // miközben a bizonyítékkal semmi baj nem volt.
    $context = new TaxContext(
        customerCountry: ' de ',
        isBusiness: false,
        vatNumber: null,
        evidence: [new Evidence(EvidenceKind::BillingAddress, 'de')],
        amount: Money::of(10_000, new Currency('EUR', 2)),
        suppliedOn: '2026-04-10',
    );

    expect($context->customerCountry)->toBe('DE')
        ->and($context->evidence[0]->country)->toBe('DE');
});

it('egy valódi ISO-kód nem tűnik el attól, hogy prefix-leképzés kulcsa lesz', function () {
    // Monaco jön egyszer: az `MC` ÁFA-célból Franciaország, de valódi ISO-kód.
    // Vakon elutasítva minden monacói vevő a határon dobna — a hibaüzenet
    // pedig azt mondaná, használjon `FR`-t, ami a teljesítés helyét is átírná.
    config()->set('ventpay.tax.vat_prefix_countries', ['EL' => 'GR', 'MC' => 'FR']);

    expect(CountryCode::parse('MC')->value)->toBe('MC')
        ->and(fn () => CountryCode::parse('EL'))->toThrow(InvalidArgumentException::class);
});

it('az őr a BIZONYÍTÉKOS úton is fut, nem csak üres bizonyítéknál', function () {
    // Ez volt a rés: az ellenőrzés csak akkor futott, ha nem volt bizonyíték —
    // vagyis a hétköznapi bizonylaton soha. Egy fordított adózású döntés, ami
    // egy-két jelzést is hordoz, teljesen kihagyta, és vele azt a követelményt,
    // hogy a hivatkozott ellenőrzés érvényes és a megfelelő országé legyen.
    $checkId = cited_check($this->tenant->id, valid: false, country: 'AT');

    expect(fn () => app(TaxDeterminations::class)->record(null, new TaxDecision(
        treatment: TaxTreatment::ReverseCharge,
        placeOfSupply: 'AT',
        taxRateId: null,
        rateBps: 0,
        taxAmount: Money::of(0, new Currency('EUR', 2)),
        evidence: [new Evidence(EvidenceKind::BillingAddress, 'AT')],
        viesCheckId: $checkId,
        grounds: DecisionGrounds::VerifiedVatNumber,
    )))->toThrow(LogicException::class);
});

it('a bizonyítékra hivatkozó döntésnek TÉNYLEG kell bizonyíték', function () {
    expect(fn () => app(TaxDeterminations::class)->record(null, new TaxDecision(
        treatment: TaxTreatment::Oss,
        placeOfSupply: 'AT',
        taxRateId: $this->loadTaxRate('AT', 'standard', 2_000),
        rateBps: 2_000,
        taxAmount: Money::of(2_000, new Currency('EUR', 2)),
        evidence: [],
        grounds: DecisionGrounds::Evidence,
    )))->toThrow(LogicException::class);
});

it('a megerősített alap ELLENŐRZÉST is kell hogy nevezzen', function () {
    // A `ViesOutcome` megengedi a valid=true + checkId=null párost, tehát egy
    // jövőbeli adapter vagy gyorsítótár-ág elég hozzá, hogy hivatkozás nélküli
    // „megerősített" alap kerüljön a sorba.
    //
    // BIZONYÍTÉKKAL, szándékosan: bizonyíték nélkül a döntés a másik ágon is
    // elbukna, tehát a teszt nem ezt a feltételt mérné.
    expect(fn () => app(TaxDeterminations::class)->record(null, new TaxDecision(
        treatment: TaxTreatment::ReverseCharge,
        placeOfSupply: 'AT',
        taxRateId: null,
        rateBps: 0,
        taxAmount: Money::of(0, new Currency('EUR', 2)),
        evidence: [new Evidence(EvidenceKind::BillingAddress, 'AT')],
        viesCheckId: null,
        grounds: DecisionGrounds::VerifiedVatNumber,
    )))->toThrow(LogicException::class);

    // És a rögzítés egészében visszagördül — nem fél sor marad. (Ezt az
    // alkalmazás tranzakciója adja, nem egy kényszer: a sémában nincs olyan
    // szabály, ami a `verified_vat_number` alapot nem-null hivatkozáshoz
    // kötné, és ezt jobb kimondani, mint úgy tenni, mintha lenne.)
    expect(DB::table('tax_determinations')->count())->toBe(0);
});

it('a döntés nem hordozhat alapot megnevezetlenül, és jelölést sem akárhol', function () {
    // A TaxDecision saját invariánsai, olvasható kivétellel — enélkül nyers
    // Postgres-üzenet jönne a rögzítés pillanatában, a számlázási futás
    // közepén, miközben minden más invariáns itt olvasható hibát ad.
    expect(fn () => new TaxDecision(
        treatment: TaxTreatment::Oss,
        placeOfSupply: 'AT',
        taxRateId: null,
        rateBps: 0,
        taxAmount: Money::of(0, new Currency('EUR', 2)),
        evidence: [],
    ))->toThrow(InvalidArgumentException::class, 'what established it');

    expect(fn () => new TaxDecision(
        treatment: TaxTreatment::Domestic,
        placeOfSupply: 'HU',
        taxRateId: null,
        rateBps: 0,
        taxAmount: Money::of(0, new Currency('EUR', 2)),
        evidence: [],
        reviewReason: ReviewReason::VerificationUnavailable,
        grounds: DecisionGrounds::DomesticVatNumber,
    ))->toThrow(InvalidArgumentException::class, 'only on an OSS treatment');

    expect(fn () => new TaxDecision(
        treatment: TaxTreatment::ManualReview,
        placeOfSupply: null,
        taxRateId: null,
        rateBps: 0,
        taxAmount: Money::of(0, new Currency('EUR', 2)),
        evidence: [],
    ))->toThrow(InvalidArgumentException::class, 'A review has to say why');
});

it('a kimaradás-kapcsoló csak a két értelmes értéket fogadja el', function () {
    // Bármi mást némán OSS-re fordítva: `reverse_charge`-ra állítva a rendszer
    // az ELLENKEZŐJÉT tette annak, amit kértek — minden határon átnyúló B2B
    // számlára rákerült a vevő tagállamának ÁFÁ-ja, a kimaradás teljes hosszán,
    // szándékos döntésnek látszó jelöléssel.
    $this->loadTaxRate('HU', 'standard', 2_700);
    $this->loadTaxRate('DE', 'standard', 1_900);

    config()->set('ventpay.tax.vies_unavailable_treatment', 'reverse_charge');

    app()->instance(Vies::class, new class implements Vies
    {
        public function check(string $vatNumber): ViesOutcome
        {
            throw ViesUnavailable::because('teszt');
        }
    });
    // A kontraktus `scoped`, tehát a korábban feloldott motor a RÉGI Vies-t
    // tartja. Mindkét kulcsot el kell felejteni, különben a teszt a saját
    // konténer-gyorsítótárát méri.
    app()->forgetInstance(TaxEngine::class);
    app()->forgetInstance(RuleTaxEngine::class);

    $engine = app()->make(RuleTaxEngine::class);

    expect(fn () => $engine->determine(new TaxContext(
        customerCountry: 'DE',
        isBusiness: true,
        vatNumber: 'DE123456789',
        evidence: [
            new Evidence(EvidenceKind::BillingAddress, 'DE'),
            new Evidence(EvidenceKind::PaymentMethodCountry, 'DE'),
        ],
        amount: Money::of(10_000, new Currency('EUR', 2)),
        suppliedOn: '2026-04-10',
    )))->toThrow(RuntimeException::class, "only 'manual_review' and 'oss'");
});

it('a bizonyíték országa a CHECK-en is fennakad, nem csak a típus hosszán', function () {
    // A `203.0.113.7` a `char(2)` HOSSZÁN bukik el, nem a CHECK-en — tehát a
    // „nyers IP-t a CHECK zárja" állítás a típusra támaszkodott. Amit CSAK a
    // CHECK fog: a kétkarakteres, de nem nagybetűs alak.
    $id = app(TaxDeterminations::class)->record(null, new TaxDecision(
        treatment: TaxTreatment::Oss,
        placeOfSupply: 'AT',
        taxRateId: $this->loadTaxRate('AT', 'standard', 2_000),
        rateBps: 2_000,
        taxAmount: Money::of(2_000, new Currency('EUR', 2)),
        evidence: [new Evidence(EvidenceKind::BillingAddress, 'AT')],
        grounds: DecisionGrounds::Evidence,
    ));

    foreach (['de', '12', 'a1'] as $notACountry) {
        expect(fn () => DB::transaction(fn () => DB::table('tax_evidences')->insert([
            'id' => (string) Str::uuid(),
            'tenant_id' => $this->tenant->id,
            'tax_determination_id' => $id,
            'kind' => 'ip_country',
            'country' => $notACountry,
            'created_at' => now(),
            'updated_at' => now(),
        ])))->toThrow(QueryException::class, 'tax_evidences_country_shape');
    }

    expect(fn () => DB::transaction(fn () => DB::table('tax_evidences')->insert([
        'id' => (string) Str::uuid(),
        'tenant_id' => $this->tenant->id,
        'tax_determination_id' => $id,
        'kind' => 'gyanu',
        'country' => 'AT',
        'created_at' => now(),
        'updated_at' => now(),
    ])))->toThrow(QueryException::class, 'tax_evidences_kind_allowed');
});

it('az ÜRES érvényességi tartományt is elutasítja a séma', function () {
    // `valid_to = valid_from − 1` üres tartományt épít, ami SEMMIVEL nem fed át
    // — tehát a kizárási kényszer átengedi. Csak a `period_ordered` CHECK fogja,
    // és arra eddig nem volt eset: a fordított tartományt a daterange maga
    // dobta, ami elfedte, hogy a CHECK-nek is van dolga.
    expect(fn () => DB::transaction(fn () => DB::connection('pgsql_owner')->table('tax_rates')->insert([
        'id' => (string) Str::uuid(), 'country' => 'AT', 'kind' => 'standard', 'rate_bps' => 2_000,
        'valid_from' => '2026-07-01', 'valid_to' => '2026-06-30', 'source' => 'teszt',
        'created_at' => now(), 'updated_at' => now(),
    ])))->toThrow(QueryException::class, 'tax_rates_period_ordered');
});

it('a kulcstábla alakkényszerei is élnek', function () {
    $row = [
        'country' => 'AT', 'kind' => 'standard', 'rate_bps' => 2_000,
        'valid_from' => '2026-07-01', 'valid_to' => null, 'source' => 'teszt',
        'created_at' => now(), 'updated_at' => now(),
    ];

    expect(fn () => DB::transaction(fn () => DB::connection('pgsql_owner')->table('tax_rates')
        ->insert(['id' => (string) Str::uuid()] + ['country' => 'at'] + $row)))
        ->toThrow(QueryException::class, 'tax_rates_country_shape')
        ->and(fn () => DB::transaction(fn () => DB::connection('pgsql_owner')->table('tax_rates')
            ->insert(['id' => (string) Str::uuid(), 'kind' => 'kedvezmenyes'] + $row)))
        ->toThrow(QueryException::class, 'tax_rates_kind_allowed');
});

it('a VIES-sor alakkényszerei is élnek', function () {
    $row = [
        'tenant_id' => $this->tenant->id, 'vat_number' => 'DE123456789', 'country' => 'DE',
        'requested_at' => now(), 'valid' => true, 'consultation_number' => 'W',
        'created_at' => now(), 'updated_at' => now(),
    ];

    expect(fn () => DB::transaction(fn () => DB::table('vies_checks')
        ->insert(['id' => (string) Str::uuid(), 'country' => 'de'] + $row)))
        ->toThrow(QueryException::class, 'vies_checks_country_shape')
        ->and(fn () => DB::transaction(fn () => DB::table('vies_checks')
            ->insert(['id' => (string) Str::uuid(), 'vat_number' => 'de 1'] + $row)))
        ->toThrow(QueryException::class, 'vies_checks_vat_shape');
});

it('a döntés teljesítési helye is alakhoz kötött', function () {
    expect(fn () => DB::transaction(fn () => DB::table('tax_determinations')->insert([
        'id' => (string) Str::uuid(), 'tenant_id' => $this->tenant->id,
        'billing_document_id' => (string) Str::uuid(), 'treatment' => 'oss',
        'place_of_supply' => 'at', 'tax_rate_id' => $this->loadTaxRate('AT', 'standard', 2_000),
        'rate_bps' => 2_000, 'vies_check_id' => null, 'reference' => 'oss',
        'review_reason' => null, 'grounds' => 'evidence',
        'decided_at' => now(), 'created_at' => now(), 'updated_at' => now(),
    ])))->toThrow(QueryException::class, 'tax_determinations_place_shape');
});
