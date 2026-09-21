<?php

declare(strict_types=1);

namespace App\Modules\Invoicing\Infrastructure;

use App\Modules\Invoicing\Domain\Contracts\Invoicer;
use App\Modules\Invoicing\Domain\InvoicerRejected;
use App\Modules\Invoicing\Domain\InvoicerUnavailable;
use App\Modules\Invoicing\Domain\Invoicing\CorrectionRequest;
use App\Modules\Invoicing\Domain\Invoicing\FiscalAmounts;
use App\Modules\Invoicing\Domain\Invoicing\FiscalDocumentKind;
use App\Modules\Invoicing\Domain\Invoicing\FiscalDocumentResult;
use App\Modules\Invoicing\Domain\Invoicing\FiscalParty;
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
        //
        // `proforma` LEFT it for the same rule. Reading the schema showed the
        // body it shared with an invoice needs a buyer address and a tax
        // breakdown that `ProformaRequest` does not carry, so the method now
        // refuses — and a capability outliving its method is the same lie
        // pointing the other way.
        return new InvoicerCapabilities(['storno', 'correction', 'pdf_download', 'nav_reporting']);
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
        // Refused, and for the reason the receipt is: reading the schema
        // (HUMAN-QUEUE #3) turned what looked like a shared body into four
        // required facts a `ProformaRequest` does not carry — the buyer's
        // postcode, city and street, and the line's net, VAT and rate. A
        // proforma built from a name and a gross total would be rejected, and
        // a rejection is never retried.
        //
        // The capability list says so too, which is the point: a list that
        // promised this would break at the worst moment.
        throw new LogicException(
            'A proforma needs the same buyer address and tax breakdown an invoice does, and '
            .'ProformaRequest carries neither; see HUMAN-QUEUE #51.'
        );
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

    /**
     * An invoice, in the shape the Agent API's XSD actually describes.
     *
     * REWRITTEN AGAINST THE PUBLISHED SCHEMA (HUMAN-QUEUE #3, 2026-09-21),
     * and what the check found was not a detail: the previous body would have
     * been rejected outright. It sent `<szamlaIdempotenciaKulcs>`, which does
     * not exist anywhere in the schema; it sent `<brutto>`, where the element
     * is `bruttoErtek`; and it omitted eleven elements the XSD marks
     * required, among them the buyer's postcode, city and street, the payment
     * deadline, the payment method, the document language, and every one of
     * the line's amounts.
     *
     * These endpoints validate against the XSD and a rejection is never
     * retried, so every invoice would have failed permanently the moment
     * `INVOICING_LIVE` was flipped — silently, in the sense that nothing here
     * could have told us first. The gate was right to exist and right to be
     * closed by reading rather than by guessing.
     *
     * ORDER MATTERS. An XSD sequence is ordered, so these elements are laid
     * out in the schema's order and not in a reader's preferred one.
     *
     * The key lives in `szamlaKulsoAzon`, which the documentation describes as
     * the third-party system's own identifier — *"later the invoice can be
     * queried with this key"* — which is precisely what the outage path needs
     * it for.
     */
    private function invoiceBody(IssueInvoiceRequest $request): string
    {
        return $this->documentBody(
            reference: $request->documentReference,
            buyer: $request->buyer,
            amounts: $request->amounts,
            fulfilmentDate: $request->fulfilmentDate,
            dueDate: $request->dueDate,
            paymentMethod: $request->paymentMethod,
            language: $request->language,
            idempotencyKey: $request->idempotencyKey,
            note: $request->taxReference,
            description: 'Szolgáltatás',
            negate: false,
        );
    }

    /**
     * A corrective invoice — helyesbítő számla.
     *
     * The provider's own shape: an ordinary `xmlszamla` marked as a
     * correction and pointing at the number it corrects, with the line
     * NEGATIVE. A correction says "this much comes off", not "the invoice now
     * reads this".
     *
     * A storno is a different root element and a different statement; the
     * choice between them is made before this, in `StornoOrCorrection`, and
     * never by eye here.
     *
     * THE SIGN IS THE RISK. A positive line would be a second invoice for the
     * same supply, numbered and reported to the tax authority, and the
     * refusal path never retries to catch it — so the request carries a
     * positive amount to give back and the negation happens once, here, where
     * the provider's dictionary lives.
     */
    private function correctionBody(CorrectionRequest $request): string
    {
        return $this->documentBody(
            reference: $request->documentReference,
            buyer: $request->buyer,
            amounts: $request->amounts,
            fulfilmentDate: $request->fulfilmentDate,
            dueDate: $request->dueDate,
            paymentMethod: $request->paymentMethod,
            language: $request->language,
            idempotencyKey: $request->idempotencyKey,
            note: $request->taxReference,
            description: $this->oneLine($request->reason),
            negate: true,
            corrects: $request->number,
        );
    }

    /**
     * The one body both an invoice and a correction have, because in this
     * provider's dictionary they are the same document with two elements
     * added.
     */
    private function documentBody(
        string $reference,
        FiscalParty $buyer,
        FiscalAmounts $amounts,
        string $fulfilmentDate,
        string $dueDate,
        string $paymentMethod,
        string $language,
        string $idempotencyKey,
        ?string $note,
        string $description,
        bool $negate,
        ?string $corrects = null,
    ): string {
        $key = $this->agentKey();
        $currency = $this->escape($amounts->gross->currency->code);

        $net = $this->amount($negate ? $amounts->net->negate() : $amounts->net);
        $vat = $this->amount($negate ? $amounts->vat->negate() : $amounts->vat);
        $gross = $this->amount($negate ? $amounts->gross->negate() : $amounts->gross);

        // Optional elements, each in its own place in the sequence. Built as
        // strings rather than interpolated conditionals so the order stays
        // readable against the XSD.
        $noteLine = $note === null || trim($note) === ''
            ? ''
            : '    <megjegyzes>'.$this->escape($this->oneLine($note))."</megjegyzes>\n";

        $correctionLines = $corrects === null ? '' : sprintf(
            "    <helyesbitoszamla>true</helyesbitoszamla>\n    <helyesbitettSzamlaszam>%s</helyesbitettSzamlaszam>\n",
            $this->escape($corrects),
        );

        $taxNumberLine = $buyer->taxNumber === null || trim($buyer->taxNumber) === ''
            ? ''
            : '    <adoszam>'.$this->escape($buyer->taxNumber)."</adoszam>\n";

        return <<<XML
            <?xml version="1.0" encoding="UTF-8"?>
            <xmlszamla>
              <beallitasok>
                <szamlaagentkulcs>{$key}</szamlaagentkulcs>
                <eszamla>true</eszamla>
                <szamlaLetoltes>true</szamlaLetoltes>
                <szamlaKulsoAzon>{$this->escape($idempotencyKey)}</szamlaKulsoAzon>
              </beallitasok>
              <fejlec>
                <teljesitesDatum>{$this->escape($fulfilmentDate)}</teljesitesDatum>
                <fizetesiHataridoDatum>{$this->escape($dueDate)}</fizetesiHataridoDatum>
                <fizmod>{$this->escape($paymentMethod)}</fizmod>
                <penznem>{$currency}</penznem>
                <szamlaNyelve>{$this->escape($language)}</szamlaNyelve>
            {$noteLine}    <rendelesSzam>{$this->escape($reference)}</rendelesSzam>
            {$correctionLines}  </fejlec>
              <elado></elado>
              <vevo>
                <nev>{$this->escape($buyer->name)}</nev>
                <orszag>{$this->escape($buyer->country)}</orszag>
                <irsz>{$this->escape($buyer->postalCode)}</irsz>
                <telepules>{$this->escape($buyer->city)}</telepules>
                <cim>{$this->escape($buyer->street)}</cim>
            {$taxNumberLine}  </vevo>
              <tetelek>
                <tetel>
                  <megnevezes>{$this->escape($description)}</megnevezes>
                  <mennyiseg>1</mennyiseg>
                  <mennyisegiEgyseg>db</mennyisegiEgyseg>
                  <nettoEgysegar>{$net}</nettoEgysegar>
                  <afakulcs>{$this->escape($amounts->rate)}</afakulcs>
                  <nettoErtek>{$net}</nettoErtek>
                  <afaErtek>{$vat}</afaErtek>
                  <bruttoErtek>{$gross}</bruttoErtek>
                </tetel>
              </tetelek>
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
     * Its own root, `xmlszamlast`, with its own schema — and reading that
     * schema (HUMAN-QUEUE #3) corrected two guesses in a row. It has no
     * `rendelesSzam` and no idempotency element at all; what it has is
     * `szamlaKulsoAzon` in `beallitasok`, the same external identifier the
     * invoice carries, which is what a query-back after a timeout can search
     * on. And `eszamla` and `szamlaLetoltes` are REQUIRED here — the previous
     * round removed them on the reasoning that a minimal body is safer, which
     * was sound reasoning about the wrong facts.
     *
     * The reason does not travel: this schema's `megjegyzes` is a note on the
     * storno, not a line description, and nothing in it is required to
     * explain the cancellation. We keep the operator's words in our own
     * records instead.
     */
    private function stornoBody(StornoRequest $request): string
    {
        $key = $this->agentKey();
        $number = $this->escape($request->number);
        $reference = $this->escape($request->documentReference);

        return <<<XML
            <?xml version="1.0" encoding="UTF-8"?>
            <xmlszamlast>
              <beallitasok>
                <szamlaagentkulcs>{$key}</szamlaagentkulcs>
                <eszamla>true</eszamla>
                <szamlaLetoltes>true</szamlaLetoltes>
                <szamlaKulsoAzon>{$reference}</szamlaKulsoAzon>
              </beallitasok>
              <fejlec>
                <szamlaszam>{$number}</szamlaszam>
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
