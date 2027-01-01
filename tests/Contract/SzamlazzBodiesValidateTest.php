<?php

declare(strict_types=1);

use App\Modules\Invoicing\Domain\Contracts\Invoicer;
use App\Modules\Invoicing\Domain\Invoicing\CorrectionRequest;
use App\Modules\Invoicing\Domain\Invoicing\FiscalParty;
use App\Modules\Invoicing\Domain\Invoicing\StornoRequest;
use App\Modules\Invoicing\Domain\RequestNotBuildable;
use App\Modules\Invoicing\Infrastructure\SzamlazzHuInvoicer;
use App\Modules\Platform\Domain\Contracts\TenantContext;
use App\Modules\Platform\Domain\Tenancy\Mode;
use App\Modules\Platform\Infrastructure\Eloquent\Tenant;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Tests\Concerns\BuildsFiscalRequests;
use Tests\Concerns\RefreshesSchema;

uses(RefreshesSchema::class, BuildsFiscalRequests::class);

/**
 * Amit a szolgáltatónak küldünk, az ÉRVÉNYES a szolgáltató sémája szerint.
 *
 * Ez a teszt egy konkrét kudarcból született, és a kudarc az enyém volt. Az
 * előző kör elolvasta az XSD-t és az elemeket helyesen írta át — **de
 * névtér nélkül**, és a négy séma mindegyike `targetNamespace`-szel és
 * `elementFormDefault="qualified"`-del van deklarálva. A generált törzsek így
 * egyetlen sémának sem feleltek meg. A második reviewer `xmllint`-tel mérte
 * meg, én nem.
 *
 * Ugyanez fogta meg a két LEKÉRDEZŐ törzset is: az `xmlszamlaxml` és az
 * `xmlszamlapdf` LAPOS — nincs bennük `beallitasok` és `fejlec` —, a
 * megosztott törzs pedig mindkettőbe becsomagolta őket. A visszakérdezés az
 * egyetlen dolog, ami egy időtúllépés után megakadályozza a második valódi
 * számlát.
 *
 * *Egy séma elolvasása nem ugyanaz, mint a séma szerint mérni.* A négy XSD
 * ezért fixtúra a repóban, és ezért validál ez a teszt igaziból — nem azért,
 * mert nem hiszek az olvasásnak, hanem mert az olvasás egyszer már átsiklott
 * afölött, ami minden számlát elutasított volna.
 *
 * A fixtúrák a szolgáltató közzétett sémái, ahogy 2026-09-21-én álltak. Hogy
 * MA is ezek-e, az a HUMAN-QUEUE #3 dolga; hogy amit küldünk, EZEKNEK
 * megfelel, az ezé a tesztté.
 */
beforeEach(function () {
    config()->set('ventpay.invoicing.driver', 'szamlazz');
    config()->set('ventpay.live.invoicing', true);
    config()->set('ventpay.invoicing.szamlazz.endpoint', 'https://szamlazz.example/szamla/');
    config()->set('ventpay.invoicing.szamlazz.allowed_hosts', ['szamlazz.example']);
    config()->set('ventpay.invoicing.szamlazz.agent_key', 'teszt-agent-kulcs');

    $this->context = app(TenantContext::class);
    $this->tenant = Tenant::create(['slug' => 'alpha', 'name' => 'Alpha', 'timezone' => 'Europe/Budapest']);
    $this->context->bind($this->tenant->id, Mode::Live);
});

/**
 * A MULTIPART MEZŐNÉV, amin a kérés kiment.
 *
 * Az Agent API műveletenként MÁS mezőnevet vár, és mindegy, mennyire szabályos
 * a törzs, ha a számlakészítő művelethez érkezik be egy sztornó. Ez a teszt
 * azért olvassa ki a burkot, amit a `sent_body()` szándékosan eldob: a burok
 * is a kontraktus része.
 */
function sent_action(): string
{
    $body = '';

    Http::assertSent(function (Request $request) use (&$body): bool {
        $body = (string) $request->body();

        return true;
    });

    preg_match('/name="(action-[a-z_]+)"/', $body, $matches);

    return $matches[1] ?? '';
}

/**
 * A törzs, ahogy a dróton ment.
 */
function sent_body(): string
{
    $body = '';

    Http::assertSent(function (Request $request) use (&$body): bool {
        $body = (string) $request->body();

        return true;
    });

    // A multipart burok nem a mi dolgunk: az XML a részek között áll.
    $start = strpos($body, '<?xml');
    $end = strrpos($body, '>');

    expect($start)->not->toBeFalse('Nincs XML a kérésben.');

    return substr($body, (int) $start, ((int) $end) - ((int) $start) + 1);
}

/**
 * Validálás a szolgáltató SAJÁT sémája ellen.
 *
 * `DOMDocument::schemaValidate()`, nem `xmllint`: az első alakom egy KÜLSŐ
 * PARANCSOT hívott, ami a fejlesztői gépen ott van, a CI konténerében nem —
 * és `exec()` egy hiányzó binárisra nem hibázik, hanem nullát ad vissza
 * kimenet nélkül. A teszt tehát nem „nem futott le"-t mondott, hanem
 * ELBUKOTT, üres üzenettel; ha a visszatérés sorrendje fordított lett volna,
 * NÉMÁN ZÖLD lett volna, és pont az a hét teszt nem mér semmit, amelyik
 * azért íródott, mert az olvasás átsiklott valamin.
 *
 * A libxml a PHP-ban van, ugyanaz a könyvtár, mint amit az `xmllint` hív.
 * Egy validátornak nem lehet telepítési feltétele.
 */
function validates_against(string $xml, string $schema): bool
{
    $xsd = base_path("tests/Fixtures/szamlazz-xsd/{$schema}.xsd");

    expect(is_file($xsd))->toBeTrue("Nincs séma-fixtúra: {$schema}.xsd");

    $previous = libxml_use_internal_errors(true);
    libxml_clear_errors();

    $document = new DOMDocument;
    $document->loadXML($xml);

    $valid = $document->schemaValidate($xsd);

    // A hibaüzenet a teszt legértékesebb része: megmondja, MELYIK elem hol
    // nem várt, ami a séma szerinti sorrendnél az egyetlen használható nyom.
    $errors = array_map(
        fn (LibXMLError $error): string => trim($error->message).' (sor '.$error->line.')',
        libxml_get_errors(),
    );

    libxml_clear_errors();
    libxml_use_internal_errors($previous);

    expect($valid)->toBeTrue(implode("\n", $errors));

    return true;
}

it('a SZÁMLA törzse érvényes az xmlszamla séma szerint', function () {
    Http::fake(['szamlazz.example/*' => Http::response(szamlazz_response())]);

    app(Invoicer::class)->issue($this->fiscalInvoiceRequest());

    expect(validates_against(sent_body(), 'xmlszamla'))->toBeTrue();
});

it('a HELYESBÍTŐ törzse is érvényes — a negatív tételekkel együtt', function () {
    Http::fake(['szamlazz.example/*' => Http::response(szamlazz_response())]);

    app(Invoicer::class)->correct(new CorrectionRequest(
        number: '2026-A-1',
        reason: 'Részleges visszatérítés',
        amounts: $this->fiscalAmounts(5_000, 1_063),
        buyer: $this->fiscalBuyer(),
        fulfilmentDate: '2026-04-10',
        dueDate: '2026-04-10',
        paymentMethod: 'Bankkártya',
        language: 'hu',
        documentReference: 'credit:c1',
        idempotencyKey: 'corr-1',
    ));

    expect(validates_against(sent_body(), 'xmlszamla'))->toBeTrue();
});

it('a FORDÍTOTT ADÓZÁSÚ számla is érvényes — az eusAfa a helyén van', function () {
    // Ez az elem a `fejlec` sorrendjének a végén áll, és egy rossz helyre
    // tett elem ugyanúgy elutasítás, mint egy hiányzó.
    Http::fake(['szamlazz.example/*' => Http::response(szamlazz_response())]);

    app(Invoicer::class)->issue($this->fiscalInvoiceRequest([
        'amounts' => $this->fiscalAmounts(10_000, 0),
        'taxReference' => 'Fordított adózás — 2006/112/EK irányelv 196. cikk, Áfa tv. 37. § (1)',
        'outsideHungarianVat' => true,
    ]));

    $body = sent_body();

    expect(validates_against($body, 'xmlszamla'))->toBeTrue()
        ->and($body)->toContain('<eusAfa>true</eusAfa>');
});

it('a közösségi adószámos vevő is érvényes — az adoszamEU a séma helyén, a TEST előtag a fejlécben (#119, A3)', function () {
    Http::fake(['szamlazz.example/*' => Http::response(szamlazz_response())]);
    config()->set('ventpay.invoicing.szamlazz.test_agent_key', 'teszt-fiok-kulcs');

    app(TenantContext::class)->runFor($this->tenant->id, fn () => app(Invoicer::class)->issue($this->fiscalInvoiceRequest([
        'buyer' => new FiscalParty('Beispiel GmbH', '10115', 'Berlin', 'Hauptstr. 1', 'DE', taxNumber: null, euVatNumber: 'DE123456789'),
        'amounts' => $this->fiscalAmounts(10_000, 0),
        'taxReference' => 'Fordított adózás — 2006/112/EK irányelv 196. cikk, Áfa tv. 37. § (1)',
        'outsideHungarianVat' => true,
    ])), Mode::Test);

    $body = sent_body();

    expect(validates_against($body, 'xmlszamla'))->toBeTrue()
        ->and($body)->toContain('<adoszamEU>DE123456789</adoszamEU>')
        ->and($body)->toContain('<szamlaszamElotag>TEST</szamlaszamElotag>');
});

it('a SZTORNÓ törzse érvényes az xmlszamlast séma szerint', function () {
    Http::fake(['szamlazz.example/*' => Http::response(szamlazz_response())]);

    app(Invoicer::class)->storno(new StornoRequest(
        number: '2026-A-1',
        reason: 'teljes visszatérítés',
        documentReference: 'credit:c1',
        idempotencyKey: 'st-1',
    ));

    expect(validates_against(sent_body(), 'xmlszamlast'))->toBeTrue();
});

it('a VISSZAKÉRDEZÉS törzse érvényes — és LAPOS, nem beallitasok/fejlec', function () {
    // A duplikátum-védelem egyetlen mechanizmusa. Sémahibával elutasítva a
    // kibocsátás soha nem zárul le, mert a hibakód nem a „nincs ilyen"
    // kódok között van.
    Http::fake(['szamlazz.example/*' => Http::response(szamlazz_response())]);

    app(Invoicer::class)->findByReference('BD-1');

    $body = sent_body();

    expect(validates_against($body, 'xmlszamlaxml'))->toBeTrue()
        ->and($body)->not->toContain('<beallitasok>')
        ->and($body)->not->toContain('<fejlec>');
});

it('a PDF-LEKÉRÉS törzse érvényes — a kötelező valaszVerzio-val', function () {
    // Enélkül a PDF-archiválás véglegesen bukna, és a nyolcéves megőrzési
    // kötelezettség mögött nem állna dokumentum. Hogy MILYEN verzióval, az a
    // következő teszt — a séma azt mondta meg, hogy KELL, nem azt, hogy mi.
    Http::fake(['szamlazz.example/*' => Http::response(szamlazz_response())]);

    app(Invoicer::class)->fetchPdf('2026-A-1');

    expect(validates_against(sent_body(), 'xmlszamlapdf'))->toBeTrue();
});

it('a SZTORNÓ visszakérdezése a KÜLSŐ AZONOSÍTÓRA keres, nem a rendelésszámra', function () {
    // Ez a séma két ténye egymás mellett, és külön-külön mindkettőt jól
    // olvastam: az `xmlszamlast`-nak NINCS `rendelesSzam` eleme — a sztornó
    // egyetlen saját hivatkozása a `beallitasok/szamlaKulsoAzon` —, az
    // `xmlszamlaxml` viszont KERESHET rá, saját elemként. A visszakérdezés
    // mégis a `rendelesSzam`-ot töltötte ki, amit a sztornó soha nem küldött
    // ki: a lekérdezés érvényes, elmegy, és üres kézzel jön vissza — MINDIG.
    //
    // Ez a legrosszabb fajta hiba ezen a ponton, mert úgy néz ki, mint egy
    // válasz. „Nincs ilyen bizonylat" a sztornónál azt jelenti, hogy nem
    // történt meg, tehát mehet még egyszer — egy már érvénytelenített számlára.
    // A mostani kód ezért állt meg emberre várva minden időtúllépés után; a
    // megállás helyes volt, de a visszakérdezés volt vak, nem a helyzet
    // megismerhetetlen.
    Http::fake(['szamlazz.example/*' => Http::response(szamlazz_response())]);

    app(Invoicer::class)->findByExternalKey('credit:c1');

    $body = sent_body();

    expect(validates_against($body, 'xmlszamlaxml'))->toBeTrue()
        ->and($body)->toContain('<szamlaKulsoAzon>credit:c1</szamlaKulsoAzon>')
        ->and($body)->not->toContain('<rendelesSzam>');
});

it('a NYELVEK listája a SÉMA értékkészlete — nem egy másolat, ami elcsúszhat', function () {
    // A `szamlaNyelve` felsorolt típus. Az adapter azért tart egy listát, hogy
    // egy elgépelt `SZAMLAZZ_LANGUAGE` ITT álljon meg, ne a szolgáltatónál egy
    // sorszámozandó bizonylat közben — de egy kézzel másolt lista pont attól
    // veszít értéket, hogy a séma változhat alatta. Ezért a sémából olvassuk
    // ki, és a kettőt egymáshoz mérjük.
    $xsd = new SimpleXMLElement((string) file_get_contents(base_path('tests/Fixtures/szamlazz-xsd/xmlszamla.xsd')));
    $xsd->registerXPathNamespace('xs', 'http://www.w3.org/2001/XMLSchema');

    /** @var array<int, SimpleXMLElement> $values */
    $values = $xsd->xpath('//xs:simpleType[@name="szamlaNyelveTipus"]//xs:enumeration');

    $fromSchema = array_map(fn (SimpleXMLElement $e): string => (string) $e['value'], $values);

    expect($fromSchema)->not->toBeEmpty();

    $reflection = new ReflectionClass(SzamlazzHuInvoicer::class);

    expect($reflection->getConstant('LANGUAGES'))->toBe($fromSchema);
});

it('a séma által NEM ismert nyelvre nem állít ki — a rendszer áll meg, nem a szolgáltató', function () {
    // `cs`, nem `cz`: a cseh ISO 639-1 kódja, amit a saját lokalizációnk
    // használ, és amit a szolgáltató NEM ismer. Pont az a fajta érték, ami
    // egy env-fájlban helyesnek látszik.
    config()->set('ventpay.invoicing.szamlazz.language', 'cs');

    // `RequestNotBuildable`: egy megépíthetetlen kérésnek saját útja van a
    // kiállításban — kísérletsor, hibakód a soron, hangos feladás a plafonon.
    // Egy `InvalidArgumentException` a catch-all ágra esne, ami elengedi a
    // bérletet és újradob, tehát a sor némán `pending` maradna.
    expect(fn () => app(Invoicer::class)->issue($this->fiscalInvoiceRequest(['language' => 'cs'])))
        ->toThrow(RequestNotBuildable::class, 'cs');

    Http::assertNothingSent();
});

it('a SZTORNÓ OKA rákerül a bizonylatra — a séma erre való mezőt ad', function () {
    // Az előző kör kihagyta, azzal az érveléssel, hogy semmi nem követeli
    // meg. Igaz volt és lényegtelen: a séma saját kommentje azt mondja a
    // `fejlec/megjegyzes`-ről, hogy „itt megadhatod szövegesen a sztornózás
    // okát", egy érvénytelenítés indoka pedig a vevőnek szól, nem nekünk. Ami
    // csak a mi adatbázisunkban áll, azt a vevő nem olvassa el.
    Http::fake(['szamlazz.example/*' => Http::response(szamlazz_response())]);

    app(Invoicer::class)->storno(new StornoRequest(
        '2026-A-1',
        "Téves\n kiállítás,   javítva",
        'credit:c1',
        'st-1',
    ));

    $body = sent_body();

    expect(validates_against($body, 'xmlszamlast'))->toBeTrue()
        // Egy sorba hajtva és vágva, mint minden más nyomtatott szöveg.
        ->and($body)->toContain('<megjegyzes>Téves kiállítás, javítva</megjegyzes>');
});

it('a NEM KIMONDOTT ok nem tesz üres mezőt a bizonylatra', function () {
    Http::fake(['szamlazz.example/*' => Http::response(szamlazz_response())]);

    app(Invoicer::class)->storno(new StornoRequest('2026-A-1', '  ', 'credit:c1', 'st-2'));

    $body = sent_body();

    expect(validates_against($body, 'xmlszamlast'))->toBeTrue()
        ->and($body)->not->toContain('<megjegyzes>');
});

it('MINDEN MŰVELET a SAJÁT multipart mezőnevén megy ki', function () {
    // A negyedik kör blokkolója, és ugyanaz a hibaosztály, mint a névtér: a
    // törzs szabályos volt, a BUROK nem. Az Agent API a művelet fajtáját a
    // multipart mező NEVÉBŐL olvassa ki, nem a gyökérelemből — egy sztornó,
    // ami a számlakészítő mezőn érkezik, `xmlszamla`-ként validálódna és
    // elutasítást kapna. Egy elutasítást pedig soha nem próbálunk újra: a
    // sztornó véglegesen elakadna, és vele az egész visszakérdezés.
    //
    // A `send()` már kapott egy fajtát; csak nem használta erre.
    Http::fake(['szamlazz.example/*' => Http::response(szamlazz_response())]);

    app(Invoicer::class)->issue($this->fiscalInvoiceRequest());
    expect(sent_action())->toBe('action-xmlagentxmlfile');

    Http::fake(['szamlazz.example/*' => Http::response(szamlazz_response())]);
    app(Invoicer::class)->storno(new StornoRequest('2026-A-1', 'teljes', 'credit:c1', 'st-1'));
    expect(sent_action())->toBe('action-szamla_agent_st');

    Http::fake(['szamlazz.example/*' => Http::response(szamlazz_query_response())]);
    app(Invoicer::class)->findByReference('BD-1');
    expect(sent_action())->toBe('action-szamla_agent_xml');

    Http::fake(['szamlazz.example/*' => Http::response(szamlazz_response())]);
    app(Invoicer::class)->fetchPdf('2026-A-1');
    expect(sent_action())->toBe('action-szamla_agent_pdf');
});

it('a SZÁMLA és a SZTORNÓ a XML VÁLASZT kéri — különben a törzs egy bináris PDF', function () {
    // `valaszVerzio` nélkül (vagy 1-gyel) a szolgáltató a PDF-et adja vissza
    // TÖRZSKÉNT, a számlaszámot pedig HTTP fejlécben. Az adapter `read()`-je
    // `xmlszamlavalasz`-t vár, tehát minden számlára „a válasz nem olvasható
    // XML"-t mondana — nyolc újrapróbálás, `abandoned` — MIKÖZBEN a
    // szolgáltatónál valódi, sorszámozott számla keletkezett.
    //
    // A kettes verzió az, ami XML-t ad, base64 PDF-fel a `<pdf>` elemben.
    Http::fake(['szamlazz.example/*' => Http::response(szamlazz_response())]);

    app(Invoicer::class)->issue($this->fiscalInvoiceRequest());

    $invoice = sent_body();

    expect(validates_against($invoice, 'xmlszamla'))->toBeTrue()
        ->and($invoice)->toContain('<valaszVerzio>2</valaszVerzio>');

    Http::fake(['szamlazz.example/*' => Http::response(szamlazz_response())]);

    app(Invoicer::class)->storno(new StornoRequest('2026-A-1', 'teljes visszatérítés', 'credit:c1', 'st-1'));

    $storno = sent_body();

    // A sztornónál a `valaszVerzio` helye MÁS a sémában (a `guardian` után,
    // nem a `szamlaLetoltesPld` után) — és egy rossz helyre tett elem ugyanúgy
    // elutasítás, mint egy hiányzó.
    expect(validates_against($storno, 'xmlszamlast'))->toBeTrue()
        ->and($storno)->toContain('<valaszVerzio>2</valaszVerzio>')
        // És NEM kéri a PDF-et a válaszba: a sztornó okirata külön, a saját
        // gyökerén jön le. Egy bináris válasz egy érvénytelenítésre az, amit
        // nem lehet elolvasni és nem lehet újrapróbálni.
        ->and($storno)->toContain('<szamlaLetoltes>false</szamlaLetoltes>');
});

it('a PDF-LEKÉRÉS is a XML választ kéri, nem a bináris törzset', function () {
    // Az előző kör ide `1`-et írt, és szerződéses teszttel meg is erősítette.
    // A séma tényleg KÖTELEZŐVÉ teszi az elemet — csak épp az `1` az, aminek a
    // törzse maga a PDF bájtsor. Az adapter XML-t olvas, tehát a lekérés
    // determinisztikusan elhasalt volna, és a nyolcéves megőrzés mögött nem
    // állt volna okirat. A séma elolvasása megválaszolta, hogy KELL; azt nem,
    // hogy MI.
    Http::fake(['szamlazz.example/*' => Http::response(szamlazz_response())]);

    app(Invoicer::class)->fetchPdf('2026-A-1');

    $body = sent_body();

    expect(validates_against($body, 'xmlszamlapdf'))->toBeTrue()
        ->and($body)->toContain('<valaszVerzio>2</valaszVerzio>');
});

it('a VEZÉRLŐKARAKTER nem jut ki a törzsbe — az ügyfél attól még számlázható', function () {
    // A `htmlspecialchars` az XML 1.0-ban tiltott vezérlőkaraktereket
    // ÉRINTETLENÜL hagyja, a vevő neve és címe pedig nem megy át a
    // `oneLine()`-on. Egy ilyen karakter az ügyfél nevében értelmezhetetlen
    // törzset ad → elutasítás → soha nem próbáljuk újra → az az ügyfél
    // egyszerűen nem számlázható, és a hibakód rá mutat, nem ránk.
    Http::fake(['szamlazz.example/*' => Http::response(szamlazz_response())]);

    app(Invoicer::class)->issue($this->fiscalInvoiceRequest([
        'buyer' => $this->fiscalBuyer("Teszt\x0BKft"),
    ]));

    $body = sent_body();

    expect(validates_against($body, 'xmlszamla'))->toBeTrue()
        ->and($body)->not->toContain("\x0B");
});

it('a ROSSZUL KÓDOLT név nem ÜRESEN megy ki — láthatóan rossz, nem láthatatlanul hiányzó', function () {
    // `\xE9` egy latin-1 „é", nem érvényes UTF-8. Ilyenkor a
    // `htmlspecialchars` `ENT_SUBSTITUTE` nélkül ÜRES stringet ad, a `/u`
    // módosítós `preg_replace` pedig `null`-t — vagyis egy latin-1-ből
    // importált vagy csonkolt vevőnév ÜRES `<nev>`-ként kerülne egy
    // sorszámozott, adóhatóságnak bejelentett bizonylatra.
    //
    // Ez rosszabb, mint az elutasítás: az elutasítás megáll és szól. Egy üres
    // név sikerül. A csere-karakter láthatóan rossz — arra egy ember rá tud
    // nézni.
    Http::fake(['szamlazz.example/*' => Http::response(szamlazz_response())]);

    app(Invoicer::class)->issue($this->fiscalInvoiceRequest([
        'buyer' => $this->fiscalBuyer("Vez\xE9r Kft"),
    ]));

    $body = sent_body();

    expect(validates_against($body, 'xmlszamla'))->toBeTrue()
        ->and($body)->not->toContain('<nev></nev>')
        // A jó bájtok megmaradnak: nem az egész nevet dobtuk el.
        ->and($body)->toContain('Vez');
});

it('MIND A NÉGY törzs megnevezi a SAJÁT névterét', function () {
    // Három különböző névtér, tehát egy közös konstans nem elég — és pont ez
    // volt az a részlet, ami fölött az olvasás átsiklott.
    $namespaces = [
        'xmlszamla' => 'http://www.szamlazz.hu/xmlszamla',
        'xmlszamlast' => 'http://www.szamlazz.hu/xmlszamlast',
        'xmlszamlaxml' => 'http://www.szamlazz.hu/xmlszamlaxml',
        'xmlszamlapdf' => 'http://www.szamlazz.hu/xmlszamlapdf',
    ];

    foreach ($namespaces as $root => $namespace) {
        $xsd = (string) file_get_contents(base_path("tests/Fixtures/szamlazz-xsd/{$root}.xsd"));

        expect($xsd)->toContain('targetNamespace="'.$namespace.'"')
            ->and($xsd)->toContain('elementFormDefault="qualified"');
    }
});

/**
 * A LEKÉRDEZÉS válasza — ami NEM `xmlszamlavalasz`.
 *
 * A dokumentáció szerint egy talált bizonylatra a gyökér `<szamla>`, és a
 * sorszám az `alap/szamlaszam` alatt áll; `xmlszamlavalasz` csak HIBÁRA jön,
 * `sikeres=false`-szal. Az adapter mindenhol az utóbbit várta, tehát a
 * visszakérdezés soha nem tudott „megtaláltam"-ot mondani — mindent
 * „nem tudtam megkérdezni"-nek olvasott, és a védelem, ami miatt létezik,
 * tétlen maradt.
 */
function szamlazz_query_response(string $number = '2026-A-1'): string
{
    // A NÉVTÉRREL, amit a dróton is visz. A SimpleXML property-elérése
    // alapértelmezett névtér mellett is működik, tehát ez nem defektet fed
    // el — de egy fixtúra, ami nem úgy néz ki, mint a valóság, előbb-utóbb
    // azt méri, amit mi találtunk ki, és ennek a packetnek pont ez volt a
    // három legsúlyosabb hibája.
    return '<?xml version="1.0" encoding="UTF-8"?>'
        .'<szamla xmlns="http://www.szamlazz.hu/szamla"><alap>'
        ."<szamlaszam>{$number}</szamlaszam>"
        .'<kelt>2026-04-10</kelt>'
        .'<tipus>SZ</tipus>'
        .'</alap></szamla>';
}

function szamlazz_response(string $number = '2026-A-1'): string
{
    return '<?xml version="1.0" encoding="UTF-8"?>'
        .'<xmlszamlavalasz xmlns="http://www.szamlazz.hu/xmlszamlavalasz"><sikeres>true</sikeres>'
        ."<szamlaszam>{$number}</szamlaszam>"
        .'<szamlanetto>10000</szamlanetto><szamlabrutto>12700</szamlabrutto>'
        .'<pdf>JVBERi0xLjQK</pdf>'
        .'</xmlszamlavalasz>';
}

it('a DEVIZÁS számla és helyesbítő is érvényes, a saját árfolyamával és a bank nevével (M6.16)', function (bool $correction) {
    Http::fake(['szamlazz.example/*' => Http::response(szamlazz_response())]);
    $eur = $this->fiscalAmounts(12_700, 2_700, 'EUR');
    $rate = $this->fiscalExchangeRate('397.530000');

    $correction
        ? app(Invoicer::class)->correct(new CorrectionRequest(
            number: '2026-A-1', reason: 'Részleges visszatérítés', amounts: $eur, buyer: $this->fiscalBuyer(),
            fulfilmentDate: '2026-04-10', dueDate: '2026-04-10', paymentMethod: 'Bankkártya', language: 'hu',
            documentReference: 'credit:eur', idempotencyKey: 'corr-eur', exchangeRate: $rate,
        ))
        : app(Invoicer::class)->issue($this->fiscalInvoiceRequest(['amounts' => $eur, 'exchangeRate' => $rate, 'taxReference' => 'Megjegyzés']));

    expect(validates_against($body = sent_body(), 'xmlszamla'))->toBeTrue()
        ->and($body)->toContain('<penznem>EUR</penznem>')
        ->toContain("<arfolyamBank>MNB</arfolyamBank>\n    <arfolyam>397.53</arfolyam>\n");
})->with(['számla' => [false], 'helyesbítő' => [true]]);

it('árfolyam nélkül devizás bizonylat NEM megy ki, forintoson pedig nincs árfolyam (M6.16)', function () {
    Http::fake(['szamlazz.example/*' => Http::response(szamlazz_response())]);

    expect(fn () => app(Invoicer::class)->issue($this->fiscalInvoiceRequest([
        'amounts' => $this->fiscalAmounts(12_700, 2_700, 'EUR'), 'exchangeRate' => null,
    ])))->toThrow(RequestNotBuildable::class, 'exchange rate');
    Http::assertNothingSent();

    app(Invoicer::class)->issue($this->fiscalInvoiceRequest());
    expect(sent_body())->not->toContain('arfolyam');
});
