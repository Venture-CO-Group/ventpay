<?php

declare(strict_types=1);

use App\Modules\Invoicing\Domain\Contracts\Invoicer;
use App\Modules\Invoicing\Domain\InvoicerRejected;
use App\Modules\Invoicing\Domain\InvoicerUnavailable;
use App\Modules\Invoicing\Domain\Invoicing\CorrectionRequest;
use App\Modules\Invoicing\Domain\Invoicing\FiscalAmounts;
use App\Modules\Invoicing\Domain\Invoicing\FiscalDocumentKind;
use App\Modules\Invoicing\Domain\Invoicing\FiscalParty;
use App\Modules\Invoicing\Domain\Invoicing\IssueInvoiceRequest;
use App\Modules\Invoicing\Domain\Invoicing\ProformaRequest;
use App\Modules\Invoicing\Domain\Invoicing\ReceiptRequest;
use App\Modules\Invoicing\Domain\Invoicing\StornoRequest;
use App\Modules\Platform\Domain\Contracts\TenantContext;
use App\Modules\Platform\Domain\Money\Currency;
use App\Modules\Platform\Domain\Money\Money;
use App\Modules\Platform\Domain\Tenancy\Mode;
use App\Modules\Platform\Infrastructure\Eloquent\Tenant;
use App\Support\Drivers\LiveDriverDisabled;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use LogicException;
use Tests\Concerns\BuildsFiscalRequests;
use Tests\Concerns\RefreshesSchema;

uses(RefreshesSchema::class, BuildsFiscalRequests::class);

/**
 * Specifikáció 13.3. Az adapter felelőssége, ami NEM szivároghat ki: az XML,
 * a karakterkódolás, a szolgáltató szótára és a hibakódok. A rendszer többi
 * része egy `FiscalDocumentResult`-ot lát.
 *
 * A fixtúrák NEM felvételek — a mezőneveket és a hibakódokat élesítés előtt a
 * hatályos Agent API dokumentáció ellen kell ellenőrizni (HUMAN-QUEUE #3).
 */
beforeEach(function () {
    config()->set('ventpay.invoicing.driver', 'szamlazz');
    config()->set('ventpay.live.invoicing', true);
    config()->set('ventpay.invoicing.szamlazz.endpoint', 'https://szamlazz.example/szamla/');
    // A szállított lista csak a valódi hosztot engedi; a teszt sajátja külön
    // engedély, nem a kapu kikapcsolása.
    config()->set('ventpay.invoicing.szamlazz.allowed_hosts', ['szamlazz.example']);
    config()->set('ventpay.invoicing.szamlazz.agent_key', 'teszt-agent-kulcs');

    $this->context = app(TenantContext::class);
    $this->tenant = Tenant::create(['slug' => 'alpha', 'name' => 'Alpha', 'timezone' => 'Europe/Budapest']);
    $this->context->bind($this->tenant->id, Mode::Live);
});

function szamlazz_request(array $overrides = []): IssueInvoiceRequest
{
    return test()->fiscalInvoiceRequest($overrides);
}

function szamlazz_ok(string $number = '2026-A-1', string $pdf = 'JVBERi0xLjQK'): string
{
    return '<?xml version="1.0" encoding="UTF-8"?>'
        .'<xmlszamlavalasz><sikeres>true</sikeres>'
        ."<szamlaszam>{$number}</szamlaszam>"
        .'<szamlanetto>31000</szamlanetto><szamlabrutto>31000</szamlabrutto>'
        ."<pdf>{$pdf}</pdf>"
        .'</xmlszamlavalasz>';
}

it('a sikeres kiállítás sorszámot és PDF-et ad vissza', function () {
    Http::fake(['szamlazz.example/*' => Http::response(szamlazz_ok())]);

    $result = app(Invoicer::class)->issue(szamlazz_request());

    expect($result->number)->toBe('2026-A-1')
        ->and($result->kind)->toBe(FiscalDocumentKind::Invoice)
        // A szolgáltató állította ki, tehát FISKÁLIS — ellentétben a null
        // driver számaival, amik sosem azok.
        ->and($result->isFiscal)->toBeTrue()
        ->and($result->pdf?->bytes)->not->toBeEmpty();
});

it('az AGENT KULCS a kérésbe megy, a válaszba és a naplóba SOHA', function () {
    Http::fake(['szamlazz.example/*' => Http::response(szamlazz_ok())]);

    app(Invoicer::class)->issue(szamlazz_request());

    Http::assertSent(function (Request $request): bool {
        // A kulcs benne van a törzsben — különben a hívás értelmetlen.
        expect($request->body())->toContain('teszt-agent-kulcs');

        return true;
    });
});

it('a HIBAKÓDOT elkülöníti a kimaradástól — a kettő mást jelent', function () {
    // A szolgáltató azt mondja, hogy a KÉRÉS rossz: újrapróbálni ugyanazzal
    // értelmetlen, és a dokumentum emberi beavatkozásra vár. Ez nem ugyanaz,
    // mint amikor a szolgáltatás nem válaszol.
    Http::fake(['szamlazz.example/*' => Http::response(
        '<?xml version="1.0" encoding="UTF-8"?><xmlszamlavalasz>'
        .'<sikeres>false</sikeres><hibakod>3</hibakod>'
        .'<hibauzenet>Hibás agentkulcs</hibauzenet></xmlszamlavalasz>'
    )]);

    expect(fn () => app(Invoicer::class)->issue(szamlazz_request()))
        ->toThrow(InvoicerRejected::class);
});

it('a nem válaszoló szolgáltató KIMARADÁS, nem elutasítás', function () {
    Http::fake(['szamlazz.example/*' => Http::response('', 503)]);

    expect(fn () => app(Invoicer::class)->issue(szamlazz_request()))
        ->toThrow(InvoicerUnavailable::class);
});

it('az olvashatatlan választ sem értelmezi sikernek', function () {
    Http::fake(['szamlazz.example/*' => Http::response('nem xml')]);

    expect(fn () => app(Invoicer::class)->issue(szamlazz_request()))
        ->toThrow(InvoicerUnavailable::class);
});

it('a SORSZÁM NÉLKÜLI „siker" sem siker', function () {
    // A hatodik tiltás: ventPay nem generál sorszámot. Ha a szolgáltató sikert
    // mond, de számot nem ad, nincs mit tárolni — és kitalálni nem szabad.
    Http::fake(['szamlazz.example/*' => Http::response(
        '<?xml version="1.0" encoding="UTF-8"?><xmlszamlavalasz><sikeres>true</sikeres></xmlszamlavalasz>'
    )]);

    expect(fn () => app(Invoicer::class)->issue(szamlazz_request()))
        ->toThrow(InvoicerUnavailable::class);
});

it('a hibaüzenetbe NEM kerül a vevő neve és a válasz törzse', function () {
    // A hibaüzenet logba megy. A vevő neve személyes adat, a válasz törzse
    // pedig a teljes számlát tartalmazhatja.
    Http::fake(['szamlazz.example/*' => Http::response(
        '<?xml version="1.0" encoding="UTF-8"?><xmlszamlavalasz>'
        .'<sikeres>false</sikeres><hibakod>54</hibakod>'
        .'<hibauzenet>A vevő Teszt Kft. adószáma érvénytelen</hibauzenet></xmlszamlavalasz>'
    )]);

    try {
        app(Invoicer::class)->issue(szamlazz_request(['buyerName' => 'Teszt Kft.']));
        $message = '';
    } catch (InvoicerRejected $e) {
        $message = $e->getMessage();
    }

    expect($message)->toContain('54')
        ->and($message)->not->toContain('Teszt Kft.');
});

it('a kulcs NEM kerül a hibaüzenetbe sem', function () {
    Http::fake(['szamlazz.example/*' => Http::response('', 500)]);

    try {
        app(Invoicer::class)->issue(szamlazz_request());
        $message = '';
    } catch (InvoicerUnavailable $e) {
        $message = $e->getMessage();
    }

    expect($message)->not->toContain('teszt-agent-kulcs');
});

it('a kapcsoló nélkül el sem indul', function () {
    config()->set('ventpay.live.invoicing', false);
    app()->forgetInstance(Invoicer::class);

    Http::preventStrayRequests();

    expect(fn () => app(Invoicer::class)->issue(szamlazz_request()))
        ->toThrow(LiveDriverDisabled::class);
});

it('agent kulcs nélkül nem hív', function () {
    config()->set('ventpay.invoicing.szamlazz.agent_key', '');
    app()->forgetInstance(Invoicer::class);

    Http::preventStrayRequests();

    expect(fn () => app(Invoicer::class)->issue(szamlazz_request()))
        ->toThrow(InvoicerUnavailable::class);
});

it('a végpont csak https lehet', function () {
    config()->set('ventpay.invoicing.szamlazz.endpoint', 'http://szamlazz.example/szamla/');
    app()->forgetInstance(Invoicer::class);

    Http::preventStrayRequests();

    expect(fn () => app(Invoicer::class)->issue(szamlazz_request()))
        ->toThrow(InvalidArgumentException::class);
});

it('a sztornó és a helyesbítő a SZÁMLASZÁMRA hivatkozik', function () {
    // Nem egy belső azonosítóra: a szolgáltató a saját sorszámát ismeri, és a
    // kettő összekeverése olyan kérés, amit elutasít — ami sosem kerül újra
    // próbálásra, tehát a bizonylat véglegesen kiállítatlan marad.
    Http::fake(['szamlazz.example/*' => Http::response(szamlazz_ok('2026-A-2'))]);

    $result = app(Invoicer::class)->storno(new StornoRequest(
        number: '2026-A-1',
        reason: 'teljes visszatérítés',
        documentReference: 'credit:c1',
        idempotencyKey: 'st-1',
    ));

    expect($result->kind)->toBe(FiscalDocumentKind::Storno);

    $body = '';

    Http::assertSent(function (Request $request) use (&$body): bool {
        $body = $request->body();

        return true;
    });

    // A SZÁMLASZÁM, amit sztornózunk…
    expect($body)->toContain('<szamlaszam>2026-A-1</szamlaszam>')
        // …ÉS a mi saját nevünk a műveletre. Ez utóbbi nélkül az időtúllépés
        // utáni visszakérdezés olyan hivatkozásra keresne, amit a szolgáltató
        // soha nem látott — nem találna semmit, és a rendszer MÁSODSZOR
        // sztornózna egy már érvénytelenített számlát.
        // …ÉS a mi saját nevünk a műveletre, a szolgáltató SAJÁT mezőjében.
        // A sztornó sémájában nincs `rendelesSzam` és nincs
        // idempotencia-elem — `szamlaKulsoAzon` van, amit a dokumentáció úgy
        // ír le, hogy a külső rendszer ezzel tudja később megkeresni a
        // bizonylatot. Pontosan erre kell a kimaradás utáni visszakérdezésnek.
        ->and($body)->toContain('<szamlaKulsoAzon>credit:c1</szamlaKulsoAzon>')
        // És a két KÖTELEZŐ logikai érték, amit az előző kör — jó okfejtéssel,
        // rossz tényeken — kivett innen.
        ->and($body)->toContain('<eszamla>true</eszamla>')
        // `false`, és ez SZÁNDÉKOS változás az előző körhöz képest: a
        // `szamlaLetoltes` kötelező elem, de igazra állítva a szolgáltató a
        // PDF-et adja vissza a válasz TÖRZSEKÉNT. Egy bináris válasz egy
        // érvénytelenítésre nem olvasható és nem újrapróbálható; a sztornó
        // okirata a saját gyökerén jön le.
        ->and($body)->toContain('<szamlaLetoltes>false</szamlaLetoltes>');
});

it('a PROFORMA nem állítható ki — a kérője nem hordoz címet és adóbontást', function () {
    // Az XSD elolvasása (HUMAN-QUEUE #3) egy megosztott törzsből négy hiányzó
    // KÖTELEZŐ tényt csinált: a vevő irányítószáma, települése, utcája, és a
    // tétel nettója, ÁFÁ-ja, kulcsa. A `ProformaRequest` egyiket sem hordozza,
    // és egy hiányos díjbekérőt a szolgáltató elutasít — amit soha nem
    // próbálunk újra.
    //
    // A képességlista ezért is mozdult vele együtt: egy lista, ami ezt
    // ígérné, a legrosszabb pillanatban szegné meg.
    Http::preventStrayRequests();

    expect(fn () => app(Invoicer::class)->proforma(new ProformaRequest(
        documentReference: 'BD-9',
        buyerName: 'Teszt Kft.',
        total: Money::of(10_000, new Currency('HUF', 0)),
        idempotencyKey: 'pf-1',
    )))->toThrow(LogicException::class);

    expect(app(Invoicer::class)->capabilities()->supports('proforma'))->toBeFalse();
});

it('a vevő nevében lévő & nem teszi olvashatatlanná a kérést', function () {
    // Szabad szöveg, amit valaki begépelt. Escape nélkül a dokumentum a
    // szolgáltatónál válik értelmezhetetlenné, és elutasításként jön vissza —
    // ami sosem kerül újra próbálásra, tehát a számla végleg kiállítatlan.
    Http::fake(['szamlazz.example/*' => Http::response(szamlazz_ok())]);

    app(Invoicer::class)->issue(szamlazz_request(['buyer' => test()->fiscalBuyer('Kiss & Társa <Kft.>')]));

    Http::assertSent(function (Request $request): bool {
        expect($request->body())->toContain('Kiss &amp; T')
            ->and($request->body())->not->toContain('<Kft.>');

        return true;
    });
});

it('a PDF-letöltés a szolgáltató saját kérésformájával megy, és bájtokat ad vissza', function () {
    // A számla PDF-je nyolc évig őrzött bizonylat. Ami itt visszajön, azt az
    // archívum base64 nélkül, bájtra pontosan teszi el.
    Http::fake(['szamlazz.example/*' => Http::response(szamlazz_ok('2026-A-9', base64_encode('%PDF-1.4 valódi')))]);

    $pdf = app(Invoicer::class)->fetchPdf('2026-A-9');

    expect($pdf->bytes)->toBe('%PDF-1.4 valódi');

    Http::assertSent(function (Request $request): bool {
        $body = (string) $request->body();

        // A szolgáltató külön gyökérelemet vár a letöltésre, és a sorszámot,
        // amit ő adott — nem egy belső azonosítót.
        return str_contains($body, 'xmlszamlapdf') && str_contains($body, '2026-A-9');
    });
});

it('a dokumentum nélküli válasz KIMARADÁS, nem üres PDF', function () {
    // Üres bájtsorral visszatérni annyi lenne, mint azt állítani, hogy a
    // számla megvan — az archívum ezt (helyesen) eldobná, de a hívó addigra
    // már sikernek látta.
    Http::fake(['szamlazz.example/*' => Http::response(szamlazz_ok('2026-A-10', ''))]);

    expect(fn () => app(Invoicer::class)->fetchPdf('2026-A-10'))
        ->toThrow(InvoicerUnavailable::class);
});

it('a NYUGTA sem megy ki összeg nélkül', function () {
    // A ReceiptRequest visz egy összeget, a kérés törzsének nincs hová tennie.
    // Egy összeg nélküli nyugta nem nyugta.
    Http::fake();

    expect(fn () => app(Invoicer::class)->receipt(new ReceiptRequest(
        documentReference: 'BD-7',
        total: Money::of(12_700, new Currency('HUF', 0)),
        idempotencyKey: 'rec-1',
    )))->toThrow(LogicException::class);

    Http::assertNothingSent();
});

it('a devizás összeg a szolgáltató ábrázolásában megy ki — NEM minor unitban', function () {
    // 127,00 EUR. Nyers `amount_minor`-ral 12 700 EUR menne ki: százszoros
    // összeg, elfogadva kiállítva és a NAV felé bejelentve — és az elutasítás
    // soha nem kerül újrapróbálásra, tehát ez nem javul ki magától.
    Http::fake(['szamlazz.example/*' => Http::response(szamlazz_ok())]);

    app(Invoicer::class)->issue(szamlazz_request([
        'amounts' => test()->fiscalAmounts(12_700, 2_700, 'EUR'),
    ]));

    Http::assertSent(function (Request $request): bool {
        $body = (string) $request->body();

        return str_contains($body, '<bruttoErtek>127.00</bruttoErtek>')
            && ! str_contains($body, '<bruttoErtek>12700</bruttoErtek>');
    });
});

it('a forint viszont egészben megy — a kitevője nulla', function () {
    // Aki forintot fillérben küld, kétszer téved. A kitevő nem feltételezés:
    // a Money hordozza, és a nyilvántartás mondja meg, mennyi lehet.
    Http::fake(['szamlazz.example/*' => Http::response(szamlazz_ok())]);

    app(Invoicer::class)->issue(szamlazz_request(['amounts' => test()->fiscalAmounts(31_000, 6_591)]));

    // `bruttoErtek`, and the schema's name for it — the element was `brutto`
    // here until the XSD said otherwise, which is the sort of thing only
    // reading it catches.
    Http::assertSent(fn (Request $request): bool => str_contains((string) $request->body(), '<bruttoErtek>31000</bruttoErtek>'));
});

it('a nyilvántartástól eltérő kitevőre NEM állít ki', function () {
    // Egy fillérben tárolt forint: a kimenő összeg századrésze lenne a
    // valódinak. Megáll, mielőtt kimegy.
    Http::fake(['szamlazz.example/*' => Http::response(szamlazz_ok())]);

    expect(fn () => app(Invoicer::class)->issue(szamlazz_request([
        'amounts' => new FiscalAmounts(
            net: Money::of(24_409, new Currency('HUF', 2)),
            vat: Money::of(6_591, new Currency('HUF', 2)),
            gross: Money::of(31_000, new Currency('HUF', 2)),
            rate: '27',
        ),
    ])))->toThrow(InvalidArgumentException::class);

    Http::assertNothingSent();
});

it('az IDEMPOTENCIA-KULCS kimegy a szolgáltatóhoz', function () {
    // A kimaradás-kezelés egésze arra épül, hogy ugyanazzal a kulccsal
    // kérdezünk újra. Ha a kulcs nem hagyja el a rendszert, akkor egy lokális
    // unique index, és semmi több.
    Http::fake(['szamlazz.example/*' => Http::response(szamlazz_ok())]);

    app(Invoicer::class)->issue(szamlazz_request(['idempotencyKey' => 'EGYEDI-KULCS-XYZ']));

    Http::assertSent(fn (Request $request): bool => str_contains((string) $request->body(), 'EGYEDI-KULCS-XYZ'));
});

it('a HIBÁS VÁLASZ TÖRZSE nem kerül a kivétel üzenetébe', function () {
    // A szolgáltató hibaoldala visszaidézi a kérést: a vevő nevét, az
    // adószámát, és akár az agent kulcsot. Az üzenet innen a
    // fiscal_document_attempts sorba és a naplóba megy.
    Http::fake(['szamlazz.example/*' => Http::response(
        '<html>Hiba: Teszt Kft. (agent kulcs: teszt-agent-kulcs) kérése elutasítva</html>',
        500
    )]);

    try {
        app(Invoicer::class)->issue(szamlazz_request());
        expect(false)->toBeTrue('kivételt vártunk');
    } catch (InvoicerUnavailable $e) {
        expect($e->getMessage())->not->toContain('Teszt Kft.')
            ->and($e->getMessage())->not->toContain('teszt-agent-kulcs')
            ->and($e->getMessage())->toContain('500');
    }
});

it('a KÜLSŐ ENTITÁST nem oldja fel', function () {
    // XXE. A szolgáltató megbízható, a dróton érkező bájtok nem — és egy
    // „javítás", ami LIBXML_NOENT-et tesz a parserbe (a neve épp az
    // ellenkezőjét sugallja), némán átvinné a fájlt a válaszba.
    Http::fake(['szamlazz.example/*' => Http::response(
        '<?xml version="1.0"?><!DOCTYPE valasz [<!ENTITY xxe SYSTEM "file:///etc/passwd">]>'
        .'<xmlszamlavalasz><sikeres>true</sikeres><szamlaszam>&xxe;</szamlaszam></xmlszamlavalasz>'
    )]);

    try {
        $result = app(Invoicer::class)->issue(szamlazz_request());
        expect($result->number)->not->toContain('root:');
    } catch (InvoicerUnavailable) {
        // Az entitás feloldatlanul üres sorszámot ad, amit a kód sikertelen
        // válaszként utasít el. Ez is helyes kimenet.
        expect(true)->toBeTrue();
    }
});

it('az ENTITÁS-ROBBANÁST sem játssza le', function () {
    // Billion laughs: feloldás nélkül ez néhány száz bájt marad.
    $entities = '<!ENTITY a0 "AAAAAAAAAA">';
    for ($i = 1; $i <= 6; $i++) {
        $previous = $i - 1;
        $entities .= "<!ENTITY a{$i} \"&a{$previous};&a{$previous};&a{$previous};&a{$previous};&a{$previous};"
            ."&a{$previous};&a{$previous};&a{$previous};&a{$previous};&a{$previous};\">";
    }

    Http::fake(['szamlazz.example/*' => Http::response(
        '<?xml version="1.0"?><!DOCTYPE valasz ['.$entities.']>'
        .'<xmlszamlavalasz><sikeres>true</sikeres><szamlaszam>&a6;</szamlaszam></xmlszamlavalasz>'
    )]);

    $before = memory_get_usage();

    try {
        app(Invoicer::class)->issue(szamlazz_request());
    } catch (InvoicerUnavailable|InvoicerRejected) {
        // Elutasítás is jó válasz; a lényeg, hogy nem eszi meg a memóriát.
    }

    expect(memory_get_usage() - $before)->toBeLessThan(10 * 1024 * 1024);
});

it('a TÚL NAGY válasz nem kerül feldolgozásra', function () {
    // Egy számla válasza nem nyolc megabájt. Ami az, az nem számla — és a
    // parser addigra már elfogyasztotta volna.
    Http::fake(['szamlazz.example/*' => Http::response(str_repeat('x', 9 * 1024 * 1024))]);

    expect(fn () => app(Invoicer::class)->issue(szamlazz_request()))
        ->toThrow(InvoicerUnavailable::class);
});

it('a végpont csak a szolgáltató HOSZTJA lehet', function () {
    // Az agent kulcs a kérés törzsében utazik. Egy elgépelt env-érték nem
    // támadás, de a kulcsot idegen hosztra küldi — és ezt egy https-ellenőrzés
    // nem fogja meg.
    config()->set('ventpay.invoicing.szamlazz.endpoint', 'https://valaki-mas.example/szamla/');

    Http::fake();

    expect(fn () => app(Invoicer::class)->issue(szamlazz_request()))
        ->toThrow(InvalidArgumentException::class);

    Http::assertNothingSent();
});

it('a MEGTALÁLT bizonylat válasza egy `szamla` dokumentum, nem `xmlszamlavalasz`', function () {
    // A dokumentáció szerint egy TALÁLAT gyökere `<szamla>`, a sorszám az
    // `alap/szamlaszam` alatt; `xmlszamlavalasz` csak HIBÁRA jön. Az adapter
    // mindkét esetre az utóbbit várta, tehát a visszakérdezés soha nem tudott
    // „megtaláltam"-ot mondani — mindent „nem tudtam megkérdezni"-nek olvasott.
    //
    // Bukásirányban ez biztonságos volt (második számla nem ment ki), de a
    // védelem, ami miatt az egész visszakérdezés létezik, TÉTLEN maradt: egy
    // időtúllépés után a kiállítás a kísérleteit a lekérdezésre égette el, és
    // `abandoned` lett — számla nélkül, kézi munkaként. A #3 ezt „szolgáltatói
    // döccenő" esetére jósolta; így a NORMÁL működés lett volna.
    Http::fake(['szamlazz.example/*' => Http::response(
        '<?xml version="1.0"?><szamla><alap><szamlaszam>2026-A-9</szamlaszam></alap></szamla>'
    )]);

    $found = app(Invoicer::class)->findByReference('BD-1');

    expect($found)->not->toBeNull()
        ->and($found->number)->toBe('2026-A-9')
        ->and($found->isFiscal)->toBeTrue();
});

it('a HIBAFEJLÉC ELUTASÍTÁS, nem kimaradás — a törzs lehet akármi', function () {
    // `valaszVerzio` nélkül a szolgáltató a hibát HTTP fejlécben adja, a törzs
    // pedig egy `[ERR]`-rel kezdődő szöveg. XML-ként olvasva ez
    // „értelmezhetetlen válasz" → KIMARADÁS → újrapróbálás. Csakhogy egy
    // elutasítást újrapróbálni pont az, amit ez az osztály sehol nem tesz: a
    // DOWN és a REFUSED két különböző esemény, és a kettő összekeverése itt
    // fordítva sült el, mint bárhol máshol.
    Http::fake(['szamlazz.example/*' => Http::response('[ERR] Hibás adat', 200, [
        'szlahu_error_code' => '54',
        'szlahu_error' => 'Rossz%20ad%C3%B3sz%C3%A1m',
    ])]);

    expect(fn () => app(Invoicer::class)->issue($this->fiscalInvoiceRequest()))
        ->toThrow(InvoicerRejected::class);
});

it('a hibafejléc ÜZENETE nem kerül a kivételbe — csak a kódja', function () {
    // A szolgáltató üzenete a kérést idézi vissza: a vevő nevét, az adószámát.
    // Ez a szöveg egy `last_error_code` oszlopba és egy naplósorba menne.
    Http::fake(['szamlazz.example/*' => Http::response('[ERR]', 200, [
        'szlahu_error_code' => '54',
        'szlahu_error' => 'Teszt%20Kft%20ad%C3%B3sz%C3%A1ma%20hib%C3%A1s',
    ])]);

    try {
        app(Invoicer::class)->issue($this->fiscalInvoiceRequest());

        throw new RuntimeException('A hibafejléc NEM állította meg a kiállítást.');
    } catch (InvoicerRejected $e) {
        expect($e->errorCode)->toBe('54')
            ->and($e->getMessage())->not->toContain('Teszt')
            ->and($e->getMessage())->not->toContain('adószáma');
    }
});

it('a „MÁR LÉTEZŐ RENDELÉSSZÁM" nem bukás — a számla LÉTEZIK, és vissza is kérdezünk', function () {
    // Ez az osztály minden elutasítást véglegesnek vesz, mert egy elutasítás
    // általában azt jelenti, hogy a kérés rossz volt. A 152 az egyetlen, ami
    // az ellenkezőjét jelenti: a kérés JÓ volt, és már sikerült is — jó
    // eséllyel egy olyan kísérleten, aminek a válaszát nem láttuk. Véglegesen
    // bukásnak olvasva marad egy valódi, sorszámozott számla a
    // szolgáltatónál, és egy `failed` sor nálunk, tartósan ellentmondásban.
    Http::fake(['szamlazz.example/*' => Http::sequence()
        ->push('<?xml version="1.0"?><xmlszamlavalasz><sikeres>false</sikeres><hibakod>152</hibakod></xmlszamlavalasz>')
        ->push('<?xml version="1.0"?><szamla xmlns="http://www.szamlazz.hu/szamla"><alap>'
            .'<szamlaszam>2026-A-7</szamlaszam><tipus>SZ</tipus></alap></szamla>'),
    ]);

    $result = app(Invoicer::class)->issue($this->fiscalInvoiceRequest());

    expect($result->number)->toBe('2026-A-7')
        ->and($result->isFiscal)->toBeTrue();
});

it('de ha a szolgáltatónál MÉGSINCS, akkor az elutasítás marad', function () {
    // „A rendelésszám létezik" és „nincs ilyen rendelésszám" nem lehet
    // egyszerre igaz. Egy ilyen párosra nem találunk ki harmadik választ: a
    // szolgáltatótól jött állítás marad érvényben, és a bizonylat megáll.
    Http::fake(['szamlazz.example/*' => Http::sequence()
        ->push('<?xml version="1.0"?><xmlszamlavalasz><sikeres>false</sikeres><hibakod>152</hibakod></xmlszamlavalasz>')
        ->push('<?xml version="1.0"?><xmlszamlavalasz><sikeres>false</sikeres><hibakod>7</hibakod></xmlszamlavalasz>'),
    ]);

    expect(fn () => app(Invoicer::class)->issue($this->fiscalInvoiceRequest()))
        ->toThrow(InvoicerRejected::class);
});

it('a SORSZÁM NÉLKÜLI találat nem találat — és nem is „nincs ilyen"', function () {
    // Egy `<szamla>` válasz sorszám nélkül egyik kérdésre sem válasz: nem
    // mondhatjuk rá, hogy megtaláltuk (nincs mit rögzíteni), és azt sem, hogy
    // nincs ilyen (a szolgáltató épp az ellenkezőjét mondta). Kimaradás,
    // vagyis: kérdezzük meg még egyszer.
    Http::fake(['szamlazz.example/*' => Http::response(
        '<?xml version="1.0"?><szamla xmlns="http://www.szamlazz.hu/szamla"><alap><tipus>SZ</tipus></alap></szamla>'
    )]);

    expect(fn () => app(Invoicer::class)->findByReference('BD-1'))
        ->toThrow(InvoicerUnavailable::class);
});

it('a SZINTETIKUS „unknown" kódot NEM lehet „nincs ilyen"-nek konfigurálni', function () {
    // Az `unknown` nem a szolgáltatótól jön: az adapter gyártja, ha a választ
    // nem tudja értelmezni. Not-found-nak minősítve BÁRMELY olvashatatlan
    // válasz azt jelentené, hogy „a bizonylat nem létezik" — és a sztornó
    // ágon, egy emberi megállapítás után, ez MÁSODIK sztornó egy valódi,
    // sorszámozott számlára. Egy hibakódlistát töltő embertől ez teljesen
    // kézenfekvő félrelépés, tehát nem elég nem megtenni: tiltani kell.
    config()->set('ventpay.invoicing.szamlazz.not_found_codes', ['unknown', '7']);

    // ÉRVÉNYES XML, hibakód NÉLKÜL — így születik az `unknown`. Egy nem-XML
    // válasz nem mérné ezt: az már a feldolgozás előtt kimaradásként áll meg,
    // és a lenti ág meg sem szólal. (Az első alakom pont ezt csinálta, és a
    // mutáció túlélte.)
    Http::fake(['szamlazz.example/*' => Http::response(
        '<?xml version="1.0"?><xmlszamlavalasz><sikeres>false</sikeres></xmlszamlavalasz>'
    )]);

    expect(fn () => app(Invoicer::class)->findByReference('BD-1'))
        ->toThrow(InvoicerUnavailable::class);
});

it('a visszakérdezés csak a MEGNEVEZETT hibakódra mond „nincs ilyen"-t', function () {
    // Egy jogosultsági hiba, egy rate limit vagy egy szolgáltatóoldali
    // kódváltozás NEM azt jelenti, hogy a számla nem létezik. „Nincs ilyen"-nek
    // olvasva a következő lépés egy MÁSODIK valódi, NAV-hoz bejelentett számla.
    config()->set('ventpay.invoicing.szamlazz.not_found_codes', ['57']);

    Http::fake(['szamlazz.example/*' => Http::response(
        '<?xml version="1.0"?><xmlszamlavalasz><sikeres>false</sikeres><hibakod>3</hibakod></xmlszamlavalasz>'
    )]);

    expect(fn () => app(Invoicer::class)->findByReference('BD-1'))
        ->toThrow(InvoicerUnavailable::class);
});

it('a megnevezett hibakódra viszont nincs bizonylat', function () {
    config()->set('ventpay.invoicing.szamlazz.not_found_codes', ['57']);

    Http::fake(['szamlazz.example/*' => Http::response(
        '<?xml version="1.0"?><xmlszamlavalasz><sikeres>false</sikeres><hibakod>57</hibakod></xmlszamlavalasz>'
    )]);

    expect(app(Invoicer::class)->findByReference('BD-1'))->toBeNull();
});

it('a visszakérdezés KIMARADÁSA nem „nincs ilyen"', function () {
    config()->set('ventpay.invoicing.szamlazz.not_found_codes', ['57']);

    Http::fake(['szamlazz.example/*' => Http::response('', 503)]);

    expect(fn () => app(Invoicer::class)->findByReference('BD-1'))
        ->toThrow(InvoicerUnavailable::class);
});

it('a váltópénz NEM csúszik el — 0,05 EUR nem 0,50', function () {
    // A tizedesrész balra töltése. Jobbra töltve minden 1..9 váltópénzes
    // összeg tízszerese menne ki.
    Http::fake(['szamlazz.example/*' => Http::response(szamlazz_ok())]);

    app(Invoicer::class)->issue(szamlazz_request(['amounts' => test()->fiscalAmounts(5, 0, 'EUR')]));

    Http::assertSent(fn (Request $request): bool => str_contains((string) $request->body(), '<bruttoErtek>0.05</bruttoErtek>'));
});

it('a TÚL NAGY, de érvényes XML-választ sem dolgozza fel', function () {
    // Az előző méret-teszt érvénytelen XML-t küldött: a parser bukott el rajta,
    // nem a méretkorlát. Ez valódi válasz, csak nyolc megabájtnál nagyobb
    // PDF-fel.
    Http::fake(['szamlazz.example/*' => Http::response(
        '<?xml version="1.0"?><xmlszamlavalasz><sikeres>true</sikeres><szamlaszam>2026-A-1</szamlaszam>'
        .'<pdf>'.str_repeat('QQ', 4_500_000).'</pdf></xmlszamlavalasz>'
    )]);

    expect(fn () => app(Invoicer::class)->issue(szamlazz_request()))
        ->toThrow(InvoicerUnavailable::class, 'larger');
});

it('a HELYESBÍTŐ NEGATÍV tételt küld, a javítandó számla számával', function () {
    // HUMAN-QUEUE #62, tulajdonosi döntés 2026-09-20: a helyesbítő megépül,
    // akkor is, ha a #51 (a szolgáltatói elemnevek megerősítése) még nyitva
    // van. Ami eddig `LogicException` volt, az most valódi kérés — és a #51
    // ettől ELLENŐRZÉSI kapuvá vált, nem meg nem írt munkává.
    //
    // A TÉTEL ELŐJELE a tét. Pozitív sorral ez egy MÁSODIK számla lenne
    // ugyanarra a teljesítésre: megszámozva, a NAV felé bejelentve, és a
    // visszautasítási út soha nem próbálkozik újra, hogy elkapja. A kérő
    // pozitív, visszaadandó összeget mond; a negálás egyszer történik, ott,
    // ahol a szolgáltató szótára él.
    Http::fake(['szamlazz.example/*' => Http::response(szamlazz_ok('2026-A-2'))]);

    $result = app(Invoicer::class)->correct(new CorrectionRequest(
        number: '2026-A-1',
        reason: 'Részleges visszatérítés',
        amounts: test()->fiscalAmounts(5_000, 1_063, 'HUF'),
        buyer: test()->fiscalBuyer('Alpha Kft.'),
        fulfilmentDate: '2026-04-10',
        dueDate: '2026-04-10',
        paymentMethod: 'Bankkártya',
        language: 'hu',
        documentReference: 'bd_1',
        idempotencyKey: 'corr-1',
    ));

    expect($result->kind)->toBe(FiscalDocumentKind::Correction)
        ->and($result->externalId)->toBe('2026-A-2');

    $body = '';

    Http::assertSent(function (Request $request) use (&$body): bool {
        $body = $request->body();

        return true;
    });

    expect($body)->toContain('<helyesbitoszamla>true</helyesbitoszamla>')
        ->and($body)->toContain('<helyesbitettSzamlaszam>2026-A-1</helyesbitettSzamlaszam>')
        // NEGATÍV, és a devizának megfelelő alakban: a forint kitevője nulla.
        ->and($body)->toContain('<bruttoErtek>-5000</bruttoErtek>')
        ->and($body)->toContain('<megnevezes>Részleges visszatérítés</megnevezes>')
        ->and($body)->toContain('<nev>Alpha Kft.</nev>')
        ->and($body)->toContain('<rendelesSzam>bd_1</rendelesSzam>')
        // `szamlaKulsoAzon`, és NEM `szamlaIdempotenciaKulcs`: az utóbbi
        // elem sehol nem szerepel a szolgáltató sémájában. Ezt találtam a
        // dokumentáció elolvasásakor, és ettől a mostani törzs nem javítás,
        // hanem az első, ami egyáltalán átmenne a validáláson.
        ->and($body)->toContain('<szamlaKulsoAzon>corr-1</szamlaKulsoAzon>')
        ->and($body)->not->toContain('szamlaIdempotenciaKulcs')
        // És a KÖTELEZŐ elemek, amiket a régi törzs mind kihagyott.
        ->and($body)->toContain('<nettoErtek>-3937</nettoErtek>')
        ->and($body)->toContain('<afaErtek>-1063</afaErtek>')
        ->and($body)->toContain('<afakulcs>27</afakulcs>')
        ->and($body)->toContain('<irsz>1114</irsz>')
        ->and($body)->toContain('<telepules>Budapest</telepules>')
        ->and($body)->toContain('<fizetesiHataridoDatum>2026-04-10</fizetesiHataridoDatum>')
        ->and($body)->toContain('<szamlaNyelve>hu</szamlaNyelve>');
});

it('a NEGATÍV összeg TIZEDES devizában is negatív marad', function () {
    // A forint kitevője nulla, tehát ott az előjelet maga a szám hozza. Az
    // EUR/USD/GBP a MÁSIK ágon megy, ahol a mínuszt egy külön változó rakja
    // vissza a számjegyek levágása után — és azt az ágat soha semmi nem hívta
    // negatív összeggel, mert számlát pozitívval állítunk ki.
    //
    // Az előjel elvesztése itt egy MÁSODIK számlát küldene ugyanarra a
    // teljesítésre: megszámozva, a NAV felé bejelentve, és a visszautasítási
    // út soha nem próbálkozik újra, hogy elkapja. A `correctionBody()`
    // kommentje ezt „THE SIGN IS THE RISK"-ként nevezi meg; eddig csak a
    // forint oldalon volt mérve.
    Http::fake(['szamlazz.example/*' => Http::response(szamlazz_ok('2026-A-3'))]);

    app(Invoicer::class)->correct(new CorrectionRequest(
        number: '2026-A-1',
        reason: 'Részleges visszatérítés',
        amounts: test()->fiscalAmounts(12_700, 2_700, 'EUR'),
        buyer: test()->fiscalBuyer('Alpha GmbH'),
        fulfilmentDate: '2026-04-10',
        dueDate: '2026-04-10',
        paymentMethod: 'Bankkártya',
        language: 'hu',
        documentReference: 'credit:1',
        idempotencyKey: 'corr-eur',
        exchangeRate: test()->fiscalExchangeRate(),
    ));

    $body = '';

    Http::assertSent(function (Request $request) use (&$body): bool {
        $body = $request->body();

        return true;
    });

    expect($body)->toContain('<bruttoErtek>-127.00</bruttoErtek>')
        ->and($body)->toContain('<penznem>EUR</penznem>');
});

it('az EGY EURÓNÁL KISEBB negatív összeg is megtartja az előjelét', function () {
    // A határeset, ahol az egész rész nulla: `-0.50`. Az előjelet levágva
    // `0.50` marad, ami nem hibás alak — csak épp az ellenkezőjét állítja.
    Http::fake(['szamlazz.example/*' => Http::response(szamlazz_ok('2026-A-4'))]);

    app(Invoicer::class)->correct(new CorrectionRequest(
        number: '2026-A-1',
        reason: 'Kerekítési különbözet',
        amounts: test()->fiscalAmounts(50, 11, 'EUR'),
        buyer: test()->fiscalBuyer('Alpha GmbH'),
        fulfilmentDate: '2026-04-10',
        dueDate: '2026-04-10',
        paymentMethod: 'Bankkártya',
        language: 'hu',
        documentReference: 'credit:2',
        idempotencyKey: 'corr-fillér',
        exchangeRate: test()->fiscalExchangeRate(),
    ));

    $body = '';

    Http::assertSent(function (Request $request) use (&$body): bool {
        $body = $request->body();

        return true;
    });

    expect($body)->toContain('<bruttoErtek>-0.50</bruttoErtek>');
});

it('az OPERÁTOR szabadszövege EGY SORRA és korlátos hosszra vágódik', function () {
    // A `reason` belül korlátlan `text`, és a publikált alak őre prózaként
    // kezeli — „somebody's free text crossing a trust boundary". Itt viszont
    // nem naplóba kerül, hanem RÁNYOMTATÓDIK egy megszámozott, a vevőnek
    // kiküldött, a NAV felé bejelentett bizonylatra.
    //
    // Két baj egy mezőben: egy bekezdésnyi indok átlépi a szolgáltató
    // hosszkorlátját → `InvoicerRejected` → `failed`, és az elutasítást SOHA
    // nem próbáljuk újra; a ledger közben már mozdult. A sortörések pedig egy
    // tételsor közepén nem tételsorok.
    Http::fake(['szamlazz.example/*' => Http::response(szamlazz_ok('2026-A-5'))]);

    app(Invoicer::class)->correct(new CorrectionRequest(
        number: '2026-A-1',
        reason: "Reklamáció\n\n  ld. ticket #123\t".str_repeat('nagyon hosszú indoklás ', 40),
        amounts: test()->fiscalAmounts(5_000, 1_063, 'HUF'),
        buyer: test()->fiscalBuyer('Alpha Kft.'),
        fulfilmentDate: '2026-04-10',
        dueDate: '2026-04-10',
        paymentMethod: 'Bankkártya',
        language: 'hu',
        documentReference: 'credit:3',
        idempotencyKey: 'corr-hosszu',
    ));

    $body = '';

    Http::assertSent(function (Request $request) use (&$body): bool {
        $body = $request->body();

        return true;
    });

    preg_match('#<megnevezes>(.*)</megnevezes>#u', $body, $found);

    expect($found[1] ?? '')->not->toContain("\n")
        ->and($found[1] ?? '')->toStartWith('Reklamáció ld. ticket #123')
        ->and(mb_strlen((string) ($found[1] ?? '')))->toBeLessThanOrEqual(200);
});

it('a HELYESBÍTŐ képessége és a metódusa EGYÜTT mozdul', function () {
    // Egy képességlista, ami olyat hirdet, ami híváskor elutasít, a legrosszabb
    // pillanatban megszegett ígéret — egy visszatérítésnél. A fordítottja is
    // igaz: egy működő metódus, amit a lista nem hirdet, a hívó oldalán
    // `UnsupportedCapability`-t ad valamire, ami menne.
    expect(app(Invoicer::class)->capabilities()->supports('correction'))->toBeTrue();
});

it('és a képességlista sem ígéri, amit nem tud', function () {
    // A `receipt()` továbbra is elutasít — a törzse nem tud összeget vinni —,
    // és a lista ezt tükrözi. A `correction` 2026-09-20-án KIKERÜLT ebből az
    // állításból, mert megépült: a lista és a metódusok együtt mozognak.
    expect(app(Invoicer::class)->capabilities()->supports('receipt'))->toBeFalse();
});

/**
 * HUMAN-QUEUE #62 (c): amit a szolgáltató a `szamlanetto`/`szamlabrutto`
 * elemekben visszamond, összevetve azzal, amit ventPay küldött.
 *
 * A mezőnevek NINCSENEK ellenőrizve az élő szolgáltató ellen — lásd az
 * osztály docblockját —, és a #51 viszi tovább a megerősítést.
 */
it('a szolgáltató VISSZAJELENTETT nettóját és bruttóját is felolvassa, deviza szerint', function () {
    Http::fake(['szamlazz.example/*' => Http::response(
        '<?xml version="1.0" encoding="UTF-8"?><xmlszamlavalasz><sikeres>true</sikeres>'
        .'<szamlaszam>2026-A-1</szamlaszam>'
        .'<szamlanetto>100.00</szamlanetto><szamlabrutto>127.50</szamlabrutto>'
        .'</xmlszamlavalasz>'
    )]);

    $result = app(Invoicer::class)->issue(szamlazz_request([
        'amounts' => test()->fiscalAmounts(12_700, 2_700, 'EUR'),
    ]));

    expect($result->reportedNet?->amountMinor)->toBe(10_000)
        ->and($result->reportedNet?->currency->code)->toBe('EUR')
        ->and($result->reportedGross?->amountMinor)->toBe(12_750)
        ->and($result->reportedUnreadable)->toBeFalse();
});

it('a forintot EGÉSZBEN olvassa vissza — a kitevője nulla', function () {
    Http::fake(['szamlazz.example/*' => Http::response(
        '<?xml version="1.0" encoding="UTF-8"?><xmlszamlavalasz><sikeres>true</sikeres>'
        .'<szamlaszam>2026-A-1</szamlaszam>'
        .'<szamlanetto>10000</szamlanetto><szamlabrutto>12700</szamlabrutto>'
        .'</xmlszamlavalasz>'
    )]);

    $result = app(Invoicer::class)->issue(szamlazz_request());

    expect($result->reportedGross?->amountMinor)->toBe(12_700)
        ->and($result->reportedGross?->currency->code)->toBe('HUF')
        ->and($result->reportedUnreadable)->toBeFalse();
});

it('B1: a záró NULLA a kitevőn TÚL pontos, nem kerekítés — "12700.00" HUF', function () {
    // Néhány kliens minden összeget két tizedesre tölt, függetlenül attól,
    // hogy a devizának van-e egyáltalán törtrésze. A záró nulla LEVÁGÁSA soha
    // nem változtatja meg az értéket — ez nem kerekítés, csak egy alak, amit
    // az `amount()` maga sosem termel, de egy valódi összeg jogosan hordozhat.
    Http::fake(['szamlazz.example/*' => Http::response(
        '<?xml version="1.0" encoding="UTF-8"?><xmlszamlavalasz><sikeres>true</sikeres>'
        .'<szamlaszam>2026-A-1</szamlaszam><szamlabrutto>12700.00</szamlabrutto></xmlszamlavalasz>'
    )]);

    $huf = app(Invoicer::class)->issue(szamlazz_request());

    expect($huf->reportedGross?->amountMinor)->toBe(12_700)
        ->and($huf->reportedUnreadable)->toBeFalse();
});

it('B1: a záró NULLA a kitevőn TÚL pontos, nem kerekítés — "127.500" EUR', function () {
    // KÜLÖN teszt, nem a HUF-os folytatása: a Laravel HTTP kliens a
    // `Http::fake()`-eket FELHALMOZZA és az ELSŐT találja meg minden
    // kéréshez, tehát egy második `Http::fake()` ugyanazon a teszten belül
    // nem cserélné le az elsőt — pont az a hiba, amit a property-teszt
    // fenti kommentje már egyszer megőrzött, csak egy szinttel feljebb.
    Http::fake(['szamlazz.example/*' => Http::response(
        '<?xml version="1.0" encoding="UTF-8"?><xmlszamlavalasz><sikeres>true</sikeres>'
        .'<szamlaszam>2026-A-2</szamlaszam><szamlabrutto>127.500</szamlabrutto></xmlszamlavalasz>'
    )]);

    $eur = app(Invoicer::class)->issue(szamlazz_request(['amounts' => test()->fiscalAmounts(12_700, 2_700, 'EUR')]));

    expect($eur->reportedGross?->amountMinor)->toBe(12_750)
        ->and($eur->reportedUnreadable)->toBeFalse();
});

it('S1: a PHP_INT_MAX fölötti összeg OLVASHATATLAN, nem egy telítődött szám', function () {
    // `(int)` egy tartományon kívüli numerikus stringen NEM dob és NEM lesz
    // float — csendben PHP_INT_MAX-re/-MIN-re TELÍTŐDIK, ami egy valódi,
    // rossz szám a soron, pontosan úgy nézve ki, mint egy valódi válasz. A
    // bccomp-os határellenőrzés ezt olvashatatlanként fogja el, mielőtt a
    // cast egyáltalán lefutna.
    Http::fake(['szamlazz.example/*' => Http::response(
        '<?xml version="1.0" encoding="UTF-8"?><xmlszamlavalasz><sikeres>true</sikeres>'
        .'<szamlaszam>2026-A-1</szamlaszam><szamlabrutto>99999999999999999999</szamlabrutto></xmlszamlavalasz>'
    )]);

    $result = app(Invoicer::class)->issue(szamlazz_request());

    expect($result->reportedGross)->toBeNull()
        ->and($result->reportedUnreadable)->toBeTrue();
});

it('B1: a JELEN LÉVŐ, de olvashatatlan alak OLVASHATATLANKÉNT jelöli a bizonylatot, nem "nincs mit összevetni"-ként', function () {
    // A vessző tizedespont, az ezres elválasztó, a `+` előjel és a kitevős
    // alak mind valódi jelentett összeg — csak ebben az alakban ez az adapter
    // nem tudja elolvasni. Ez MÁS tény, mint egy hiányzó elem, és a #62 (c)
    // ellenőrzésnek riasztania kell rá — lásd `reported_unreadable`.
    $malformed = ['12,7x', '12,700.00', '+127.50', '1.27E4'];

    // EGYETLEN regisztrált dubló, ami a törzsbe kerülő számjegyet egy
    // hivatkozott változóból olvassa ki minden híváskor — a Laravel HTTP
    // kliens a fake-eket FELHALMOZZA és az ELSŐT találja meg minden kéréshez,
    // tehát egy ciklusban ismételt `Http::fake()` a második körtől kezdve az
    // ELSŐ kör válaszát adná vissza, és a teszt véletlenül zöld maradna anélkül,
    // hogy a második-negyedik alakot egyáltalán mérné.
    $current = $malformed[0];

    Http::fake(['szamlazz.example/*' => function () use (&$current) {
        return Http::response(
            '<?xml version="1.0" encoding="UTF-8"?><xmlszamlavalasz><sikeres>true</sikeres>'
            ."<szamlaszam>2026-A-1</szamlaszam><szamlabrutto>{$current}</szamlabrutto></xmlszamlavalasz>"
        );
    }]);

    foreach ($malformed as $raw) {
        $current = $raw;

        $result = app(Invoicer::class)->issue(szamlazz_request());

        expect($result->number)->toBe('2026-A-1', "sikertelen: {$raw}")
            ->and($result->reportedGross)->toBeNull("sikertelen: {$raw}")
            ->and($result->reportedUnreadable)->toBeTrue("olvashatónak vette, holott nem az: {$raw}");
    }
});

it('a NETTÓ olvashatatlansága önmagában is OLVASHATATLANKÉNT jelöli a bizonylatot', function () {
    // Az egyik mező hibája nem viszi el a másikat: a bruttó olvasható marad,
    // de a jelző attól még igaz — BÁRMELYIK elég.
    Http::fake(['szamlazz.example/*' => Http::response(
        '<?xml version="1.0" encoding="UTF-8"?><xmlszamlavalasz><sikeres>true</sikeres>'
        .'<szamlaszam>2026-A-1</szamlaszam>'
        .'<szamlanetto>10000</szamlanetto><szamlabrutto>12,7x</szamlabrutto>'
        .'</xmlszamlavalasz>'
    )]);

    $result = app(Invoicer::class)->issue(szamlazz_request());

    expect($result->number)->toBe('2026-A-1')
        ->and($result->reportedGross)->toBeNull()
        // A NETTÓ olvasható maradt — az egyik mező hibája nem viszi el a
        // másikat.
        ->and($result->reportedNet?->amountMinor)->toBe(10_000)
        ->and($result->reportedUnreadable)->toBeTrue();
});

it('a HIÁNYZÓ visszajelentett összeg is null, és NEM olvashatatlan — nem parse-hiba, csak nincs mit összevetni', function () {
    Http::fake(['szamlazz.example/*' => Http::response(
        '<?xml version="1.0" encoding="UTF-8"?><xmlszamlavalasz><sikeres>true</sikeres>'
        .'<szamlaszam>2026-A-1</szamlaszam></xmlszamlavalasz>'
    )]);

    $result = app(Invoicer::class)->issue(szamlazz_request());

    expect($result->reportedNet)->toBeNull()
        ->and($result->reportedGross)->toBeNull()
        ->and($result->reportedUnreadable)->toBeFalse();
});

it('a VISSZAKÉRDEZÉS TALÁLATA is olvasná az `osszegek/totalossz` összeget, de deviza nélkül null', function () {
    Http::fake(['szamlazz.example/*' => Http::response(
        '<?xml version="1.0"?><szamla><alap><szamlaszam>2026-A-9</szamlaszam></alap>'
        .'<osszegek><totalossz><netto>100.00</netto><brutto>127.50</brutto></totalossz></osszegek></szamla>'
    )]);

    // findByReference-nek nincs kérése, tehát nincs devizája sem — a
    // visszaadott érték itt null, ami a helyes válasz addig, amíg a hívó nem
    // tudja megmondani, milyen devizában olvassa a számjegyeket. NEM
    // olvashatatlan: az elem jól formázott, csak nincs mihez konvertálni.
    $found = app(Invoicer::class)->findByReference('BD-1');

    expect($found)->not->toBeNull()
        ->and($found->reportedNet)->toBeNull()
        ->and($found->reportedGross)->toBeNull()
        ->and($found->reportedUnreadable)->toBeFalse();
});

it('a NULL INVOICER nem jelent vissza semmit — nem valódi szolgáltató', function () {
    config()->set('ventpay.invoicing.driver', 'null');
    app()->forgetInstance(Invoicer::class);

    $result = app(Invoicer::class)->issue(test()->fiscalInvoiceRequest());

    expect($result->reportedNet)->toBeNull()
        ->and($result->reportedGross)->toBeNull()
        ->and($result->reportedUnreadable)->toBeFalse();
});

/**
 * Tulajdonképpeni property-teszt: véletlen fillér/egész összegre és a két
 * valós kitevőre (0 és 2) formázva-visszaolvasva ugyanaz jön ki, amit az
 * `amount()` maga is termel — lásd `StripeAmountMapperTest`-et hasonló
 * mintáért.
 */
it('a decimális-string → minor unit olvasás FORDÍTOTTJA az amount() formázásának, tetszőleges összegre', function () {
    mt_srand(20261029);

    // EGYETLEN regisztrált dubló, ami a törzsbe kerülő számjegyet egy
    // hivatkozott változóból olvassa ki minden híváskor — nem egy
    // `Http::fake()` a ciklus belsejében. A Laravel HTTP kliens a fake-eket
    // FELHALMOZZA és az ELSŐT találja meg minden kéréshez, tehát egy ciklusban
    // ismételt `Http::fake()` a második körtől kezdve az ELSŐ kör válaszát
    // adná vissza — ez volt az első alak hibája, amit ez a komment őriz.
    $raw = '0';

    // `use (&$raw)`, nem `fn()`: az arrow function ÉRTÉK szerint zárná be a
    // változót a regisztráció pillanatában, és minden kérés az induló '0'-t
    // látná — pont azt a hibát ismételve meg, amit a fenti komment leír, csak
    // egy szinttel lejjebb.
    Http::fake(['szamlazz.example/*' => function () use (&$raw) {
        return Http::response(
            '<?xml version="1.0" encoding="UTF-8"?><xmlszamlavalasz><sikeres>true</sikeres>'
            ."<szamlaszam>2026-A-1</szamlaszam><szamlabrutto>{$raw}</szamlabrutto></xmlszamlavalasz>"
        );
    }]);

    foreach ([0, 2] as $exponent) {
        $currency = new Currency($exponent === 0 ? 'HUF' : 'EUR', $exponent);

        for ($i = 0; $i < 200; $i++) {
            $minor = mt_rand(0, 999_999_999);

            // Ugyanaz az alak, amit `amount()` termelne: kitevő nélkül az
            // egész szám, kitevővel az egész rész, pont, és a törtrész balra
            // töltve — a teszt ezt saját maga építi, mert `amount()` privát.
            $raw = $exponent === 0
                ? (string) $minor
                : (string) intdiv($minor, 10 ** $exponent).'.'.str_pad((string) ($minor % (10 ** $exponent)), $exponent, '0', STR_PAD_LEFT);

            $result = app(Invoicer::class)->issue(szamlazz_request([
                'amounts' => test()->fiscalAmounts($minor > 0 ? $minor : 1, 0, $currency->code),
            ]));

            expect($result->reportedGross?->amountMinor)->toBe($minor)
                ->and($result->reportedGross?->currency->code)->toBe($currency->code);
        }
    }
});

it('a közösségi adószám az adoszamEU elembe kerül, nem a magyar adoszam-ba (#119)', function () {
    Http::fake(['szamlazz.example/*' => Http::response(szamlazz_ok())]);

    $request = szamlazz_request();
    $request = new IssueInvoiceRequest(...array_merge(get_object_vars($request), [
        'buyer' => new FiscalParty('Beispiel GmbH', '10115', 'Berlin', 'Hauptstr. 1', 'DE', euVatNumber: 'DE123456789'),
    ]));

    app(Invoicer::class)->issue($request);

    Http::assertSent(function (Request $sent): bool {
        expect($sent->body())->toContain('<adoszamEU>DE123456789</adoszamEU>')
            ->and($sent->body())->not->toContain('<adoszam>');

        return true;
    });
});

it('a token-csomag tétele a CSOMAG NEVÉT viseli, a megjegyzés az egycélú utalványt (#84)', function () {
    // Tulajdonosi döntés (2026-10-15, B3): a tétel neve a csomagé (pl.
    // „WhatsApp értesítés S csomag”), a megjegyzésbe kerül, hogy egycélú
    // utalvány, az Áfa tv. 18/A. §-ára hivatkozva. Az adóügyi hivatkozás áll
    // ELŐL: a megjegyzés egy sorra vágódik, és egy hosszú beállított szöveg
    // nem vághatja le a kötelező hivatkozást.
    Http::fake(['szamlazz.example/*' => Http::response(szamlazz_ok())]);

    app(Invoicer::class)->issue(szamlazz_request([
        'lineDescription' => 'WhatsApp értesítés S csomag',
        'remark' => 'Egycélú utalvány (Áfa tv. 18/A. §)',
        'taxReference' => 'Fordított adózás',
    ]));

    Http::assertSent(function (Request $request): bool {
        $body = (string) $request->body();

        return str_contains($body, '<megnevezes>WhatsApp értesítés S csomag</megnevezes>')
            && str_contains($body, '<megjegyzes>Fordított adózás Egycélú utalvány (Áfa tv. 18/A. §)</megjegyzes>');
    });
});

it('tételnév nélkül a beállított alapszöveg marad', function () {
    Http::fake(['szamlazz.example/*' => Http::response(szamlazz_ok())]);

    app(Invoicer::class)->issue(szamlazz_request());

    Http::assertSent(fn (Request $request): bool => str_contains((string) $request->body(), '<megnevezes>Szolgáltatás</megnevezes>')
        && ! str_contains((string) $request->body(), '<megjegyzes>'));
});
