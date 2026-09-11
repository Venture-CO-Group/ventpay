<?php

declare(strict_types=1);

use App\Modules\Invoicing\Domain\Contracts\Invoicer;
use App\Modules\Invoicing\Domain\Invoicing\CorrectionRequest;
use App\Modules\Invoicing\Domain\Invoicing\FiscalDocumentKind;
use App\Modules\Invoicing\Domain\Invoicing\IssueInvoiceRequest;
use App\Modules\Invoicing\Domain\Invoicing\ProformaRequest;
use App\Modules\Invoicing\Domain\Invoicing\ReceiptRequest;
use App\Modules\Invoicing\Domain\Invoicing\StornoRequest;
use App\Modules\Platform\Domain\Money\Currency;
use App\Modules\Platform\Domain\Money\Money;
use Illuminate\Support\Facades\Http;

beforeEach(function () {
    $this->invoicer = app(Invoicer::class);
    $this->request = new IssueInvoiceRequest(
        documentReference: 'bd_1',
        buyerName: 'Alpha Kft.',
        total: Money::of(12_700, new Currency('HUF', 0)),
        fulfilmentDate: '2026-09-11',
    );
});

it('a sorszám NULL-INV-0001 alakú, és növekszik', function () {
    $first = $this->invoicer->issue($this->request);
    $second = $this->invoicer->issue($this->request);

    expect($first->number)->toBe('NULL-INV-0001')
        ->and($second->number)->toBe('NULL-INV-0002');
});

it('a sorszám kimondja magáról, hogy nem fiskális', function () {
    // A fiskális sorszámot a szolgáltató adja (a tizennégy tiltás 6. pontja).
    // Ez itt egy helykitöltő, és a formájának ezt egyértelművé kell tennie.
    expect($this->invoicer->issue($this->request)->number)->toStartWith('NULL-INV-')
        ->and($this->invoicer->issue($this->request)->isFiscal)->toBeFalse();
});

it('a PDF fixture-ből jön, és tényleg PDF', function () {
    $result = $this->invoicer->issue($this->request);

    expect($result->pdf)->not->toBeNull()
        ->and(substr($result->pdf->bytes, 0, 5))->toBe('%PDF-')
        ->and($result->pdf->contentType)->toBe('application/pdf');
});

it('nem hív NAV-ot, és nem állít NAV-státuszt', function () {
    Http::fake();

    $result = $this->invoicer->issue($this->request);

    Http::assertNothingSent();
    expect($result->navStatus)->toBe('not_reported');
});

it('a sztornó, a helyesbítő, a díjbekérő és a nyugta saját fajtát kap', function () {
    $total = Money::of(12_700, new Currency('HUF', 0));

    expect($this->invoicer->storno(new StornoRequest('NULL-INV-0001', 'teljes visszatérítés'))->kind)
        ->toBe(FiscalDocumentKind::Storno)
        ->and($this->invoicer->correct(new CorrectionRequest('NULL-INV-0001', 'adatjavítás', $total))->kind)
        ->toBe(FiscalDocumentKind::Correction)
        ->and($this->invoicer->proforma(new ProformaRequest('bd_1', 'Alpha Kft.', $total))->kind)
        ->toBe(FiscalDocumentKind::Proforma)
        ->and($this->invoicer->receipt(new ReceiptRequest('bd_1', $total))->kind)
        ->toBe(FiscalDocumentKind::Receipt);
});

it('a PDF-et külső azonosítóra is visszaadja', function () {
    $issued = $this->invoicer->issue($this->request);

    expect($this->invoicer->fetchPdf($issued->externalId)->bytes)->toBe($issued->pdf->bytes);
});

it('ismeretlen azonosítóra nem ad üres PDF-et, hanem hibázik', function () {
    expect(fn () => $this->invoicer->fetchPdf('nincs-ilyen'))->toThrow(InvalidArgumentException::class);
});

it('a képességeit kimondja', function () {
    expect($this->invoicer->capabilities()->supports('storno'))->toBeTrue()
        ->and($this->invoicer->capabilities()->supports('nav_reporting'))->toBeFalse();
});
