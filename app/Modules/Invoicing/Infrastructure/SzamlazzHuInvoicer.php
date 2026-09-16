<?php

declare(strict_types=1);

namespace App\Modules\Invoicing\Infrastructure;

use App\Modules\Invoicing\Domain\Contracts\Invoicer;
use App\Modules\Invoicing\Domain\InvoicerRejected;
use App\Modules\Invoicing\Domain\InvoicerUnavailable;
use App\Modules\Invoicing\Domain\Invoicing\CorrectionRequest;
use App\Modules\Invoicing\Domain\Invoicing\FiscalDocumentKind;
use App\Modules\Invoicing\Domain\Invoicing\FiscalDocumentResult;
use App\Modules\Invoicing\Domain\Invoicing\InvoicerCapabilities;
use App\Modules\Invoicing\Domain\Invoicing\IssueInvoiceRequest;
use App\Modules\Invoicing\Domain\Invoicing\PdfResult;
use App\Modules\Invoicing\Domain\Invoicing\ProformaRequest;
use App\Modules\Invoicing\Domain\Invoicing\ReceiptRequest;
use App\Modules\Invoicing\Domain\Invoicing\StornoRequest;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Factory as Http;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\Date;
use InvalidArgumentException;
use SimpleXMLElement;
use Throwable;

/**
 * The Számlázz.hu Agent API (specifikáció 13.3).
 *
 * Everything the provider's dictionary contains stops at this class: the XML,
 * the Hungarian element names, the numeric error codes, the encoding. What
 * leaves is a FiscalDocumentResult, and no other module knows this provider
 * exists — the seventh prohibition, applied to an invoicer rather than a
 * gateway.
 *
 * ventPay does not report to the tax authority and never will (the sixth
 * prohibition): Számlázz.hu does that, and what comes back about it is stored
 * verbatim in `navStatus` rather than interpreted.
 *
 * The one distinction this class exists to make, and the reason it has two
 * exception types rather than one: a provider that is DOWN and a provider that
 * REFUSED are different events. The first is retried behind the same
 * idempotency key; the second never is, because the same request gets the same
 * answer and a loop around it is a document that stays unissued while nobody
 * is told. Conflating them either spins forever or gives up on an outage.
 *
 * The fixtures under tests are NOT recordings. The element names and the error
 * codes follow the published Agent API description and have to be checked
 * against the live service before INVOICING_LIVE is flipped — HUMAN-QUEUE #3.
 */
final readonly class SzamlazzHuInvoicer implements Invoicer
{
    private const TIMEOUT_SECONDS = 30;

    private const CONNECT_TIMEOUT_SECONDS = 10;

    /** An invoice with its PDF is a few hundred kilobytes. */
    private const MAX_BODY_BYTES = 8_388_608;

    public function __construct(private Http $http) {}

    public function capabilities(): InvoicerCapabilities
    {
        return new InvoicerCapabilities(['storno', 'correction', 'proforma', 'receipt', 'pdf_download', 'nav_report']);
    }

    public function issue(IssueInvoiceRequest $request): FiscalDocumentResult
    {
        return $this->send(FiscalDocumentKind::Invoice, $this->invoiceBody($request));
    }

    public function storno(StornoRequest $request): FiscalDocumentResult
    {
        return $this->send(FiscalDocumentKind::Storno, $this->referenceBody('xmlszamlast', $request->number));
    }

    public function correct(CorrectionRequest $request): FiscalDocumentResult
    {
        return $this->send(FiscalDocumentKind::Correction, $this->referenceBody('xmlszamla', $request->number));
    }

    public function proforma(ProformaRequest $request): FiscalDocumentResult
    {
        // A proforma carries the same fields as an invoice; only the provider's
        // root element differs, and that difference stops here.
        return $this->send(FiscalDocumentKind::Proforma, $this->invoiceBody(new IssueInvoiceRequest(
            documentReference: $request->documentReference,
            buyerName: $request->buyerName,
            total: $request->total,
            // A proforma has no fulfilment date of its own — it is a request
            // for payment, not a record of a supply. The provider's field is
            // required, so the day it is asked for is what goes in.
            fulfilmentDate: Date::now()->toDateString(),
            idempotencyKey: $request->idempotencyKey,
        )));
    }

    public function receipt(ReceiptRequest $request): FiscalDocumentResult
    {
        return $this->send(
            FiscalDocumentKind::Receipt,
            $this->referenceBody('xmlnyugtacreate', $request->documentReference),
        );
    }

    public function fetchPdf(string $externalId): PdfResult
    {
        $result = $this->send(FiscalDocumentKind::Invoice, $this->referenceBody('xmlszamlapdf', $externalId));

        return $result->pdf ?? throw InvoicerUnavailable::because('the answer carried no document');
    }

    private function send(FiscalDocumentKind $kind, string $body): FiscalDocumentResult
    {
        try {
            $response = $this->http
                ->attach('action-xmlagentxmlfile', $body, 'request.xml')
                ->timeout(self::TIMEOUT_SECONDS)
                ->connectTimeout(self::CONNECT_TIMEOUT_SECONDS)
                ->post($this->endpoint());
        } catch (ConnectionException $e) {
            throw InvoicerUnavailable::because('the service did not answer', $e);
        }

        if ($response->failed()) {
            // The status only, never the body: a provider's error page can
            // carry the request back, and this message reaches a log.
            throw InvoicerUnavailable::because('the service answered '.$response->status());
        }

        if (strlen($response->body()) > self::MAX_BODY_BYTES) {
            throw InvoicerUnavailable::because('the answer was larger than an invoice can be');
        }

        return $this->read($kind, $response->body());
    }

    private function read(FiscalDocumentKind $kind, string $body): FiscalDocumentResult
    {
        $parsed = $this->parse($body);

        if (trim((string) ($parsed->sikeres ?? '')) !== 'true') {
            $code = trim((string) ($parsed->hibakod ?? ''));

            // The provider's own message is deliberately dropped. It is written
            // for somebody looking at their own account and quotes the request
            // back — the buyer's name, their tax number — and this becomes a
            // log line and an error_code column.
            throw InvoicerRejected::withCode($code === '' ? 'unknown' : $code);
        }

        $number = trim((string) ($parsed->szamlaszam ?? ''));

        if ($number === '') {
            // Success with no serial number is not success. ventPay does not
            // generate one (the sixth prohibition), so there is nothing to
            // store and nothing to invent — and a retry is the right answer,
            // because the provider may well have issued it.
            throw InvoicerUnavailable::because('the answer reported success without a serial number');
        }

        return new FiscalDocumentResult(
            externalId: $number,
            number: $number,
            kind: $kind,
            // Issued by a provider that reports to the tax authority, so this
            // one is real — unlike everything the null driver hands out.
            isFiscal: true,
            pdf: $this->pdf($parsed),
            navStatus: trim((string) ($parsed->navStatus ?? 'not_reported')) ?: 'not_reported',
        );
    }

    private function pdf(SimpleXMLElement $parsed): ?PdfResult
    {
        $encoded = trim((string) ($parsed->pdf ?? ''));

        if ($encoded === '') {
            return null;
        }

        $bytes = base64_decode($encoded, true);

        return $bytes === false ? null : new PdfResult($bytes);
    }

    private function parse(string $body): SimpleXMLElement
    {
        $previous = libxml_use_internal_errors(true);

        try {
            // LIBXML_NONET and no LIBXML_NOENT: entities are not substituted,
            // so neither an external entity nor an expansion has anything to
            // act on. The provider is trusted; the bytes on the wire are not.
            $parsed = simplexml_load_string($body, options: LIBXML_NONET | LIBXML_NOCDATA);
        } catch (Throwable) {
            $parsed = false;
        } finally {
            libxml_clear_errors();
            libxml_use_internal_errors($previous);
        }

        return $parsed instanceof SimpleXMLElement
            ? $parsed
            : throw InvoicerUnavailable::because('the answer is not XML this adapter can read');
    }

    private function invoiceBody(IssueInvoiceRequest $request): string
    {
        $key = $this->agentKey();
        $buyer = $this->escape($request->buyerName);
        $reference = $this->escape($request->documentReference);
        $date = $this->escape($request->fulfilmentDate);
        $gross = $request->total->amountMinor;
        $currency = $this->escape($request->total->currency->code);

        return <<<XML
            <?xml version="1.0" encoding="UTF-8"?>
            <xmlszamla>
              <beallitasok>
                <szamlaagentkulcs>{$key}</szamlaagentkulcs>
                <eszamla>true</eszamla>
                <szamlaLetoltes>true</szamlaLetoltes>
              </beallitasok>
              <fejlec>
                <teljesitesDatum>{$date}</teljesitesDatum>
                <penznem>{$currency}</penznem>
                <rendelesSzam>{$reference}</rendelesSzam>
              </fejlec>
              <elado></elado>
              <vevo><nev>{$buyer}</nev></vevo>
              <tetelek><tetel><brutto>{$gross}</brutto></tetel></tetelek>
            </xmlszamla>
            XML;
    }

    private function referenceBody(string $root, string $externalId): string
    {
        $key = $this->agentKey();
        $reference = $this->escape($externalId);

        return <<<XML
            <?xml version="1.0" encoding="UTF-8"?>
            <{$root}>
              <beallitasok><szamlaagentkulcs>{$key}</szamlaagentkulcs></beallitasok>
              <fejlec><szamlaszam>{$reference}</szamlaszam></fejlec>
            </{$root}>
            XML;
    }

    /**
     * Everything interpolated into the body goes through here.
     *
     * A buyer's name is free text somebody typed, and an ampersand in it would
     * otherwise make the document unparseable at the provider — reported back
     * as a refusal that looks like our fault and is.
     */
    private function escape(string $value): string
    {
        return htmlspecialchars($value, ENT_XML1 | ENT_QUOTES, 'UTF-8');
    }

    private function agentKey(): string
    {
        $key = (string) Config::get('ventpay.invoicing.szamlazz.agent_key');

        if (trim($key) === '') {
            // Refused here rather than sent empty: the provider would answer
            // with a refusal, which is never retried, and a missing credential
            // is an outage of ours rather than a bad request.
            throw InvoicerUnavailable::because('no agent key is configured');
        }

        return $this->escape($key);
    }

    private function endpoint(): string
    {
        $endpoint = (string) Config::get('ventpay.invoicing.szamlazz.endpoint');

        if (! str_starts_with($endpoint, 'https://')) {
            // The agent key travels in this request and an invoice comes back.
            // Over plain HTTP anybody on the path has both.
            throw new InvalidArgumentException(
                'The invoicing endpoint must be https: the agent key travels in the request body.'
            );
        }

        return $endpoint;
    }
}
