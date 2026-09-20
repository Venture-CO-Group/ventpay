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
use App\Modules\Platform\Domain\Contracts\Currencies;
use App\Modules\Platform\Domain\Money\Money;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Factory as Http;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\Date;
use InvalidArgumentException;
use LogicException;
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

    /**
     * How long a line item's description may be.
     *
     * The provider's own limit is what this stands in for, and checking it is
     * part of HUMAN-QUEUE #3. Until then a conservative bound is better than
     * a rejection: too short costs a truncated sentence, too long costs a
     * document that never gets issued.
     */
    private const MAX_DESCRIPTION_CHARS = 200;

    /** An invoice with its PDF is a few hundred kilobytes. */
    private const MAX_BODY_BYTES = 8_388_608;

    public function __construct(private Http $http, private Currencies $currencies) {}

    public function capabilities(): InvoicerCapabilities
    {
        // What it can actually do today. Advertising a capability that
        // refuses when called makes the list a promise broken at the worst
        // moment — on a refund. `correction` joined the list when `correct()`
        // stopped refusing (HUMAN-QUEUE #62): the capability and the method
        // move together, or the list is a lie in one direction or the other.
        return new InvoicerCapabilities(['storno', 'correction', 'proforma', 'pdf_download', 'nav_reporting']);
    }

    public function issue(IssueInvoiceRequest $request): FiscalDocumentResult
    {
        return $this->send(FiscalDocumentKind::Invoice, $this->invoiceBody($request));
    }

    public function storno(StornoRequest $request): FiscalDocumentResult
    {
        return $this->send(FiscalDocumentKind::Storno, $this->stornoBody($request));
    }

    public function correct(CorrectionRequest $request): FiscalDocumentResult
    {
        // Written, on the owner's instruction of 2026-09-20 (HUMAN-QUEUE #62):
        // build it as though the service answers, so that the credit-note path
        // exists end to end and #51 is a VERIFICATION gate rather than missing
        // work. What stays open is whether these element names are the ones
        // the live Agent API uses — that is #3 and #51, and it is why
        // `INVOICING_LIVE` is still off.
        //
        // Refusing was the honest answer while the body could not carry the
        // amount or the reason. It can now.
        return $this->send(FiscalDocumentKind::Correction, $this->correctionBody($request));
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
        // Same refusal, same reason: the request carries a total and this body
        // has nowhere to put it. A receipt for an unstated amount is not a
        // receipt. HUMAN-QUEUE #51.
        throw new LogicException(
            'This adapter cannot yet build a receipt carrying an amount; see HUMAN-QUEUE #51.'
        );
    }

    public function findByReference(string $documentReference): ?FiscalDocumentResult
    {
        try {
            return $this->send(
                FiscalDocumentKind::Invoice,
                $this->referenceBody('xmlszamlaxml', $documentReference, 'rendelesSzam'),
            );
        } catch (InvoicerRejected $e) {
            $notFound = array_map(
                'strval',
                (array) Config::get('ventpay.invoicing.szamlazz.not_found_codes', [])
            );

            if (in_array($e->errorCode, $notFound, true)) {
                return null;
            }

            // Every other refusal is an unclear answer, not a "no". An agent
            // key that may issue but not query, a rate limit, a code the
            // provider changed: read as "no such document", each of them turns
            // the next step into a SECOND real invoice.
            //
            // The trade is deliberately asymmetric. Issuing that stops needs a
            // person and is reversible; a duplicate fiscal document means a
            // storno and a tax event. So an answer this adapter does not
            // understand is treated as no answer at all.
            throw InvoicerUnavailable::because(
                'the lookup was refused with a code that does not mean "no such document" ('.$e->errorCode.')'
            );
        }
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
        $gross = $this->amount($request->total);
        $currency = $this->escape($request->total->currency->code);
        // The key goes out with the request. Everything the outage path
        // promises — that asking again is safe — rests on the provider seeing
        // it; kept on this side it is a local unique index and nothing more.
        // Whether this provider deduplicates on it is HUMAN-QUEUE #3, and
        // until that is answered the query-back in DatabaseFiscalIssuance is
        // what actually prevents a second invoice.
        $idempotency = $this->escape($request->idempotencyKey);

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
                <szamlaIdempotenciaKulcs>{$idempotency}</szamlaIdempotenciaKulcs>
              </fejlec>
              <elado></elado>
              <vevo><nev>{$buyer}</nev></vevo>
              <tetelek><tetel><brutto>{$gross}</brutto></tetel></tetelek>
            </xmlszamla>
            XML;
    }

    /**
     * A corrective invoice — helyesbítő számla.
     *
     * The provider's own shape: an ordinary `xmlszamla` marked as a
     * correction and pointing at the number it corrects. Its LINE IS
     * NEGATIVE, and that is the whole document — a correction says "this much
     * comes off", not "the invoice now reads this".
     *
     * A storno is a different root element and a different statement; the
     * choice between them is made before this, in `StornoOrCorrection`, and
     * never by eye here.
     *
     * THE SIGN IS THE RISK. A positive line would be a second invoice for the
     * same supply, numbered and reported to the tax authority, and the refusal
     * path never retries to catch it — so the request carries a positive
     * amount to give back and the negation happens once, here, where the
     * provider's dictionary lives.
     */
    private function correctionBody(CorrectionRequest $request): string
    {
        $key = $this->agentKey();
        $buyer = $this->escape($request->buyerName);
        $reference = $this->escape($request->documentReference);
        $corrected = $this->escape($request->number);
        $date = $this->escape($request->fulfilmentDate);
        // THE OPERATOR'S OWN WORDS, ON A NUMBERED DOCUMENT. `reason` is
        // unbounded text internally, and the published-payload guard treats it
        // as prose for exactly the reason that matters here: somebody typed
        // it, and it can carry a ticket number, a name, an email address. This
        // one is not crossing a trust boundary into a log — it is being
        // PRINTED on a tax document the customer receives and the authority is
        // told about.
        //
        // Trimmed to a line, because that is what the field is for, and
        // because a provider's length limit answers with a rejection — and a
        // rejection is never retried, so the ledger would keep a VAT reversal
        // with no document behind it while somebody works out why.
        $reason = $this->escape($this->oneLine($request->reason));
        $gross = $this->amount($request->correctedAmount->negate());
        $currency = $this->escape($request->correctedAmount->currency->code);
        $idempotency = $this->escape($request->idempotencyKey);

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
                <helyesbitoszamla>true</helyesbitoszamla>
                <helyesbitettSzamlaszam>{$corrected}</helyesbitettSzamlaszam>
                <szamlaIdempotenciaKulcs>{$idempotency}</szamlaIdempotenciaKulcs>
              </fejlec>
              <elado></elado>
              <vevo><nev>{$buyer}</nev></vevo>
              <tetelek><tetel><megnevezes>{$reason}</megnevezes><brutto>{$gross}</brutto></tetel></tetelek>
            </xmlszamla>
            XML;
    }

    /**
     * A description a provider will accept, from whatever a person typed.
     *
     * Not a sanitiser — the XML escape does that — but a shape: one line, and
     * short enough that a length limit cannot turn an operator's paragraph
     * into a rejected, never-retried document.
     */
    private function oneLine(string $text): string
    {
        $collapsed = trim((string) preg_replace('/\s+/u', ' ', $text));

        return mb_strimwidth($collapsed, 0, self::MAX_DESCRIPTION_CHARS, '…');
    }

    /**
     * A storno — the invoice cancelled outright.
     *
     * IT CARRIES OUR OWN NAME FOR THE OPERATION, and that is what this method
     * exists for. The first version reused `referenceBody()`, which sends the
     * agent key and the invoice number and nothing else — no `rendelesSzam`,
     * no `szamlaIdempotenciaKulcs`. The issuance path then asked
     * `findByReference()` after a timeout, searching on a reference the
     * provider had never been given: the query-back could not find anything,
     * ever, and the retry went straight to a SECOND storno on an invoice that
     * may already have been cancelled. The second reviewer traced the whole
     * path, and noted when it would start biting — the day HUMAN-QUEUE #3
     * fills in the not-found codes, which is a precondition of going live.
     *
     * TWO ELEMENTS, and no more. The fix needs `rendelesSzam` and
     * `szamlaIdempotenciaKulcs`; my first version also added `eszamla` and
     * `szamlaLetoltes` by copying the invoice body, and neither earns its
     * place — the storno's PDF is fetched separately by `archivePdf()`, so
     * `szamlaLetoltes` buys nothing but a larger response. These endpoints are
     * schema-validated, an unknown element is a REJECTION, and a rejection is
     * never retried: padding this body risks breaking a call that worked.
     *
     * Whether the provider accepts even these two on `xmlszamlast` is #3's to
     * confirm, and #3 names all of them. Sending them is the best this side
     * can do; the issuance path does not TRUST them, and refuses to re-send a
     * storno whose outcome it could not establish.
     */
    private function stornoBody(StornoRequest $request): string
    {
        $key = $this->agentKey();
        $number = $this->escape($request->number);
        $reference = $this->escape($request->documentReference);
        $idempotency = $this->escape($request->idempotencyKey);

        return <<<XML
            <?xml version="1.0" encoding="UTF-8"?>
            <xmlszamlast>
              <beallitasok>
                <szamlaagentkulcs>{$key}</szamlaagentkulcs>
              </beallitasok>
              <fejlec>
                <szamlaszam>{$number}</szamlaszam>
                <rendelesSzam>{$reference}</rendelesSzam>
                <szamlaIdempotenciaKulcs>{$idempotency}</szamlaIdempotenciaKulcs>
              </fejlec>
            </xmlszamlast>
            XML;
    }

    private function referenceBody(string $root, string $externalId, string $field = 'szamlaszam'): string
    {
        $key = $this->agentKey();
        $reference = $this->escape($externalId);

        return <<<XML
            <?xml version="1.0" encoding="UTF-8"?>
            <{$root}>
              <beallitasok><szamlaagentkulcs>{$key}</szamlaagentkulcs></beallitasok>
              <fejlec><{$field}>{$reference}</{$field}></fejlec>
            </{$root}>
            XML;
    }

    /**
     * Our minor units, in the provider's decimal form.
     *
     * This is the same class of mistake the Stripe adapter has its own mapper
     * for, pointing the other way: the domain stores 127,00 EUR as 12700, and
     * an invoice says 127.00. Sent raw, the provider issues a document for a
     * hundred times the amount — accepted, numbered, and reported to the tax
     * authority, with a refusal path that never retries to catch it.
     *
     * String arithmetic, never float: a decimal amount built with division is
     * the first prohibition arriving through the back door.
     *
     * The exponent is checked against the registry rather than trusted from
     * the Money, because the two disagreeing is precisely how a forint stored
     * in fillér gets out — wrong twice, about reality and about the provider.
     */
    private function amount(Money $total): string
    {
        $registered = $this->currencies->get($total->currency->code);

        if ($registered->exponent !== $total->currency->exponent) {
            throw new InvalidArgumentException(sprintf(
                'The amount says %s has %d decimals, the registry says %d — the invoice would be wrong by a factor of %d.',
                $total->currency->code,
                $total->currency->exponent,
                $registered->exponent,
                10 ** abs($registered->exponent - $total->currency->exponent),
            ));
        }

        if ($total->currency->exponent === 0) {
            return (string) $total->amountMinor;
        }

        $digits = ltrim((string) $total->amountMinor, '-');
        $minorUnits = (string) $total->currency->minorUnits();

        $units = bcdiv($digits, $minorUnits, 0);
        $fraction = bcsub($digits, bcmul($units, $minorUnits, 0), 0);
        $sign = $total->amountMinor < 0 ? '-' : '';

        return $sign.$units.'.'.str_pad($fraction, $total->currency->exponent, '0', STR_PAD_LEFT);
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

        $host = (string) parse_url($endpoint, PHP_URL_HOST);
        $allowed = (array) Config::get('ventpay.invoicing.szamlazz.allowed_hosts', []);

        $permitted = array_filter(
            $allowed,
            fn (mixed $suffix): bool => is_string($suffix)
                && ($host === $suffix || str_ends_with($host, '.'.$suffix))
        );

        if ($permitted === []) {
            // A mistyped endpoint is not an attack, but the agent key travels
            // in the body — and a typo sends it somewhere else entirely.
            throw new InvalidArgumentException(
                "The invoicing endpoint host '{$host}' is not one this adapter may talk to."
            );
        }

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
