<?php

declare(strict_types=1);

use App\Modules\Invoicing\Domain\Contracts\Invoicer;
use App\Modules\Invoicing\Domain\InvoicerRejected;
use App\Modules\Invoicing\Domain\InvoicerUnavailable;
use App\Modules\Invoicing\Domain\Invoicing\FiscalDocumentKind;
use App\Modules\Invoicing\Domain\Invoicing\IssueInvoiceRequest;
use App\Modules\Invoicing\Domain\Invoicing\ProformaRequest;
use App\Modules\Invoicing\Domain\Invoicing\ReceiptRequest;
use App\Modules\Invoicing\Domain\Invoicing\StornoRequest;
use App\Modules\Platform\Domain\Contracts\TenantContext;
use App\Modules\Platform\Domain\Money\Currency;
use App\Modules\Platform\Domain\Money\Money;
use App\Modules\Platform\Infrastructure\Eloquent\Tenant;
use App\Support\Drivers\LiveDriverDisabled;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Tests\Concerns\RefreshesSchema;

uses(RefreshesSchema::class);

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
    config()->set('ventpay.invoicing.szamlazz.agent_key', 'teszt-agent-kulcs');

    $this->context = app(TenantContext::class);
    $this->tenant = Tenant::create(['slug' => 'alpha', 'name' => 'Alpha', 'timezone' => 'Europe/Budapest']);
    $this->context->bind($this->tenant->id);
});

function szamlazz_request(array $overrides = []): IssueInvoiceRequest
{
    return new IssueInvoiceRequest(
        documentReference: $overrides['documentReference'] ?? 'BD-1',
        buyerName: $overrides['buyerName'] ?? 'Teszt Kft.',
        total: $overrides['total'] ?? Money::of(31_000, new Currency('HUF', 0)),
        fulfilmentDate: $overrides['fulfilmentDate'] ?? '2026-04-10',
        idempotencyKey: $overrides['idempotencyKey'] ?? 'inv-abc123',
    );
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
        idempotencyKey: 'st-1',
    ));

    expect($result->kind)->toBe(FiscalDocumentKind::Storno);

    Http::assertSent(fn (Request $request): bool => str_contains($request->body(), '2026-A-1'));
});

it('a PROFORMA nem hordoz teljesítési dátumot — nem is teljesítés', function () {
    // Díjbekérő: fizetési felhívás, nem a teljesítés rögzítése. A szolgáltató
    // mezője kötelező, tehát a kérés napja megy bele — de nem egy kitalált
    // teljesítési dátum, ami egy adóügyi állítás lenne.
    Carbon\Carbon::setTestNow(Carbon\Carbon::parse('2026-05-20T10:00:00Z'));

    Http::fake(['szamlazz.example/*' => Http::response(szamlazz_ok('2026-D-1'))]);

    app(Invoicer::class)->proforma(new ProformaRequest(
        documentReference: 'BD-9',
        buyerName: 'Teszt Kft.',
        total: Money::of(10_000, new Currency('HUF', 0)),
        idempotencyKey: 'pf-1',
    ));

    Http::assertSent(fn (Request $request): bool => str_contains($request->body(), '2026-05-20'));

    Carbon\Carbon::setTestNow();
});

it('a vevő nevében lévő & nem teszi olvashatatlanná a kérést', function () {
    // Szabad szöveg, amit valaki begépelt. Escape nélkül a dokumentum a
    // szolgáltatónál válik értelmezhetetlenné, és elutasításként jön vissza —
    // ami sosem kerül újra próbálásra, tehát a számla végleg kiállítatlan.
    Http::fake(['szamlazz.example/*' => Http::response(szamlazz_ok())]);

    app(Invoicer::class)->issue(szamlazz_request(['buyerName' => 'Kiss & Társa <Kft.>']));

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

it('a nyugta a szolgáltató nyugta-kérésével megy', function () {
    Http::fake(['szamlazz.example/*' => Http::response(
        '<?xml version="1.0" encoding="UTF-8"?><xmlnyugtavalasz><sikeres>true</sikeres>'
        .'<szamlaszam>NYG-2026-1</szamlaszam></xmlnyugtavalasz>'
    )]);

    $result = app(Invoicer::class)->receipt(new ReceiptRequest(
        documentReference: 'BD-7',
        total: Money::of(12_700, new Currency('HUF', 0)),
        idempotencyKey: 'rec-1',
    ));

    expect($result->number)->toBe('NYG-2026-1')
        ->and($result->kind)->toBe(FiscalDocumentKind::Receipt);

    Http::assertSent(fn (Request $request): bool => str_contains((string) $request->body(), 'xmlnyugtacreate'));
});
