<?php

declare(strict_types=1);

use App\Modules\Invoicing\Domain\Contracts\Invoicer;
use App\Modules\Invoicing\Domain\Invoicing\CorrectionRequest;
use App\Modules\Invoicing\Domain\Invoicing\FiscalDocumentKind;
use App\Modules\Invoicing\Domain\Invoicing\IssueInvoiceRequest;
use App\Modules\Invoicing\Domain\Invoicing\ProformaRequest;
use App\Modules\Invoicing\Domain\Invoicing\ReceiptRequest;
use App\Modules\Invoicing\Domain\Invoicing\StornoRequest;
use App\Modules\Invoicing\Infrastructure\NullInvoicer;
use App\Modules\Platform\Domain\Money\Currency;
use App\Modules\Platform\Domain\Money\Money;

beforeEach(function () {
    $this->invoicer = app(Invoicer::class);
    $this->huf = new Currency('HUF', 0);
    $this->request = new IssueInvoiceRequest(
        documentReference: 'bd_1',
        buyerName: 'Alpha Kft.',
        total: Money::of(12_700, $this->huf),
        fulfilmentDate: '2026-09-11',
        idempotencyKey: 'issue:bd_1',
    );
});

it('a sorszám NULL-INV- alakú, és nem fiskális', function () {
    // A fiskális sorszámot a szolgáltató adja (a tizennégy tiltás 6. pontja).
    // Ez itt helykitöltő, és a formájának és a válasznak is ezt kell mondania.
    $result = $this->invoicer->issue($this->request);

    expect($result->number)->toStartWith('NULL-INV-')
        ->and($result->number)->toMatch('/^NULL-INV-\d{8}$/')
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
    $other = $this->invoicer->issue(new IssueInvoiceRequest(
        documentReference: 'bd_2',
        buyerName: 'Beta Kft.',
        total: Money::of(1_000, $this->huf),
        fulfilmentDate: '2026-09-11',
        idempotencyKey: 'issue:bd_2',
    ));

    expect($other->number)->not->toBe($this->invoicer->issue($this->request)->number);
});

it('a fajta is beleszámít — ugyanabból a kulcsból nem lesz két azonos dokumentum', function () {
    $issued = $this->invoicer->issue($this->request);
    $storno = $this->invoicer->storno(new StornoRequest('NULL-INV-0001', 'teljes', 'issue:bd_1'));

    expect($issued->externalId)->not->toBe($storno->externalId);
});

it('kulcs nélkül nem állít ki semmit', function () {
    expect(fn () => $this->invoicer->issue(new IssueInvoiceRequest(
        documentReference: 'bd_3',
        buyerName: 'Gamma Kft.',
        total: Money::of(100, $this->huf),
        fulfilmentDate: '2026-09-11',
        idempotencyKey: '',
    )))->toThrow(InvalidArgumentException::class);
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

    expect($this->invoicer->storno(new StornoRequest('NULL-INV-0001', 'teljes', 'k1'))->kind)
        ->toBe(FiscalDocumentKind::Storno)
        ->and($this->invoicer->correct(new CorrectionRequest('NULL-INV-0001', 'javítás', $total, 'k2'))->kind)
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

it('a képességeit kimondja', function () {
    expect($this->invoicer->capabilities()->supports('storno'))->toBeTrue()
        ->and($this->invoicer->capabilities()->supports('nav_reporting'))->toBeFalse();
});
