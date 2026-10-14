<?php

declare(strict_types=1);

use App\Modules\Invoicing\Domain\Contracts\Invoicer;
use App\Modules\Invoicing\Domain\Invoicing\CorrectionRequest;
use App\Modules\Invoicing\Domain\Invoicing\FiscalDocumentKind;
use App\Modules\Invoicing\Domain\Invoicing\ProformaRequest;
use App\Modules\Invoicing\Domain\Invoicing\ReceiptRequest;
use App\Modules\Invoicing\Domain\Invoicing\StornoRequest;
use App\Modules\Invoicing\Infrastructure\NullInvoicer;
use App\Modules\Platform\Domain\Contracts\TenantContext;
use App\Modules\Platform\Domain\Money\Currency;
use App\Modules\Platform\Domain\Money\Money;
use App\Modules\Platform\Domain\Tenancy\Mode;
use App\Modules\Platform\Infrastructure\Eloquent\Tenant;
use Illuminate\Support\Str;
use Tests\Concerns\BuildsFiscalRequests;
use Tests\Concerns\RefreshesSchema;

uses(RefreshesSchema::class, BuildsFiscalRequests::class);

/**
 * A tenanthoz kötés nem díszlet: az idempotencia-kulcs csak tenanton belül
 * egyedi, ezért a determinisztikus azonosítók a tenantot is beleszámítják.
 */
beforeEach(function () {
    $tenant = Tenant::create([
        'slug' => 'null-'.Str::random(6), 'name' => 'Null Kft.', 'timezone' => 'Europe/Budapest',
    ]);

    app(TenantContext::class)->bind($tenant->id, Mode::Test);

    $this->invoicer = app(Invoicer::class);
    $this->huf = new Currency('HUF', 0);
    $this->request = $this->fiscalInvoiceRequest([
        'documentReference' => 'bd_1',
        'buyer' => $this->fiscalBuyer('Alpha Kft.'),
        'fulfilmentDate' => '2026-09-11',
        'idempotencyKey' => 'issue:bd_1',
    ]);
});

it('két tenant ugyanazzal a kulccsal nem kap azonos sorszámot', function () {
    $first = $this->invoicer->issue($this->request)->number;

    $beta = Tenant::create(['slug' => 'beta-'.Str::random(6), 'name' => 'Beta', 'timezone' => 'UTC']);
    app(TenantContext::class)->bind($beta->id, Mode::Test);

    expect(app(Invoicer::class)->issue($this->request)->number)->not->toBe($first);
});

it('a sorszám NULL-INV- alakú, és nem fiskális', function () {
    // A fiskális sorszámot a szolgáltató adja (a tizennégy tiltás 6. pontja).
    // Ez itt helykitöltő, és a formájának és a válasznak is ezt kell mondania.
    $result = $this->invoicer->issue($this->request);

    expect($result->number)->toStartWith('NULL-INV-')
        // Teljes szélességű származtatás: egy 28 bites előtagot 10^8-ra
        // hajtogatva ~24 000 dokumentum után ütközne a sorszám.
        ->and($result->number)->toMatch('/^NULL-INV-[0-9a-f]{16}$/')
        ->and($result->isFiscal)->toBeFalse();
});

it('ugyanarra a kulcsra ugyanazt a dokumentumot adja', function () {
    // Számlálóval ez kérésenként nulláról indulna, és két számlázási futás
    // ugyanazt a sorszámot osztaná ki két nem összetartozó számlára — vagy
    // ütközés egy unique indexen, vagy két számla egy szám alatt.
    $first = $this->invoicer->issue($this->request);
    $second = $this->invoicer->issue($this->request);

    expect($first->number)->toBe($second->number)
        ->and($first->externalId)->toBe($second->externalId);
});

it('másik bizonylat másik sorszámot kap', function () {
    $other = $this->invoicer->issue($this->fiscalInvoiceRequest([
        'documentReference' => 'bd_2',
        'buyer' => $this->fiscalBuyer('Beta Kft.'),
        'amounts' => $this->fiscalAmounts(1_000, 212),
        'fulfilmentDate' => '2026-09-11',
        'idempotencyKey' => 'issue:bd_2',
    ]));

    expect($other->number)->not->toBe($this->invoicer->issue($this->request)->number);
});

it('a fajta is beleszámít — ugyanabból a kulcsból nem lesz két azonos dokumentum', function () {
    $issued = $this->invoicer->issue($this->request);
    $storno = $this->invoicer->storno(new StornoRequest('NULL-INV-0001', 'teljes', 'credit:c1', 'issue:bd_1'));

    expect($issued->externalId)->not->toBe($storno->externalId);
});

it('kulcs nélkül nem állít ki semmit', function () {
    expect(fn () => $this->invoicer->issue($this->fiscalInvoiceRequest([
        'documentReference' => 'bd_3',
        'buyer' => $this->fiscalBuyer('Gamma Kft.'),
        'amounts' => $this->fiscalAmounts(100, 21),
        'fulfilmentDate' => '2026-09-11',
        'idempotencyKey' => '',
    ])))->toThrow(InvalidArgumentException::class);
});

it('a PDF fixture-ből jön, és tényleg PDF', function () {
    $result = $this->invoicer->issue($this->request);

    expect($result->pdf)->not->toBeNull()
        ->and(substr($result->pdf->bytes, 0, 5))->toBe('%PDF-')
        ->and($result->pdf->contentType)->toBe('application/pdf');
});

it('nem hív NAV-ot, és nem állít NAV-státuszt', function () {
    // Http::fake() nélkül: a globális preventStrayRequests erősebb állítás,
    // egy fake elnyelné a véletlen kimenő hívást.
    $result = $this->invoicer->issue($this->request);

    expect($result->navStatus)->toBe('not_reported');
});

it('a sztornó, a helyesbítő, a díjbekérő és a nyugta saját fajtát kap', function () {
    $total = Money::of(12_700, $this->huf);

    expect($this->invoicer->storno(new StornoRequest('NULL-INV-0001', 'teljes', 'credit:c1', 'k1'))->kind)
        ->toBe(FiscalDocumentKind::Storno)
        ->and($this->invoicer->correct(new CorrectionRequest(
            number: 'NULL-INV-0001',
            reason: 'javítás',
            amounts: $this->fiscalAmounts(),
            buyer: $this->fiscalBuyer('Alpha Kft.'),
            fulfilmentDate: '2026-04-10',
            dueDate: '2026-04-10',
            paymentMethod: 'Bankkártya',
            language: 'hu',
            documentReference: 'bd_1',
            idempotencyKey: 'k2',
        ))->kind)
        ->toBe(FiscalDocumentKind::Correction)
        ->and($this->invoicer->proforma(new ProformaRequest('bd_1', 'Alpha Kft.', $total, 'k3'))->kind)
        ->toBe(FiscalDocumentKind::Proforma)
        ->and($this->invoicer->receipt(new ReceiptRequest('bd_1', $total, 'k4'))->kind)
        ->toBe(FiscalDocumentKind::Receipt);
});

it('a PDF-et külső azonosítóra is visszaadja — másik példányból is', function () {
    $issued = $this->invoicer->issue($this->request);

    // Szándékosan friss példány: az archívumból visszaolvasás nem ugyanabban
    // a kérésben történik, mint a kiállítás.
    expect(app()->makeWith(NullInvoicer::class, [])
        ->fetchPdf($issued->externalId)->bytes)->toBe($issued->pdf->bytes);
});

it('ismeretlen azonosítóra nem ad üres PDF-et, hanem hibázik', function () {
    expect(fn () => $this->invoicer->fetchPdf('nincs-ilyen'))->toThrow(InvalidArgumentException::class);
});

it('SEMMILYEN néven nem talál bizonylatot — se hivatkozásra, se külső azonosítóra', function () {
    // Ez a driver nem állít ki semmit, tehát nincs mit megtalálnia. Nem
    // kényelmi null: egy „igen, itt van" azt állítaná, hogy valahol létezik
    // egy fiskális bizonylat, és ez az egyetlen állítás, amit egy hamisítvány
    // soha nem tehet meg. A külső azonosítós keresés ugyanezért ad ugyanennyit.
    $this->invoicer->issue($this->request);

    expect($this->invoicer->findByReference('bd_1'))->toBeNull()
        ->and($this->invoicer->findByExternalKey('issue:bd_1'))->toBeNull();
});

it('a képességeit kimondja', function () {
    expect($this->invoicer->capabilities()->supports('storno'))->toBeTrue()
        ->and($this->invoicer->capabilities()->supports('nav_reporting'))->toBeFalse();
});
