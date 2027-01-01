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
use App\Modules\Invoicing\Domain\Invoicing\FiscalExchangeRate;
use App\Modules\Invoicing\Domain\Invoicing\FiscalParty;
use App\Modules\Invoicing\Domain\Invoicing\InvoicerCapabilities;
use App\Modules\Invoicing\Domain\Invoicing\InvoiceRole;
use App\Modules\Invoicing\Domain\Invoicing\IssueInvoiceRequest;
use App\Modules\Invoicing\Domain\Invoicing\PdfResult;
use App\Modules\Invoicing\Domain\Invoicing\ProformaRequest;
use App\Modules\Invoicing\Domain\Invoicing\ReceiptRequest;
use App\Modules\Invoicing\Domain\Invoicing\StornoRequest;
use App\Modules\Invoicing\Domain\RequestNotBuildable;
use App\Modules\Platform\Domain\Contracts\Currencies;
use App\Modules\Platform\Domain\Contracts\TenantContext;
use App\Modules\Platform\Domain\Money\Currency;
use App\Modules\Platform\Domain\Money\Money;
use App\Modules\Platform\Domain\Secrets\CredentialUnavailable;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Factory as Http;
use Illuminate\Support\Facades\Config;
use InvalidArgumentException;
use LogicException;
use SensitiveParameter;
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

    /**
     * The multipart field name is how the provider tells the operations apart.
     *
     * Not the root element: the request is a file upload, and the FIELD it
     * arrives under selects the handler. All four bodies went out under the
     * invoice-creation name, so a storno would have been validated against
     * `xmlszamla`, refused — and a refusal is never retried, which meant the
     * cancellation stopped for good, and the query-back with it.
     *
     * The names come from three independent third-party clients that agree
     * (`ewngs/szamlazz.js`, `theriverman/szamlazz.py`, `zoparga/laravel-szamlazzhu`);
     * the provider's own documentation answers an anonymous reader with 403.
     * HUMAN-QUEUE #3 carries the sandbox confirmation.
     */
    /**
     * Our own stand-in for "the provider said no and we could not read why".
     *
     * Named as a constant so the one place that must never treat it as an
     * answer can say so by name rather than by string.
     */
    private const UNREADABLE = 'unknown';

    private const ACTION_INVOICE = 'action-xmlagentxmlfile';

    private const ACTION_STORNO = 'action-szamla_agent_st';

    private const ACTION_QUERY = 'action-szamla_agent_xml';

    private const ACTION_PDF = 'action-szamla_agent_pdf';

    /**
     * The response form we ask for, everywhere.
     *
     * Version 1 — and "not set" means 1 — answers with the PDF as the response
     * BODY and the serial number in HTTP headers; on an error it answers with
     * a plain-text line starting `[ERR]`. This adapter reads XML, so under
     * version 1 every single invoice would have come back unreadable, been
     * read as an outage, spent its eight attempts and ended `abandoned` —
     * while a real, numbered, tax-reported invoice sat at the provider that
     * nothing here knew about.
     *
     * Version 2 answers with `xmlszamlavalasz` either way, the PDF base64 in
     * a `<pdf>` element. That is what `read()` has always expected; it was
     * simply never asked for.
     */
    private const RESPONSE_VERSION = 2;

    /**
     * Every ventPay document is an ELECTRONIC invoice.
     *
     * `eszamla` is not a formatting preference: it decides whether the
     * document is an e-invoice or paper, and with it which serial range the
     * number comes from. A storno takes the storno request's value rather
     * than the original's, and a mismatch is accepted silently — so the two
     * places that send this have to agree, which is why it is one constant
     * and not two literals.
     *
     * True everywhere, deliberately: ventPay has no way to post paper, and a
     * tenant's account must be able to issue e-invoices before
     * `INVOICING_LIVE` goes on (HUMAN-QUEUE #3). Not configurable, because a
     * switch here would let somebody change the legal form of a document by
     * editing an env file.
     */
    private const ELECTRONIC = 'true';

    /**
     * The languages the provider's schema names, and no others.
     *
     * `szamlaNyelve` is an enumerated type in `xmlszamla.xsd`, so a value
     * outside this set is not a document in the wrong language — it is a
     * document the provider REJECTS, and a rejection is never retried. The
     * value comes from `SZAMLAZZ_LANGUAGE`, which means one character in one
     * env file can stop every invoice in a tenant, at issuing time, with a
     * schema error as the only clue.
     *
     * Two of these will catch somebody out, and they are worth naming: Czech
     * is `cz` here and Slovenian `si`, not the ISO 639-1 `cs` and `sl` our own
     * localisation uses. Every other language ventPay ships — hu, en, de, fr,
     * it, es, ru — is spelled the same in both.
     *
     * A constant and not config: this is the provider's own value set, read
     * out of the schema beside it in `tests/Fixtures/szamlazz-xsd`, and a
     * contract test holds the two together. Making it configurable would let
     * somebody "fix" a rejection by widening the list, which fixes nothing.
     *
     * The schema and the prose documentation DISAGREE — the page lists eight
     * (de, en, it, hu, fr, ro, sk, hr), the XSD these fifteen. We follow the
     * XSD, because that is what validates the request, and HUMAN-QUEUE #3
     * carries the question of which one is current.
     *
     * @var list<string>
     */
    private const LANGUAGES = [
        'hu', 'en', 'de', 'it', 'ro', 'sk', 'hr', 'fr', 'es', 'cz', 'pl', 'bg', 'nl', 'ru', 'si',
    ];

    /**
     * @param  ?string  $merchantAgentKey  a merchant's OWN key (ADR 0012 8., V7a), set only through
     *                                     `forMerchantKey()`; null = the deployment's configured key
     */
    public function __construct(
        private Http $http,
        private Currencies $currencies,
        private TenantContext $tenants,
        private InvoicerCredentialResolver $credentials,
        #[SensitiveParameter] private ?string $merchantAgentKey = null,
    ) {}

    /**
     * The same adapter, speaking with one merchant's agent key instead of the
     * deployment's (ADR 0012 8.). Everything else — endpoint, host allow-list,
     * the reading of refusals — is unchanged.
     */
    public function forMerchantKey(#[SensitiveParameter] string $agentKey): self
    {
        return new self($this->http, $this->currencies, $this->tenants, $this->credentials, $agentKey);
    }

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
        return $this->orTheOneAlreadyThere(
            fn (): FiscalDocumentResult => $this->send(
                self::ACTION_INVOICE, FiscalDocumentKind::Invoice, $this->invoiceBody($request),
                $request->amounts->gross->currency,
            ),
            $request->documentReference,
        );
    }

    /**
     * "That order number already exists" means THE INVOICE EXISTS.
     *
     * The provider's own duplicate protection is the order number, refused
     * with a code of its own — and this class treats every refusal as final,
     * because a refusal usually means the request was wrong and repeating it
     * would be wrong twice. This one is the opposite: it means the request
     * was right and already succeeded, most likely on an attempt whose answer
     * we never saw. Left as a plain refusal, the document ends `failed` with
     * a real numbered invoice standing at the provider that nothing here
     * knows about — the exact split the query-back exists to close, arriving
     * through a door it was not watching.
     *
     * So: ask. If the invoice is there, that is the answer, and issuing is
     * over. If it is not, then the code meant something else and the refusal
     * stands, unchanged.
     *
     * Only issuing and correcting go through here. A repeated storno is not
     * refused at all — the provider answers with the cancellation that
     * already exists — so there is no code to read.
     *
     * @param  callable(): FiscalDocumentResult  $send
     */
    private function orTheOneAlreadyThere(callable $send, string $reference): FiscalDocumentResult
    {
        try {
            return $send();
        } catch (InvoicerRejected $e) {
            $duplicate = array_map(
                'strval',
                (array) Config::get('ventpay.invoicing.szamlazz.already_issued_codes', [])
            );

            if (! in_array($e->errorCode, $duplicate, true)) {
                throw $e;
            }

            // `?? throw $e`: "the order number exists" and "there is no such
            // order number" cannot both be true, so an empty answer here is
            // not a no — it is two statements that do not fit together, and
            // the refusal is the one that came from the provider.
            return $this->findByReference($reference) ?? throw $e;
        }
    }

    public function storno(StornoRequest $request): FiscalDocumentResult
    {
        return $this->send(self::ACTION_STORNO, FiscalDocumentKind::Storno, $this->stornoBody($request));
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
        return $this->orTheOneAlreadyThere(
            fn (): FiscalDocumentResult => $this->send(
                self::ACTION_INVOICE, FiscalDocumentKind::Correction, $this->correctionBody($request),
                $request->amounts->gross->currency,
            ),
            $request->documentReference,
        );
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
        return $this->lookup($this->queryBody(
            '<rendelesSzam>'.$this->escape($documentReference).'</rendelesSzam>'
        ));
    }

    public function findByExternalKey(string $externalKey): ?FiscalDocumentResult
    {
        // `szamlaKulsoAzon`, which the query schema names as its own element —
        // and which is the ONLY name a storno leaves behind, because
        // `xmlszamlast` has no `rendelesSzam` at all.
        return $this->lookup($this->queryBody(
            '<szamlaKulsoAzon>'.$this->escape($externalKey).'</szamlaKulsoAzon>'
        ));
    }

    /**
     * A connection check (Connect V7a): the lookup `findByExternalKey()` makes,
     * with the one difference a check needs — a refusal stays a refusal.
     *
     * The lookups read every refusal but "no such document" as an unclear
     * answer, because for them a wrong "no" is a second real invoice. A check
     * issues nothing, and what it must tell a merchant is exactly whether the
     * provider refused their key.
     *
     * @throws InvoicerRejected when the provider refused (other than "no such document")
     * @throws InvoicerUnavailable when there was no answer this adapter can read
     */
    public function checkByExternalKey(string $externalKey): void
    {
        try {
            $this->send(self::ACTION_QUERY, FiscalDocumentKind::Invoice, $this->queryBody(
                '<szamlaKulsoAzon>'.$this->escape($externalKey).'</szamlaKulsoAzon>'
            ));
        } catch (InvoicerRejected $e) {
            if ($e->errorCode === self::UNREADABLE) {
                throw InvoicerUnavailable::because('the answer is not one this adapter can read');
            }

            $notFound = array_diff(
                array_map('strval', (array) Config::get('ventpay.invoicing.szamlazz.not_found_codes', [])),
                [self::UNREADABLE],
            );

            if (! in_array($e->errorCode, $notFound, true)) {
                throw $e;
            }
        }
    }

    /**
     * The part the two lookups share, which is all of it but the field name.
     *
     * Kept as one method on purpose: the reading of a refusal — which codes
     * mean "no such document" and what every other code means — is the
     * dangerous half, and two copies of it would eventually disagree about the
     * one thing that must not be guessed.
     */
    private function lookup(string $body): ?FiscalDocumentResult
    {
        try {
            return $this->send(self::ACTION_QUERY, FiscalDocumentKind::Invoice, $body);
        } catch (InvoicerRejected $e) {
            $notFound = array_map(
                'strval',
                (array) Config::get('ventpay.invoicing.szamlazz.not_found_codes', [])
            );

            // `unknown` is OURS, not the provider's: `read()` makes it up when
            // it cannot find a code at all. Listed as a not-found code — which
            // is exactly the mistake somebody filling that list would make —
            // ANY unreadable answer would read as "the document does not
            // exist", and on the storno branch, after a person has established
            // an outcome, that is a second cancellation of a real numbered
            // invoice. So the list cannot name it, whatever it says.
            $notFound = array_diff($notFound, [self::UNREADABLE]);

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
        $result = $this->send(self::ACTION_PDF, FiscalDocumentKind::Invoice, $this->pdfBody($externalId));

        return $result->pdf ?? throw InvoicerUnavailable::because('the answer carried no document');
    }

    /**
     * @param  ?Currency  $currency  the currency of the amounts THIS request
     *                               carries, when it carries any — so a
     *                               reported total in the answer can be turned
     *                               into a `Money` here, in the one place that
     *                               knows the provider's decimal shape. Null
     *                               from a storno (no amounts to state) and
     *                               from every bare lookup (`findByReference`,
     *                               `findByExternalKey`, a PDF fetch): none of
     *                               those has a request to read a currency
     *                               off, and guessing one would be the fourth
     *                               prohibition through a different door. A
     *                               null in produces a null reported total,
     *                               which the health check reads as
     *                               "unreported", not a mismatch.
     */
    private function send(string $action, FiscalDocumentKind $kind, string $body, ?Currency $currency = null): FiscalDocumentResult
    {
        try {
            $response = $this->http
                ->attach($action, $body, 'request.xml')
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

        // THE HEADER FIRST. The provider states a refusal in `szlahu_error_code`
        // whatever the body turns out to be, and a body we cannot parse would
        // otherwise be read as an outage — that is, as something to retry. A
        // refusal is the one thing this adapter never retries, so reading one
        // as an outage inverts the distinction the whole class is built on.
        //
        // The provider's own message is deliberately not carried: it is
        // written for somebody looking at their own account and quotes the
        // request back — the buyer's name, their tax number — and this becomes
        // a log line and an `last_error_code` column.
        $errorCode = trim((string) $response->header('szlahu_error_code'));

        if ($errorCode !== '') {
            throw InvoicerRejected::withCode($errorCode);
        }

        return $this->read($kind, $response->body(), $currency);
    }

    private function read(FiscalDocumentKind $kind, string $body, ?Currency $currency = null): FiscalDocumentResult
    {
        $parsed = $this->parse($body);

        // A FOUND DOCUMENT ANSWERS WITH ITSELF. The query root returns the
        // invoice as a `<szamla>` document — `xmlszamlavalasz` comes back only
        // on an error, with `sikeres=false`. Reading every answer as the
        // latter meant the query-back could never say "found": it said "I
        // could not ask" about a document sitting right there, and the whole
        // protection against a second invoice after a timeout sat idle.
        if ($parsed->getName() === 'szamla') {
            $found = trim((string) ($parsed->alap->szamlaszam ?? ''));

            if ($found === '') {
                throw InvoicerUnavailable::because('the answer carried an invoice with no serial number');
            }

            // `osszegek/totalossz/netto` and `…/brutto` — read ALONGSIDE the
            // success answer's own total below, on the same UNVERIFIED
            // footing (see the class docblock; HUMAN-QUEUE #51 carries the
            // confirmation for both). Absent on a query-back the schema
            // itself does not document as required, which is exactly why a
            // missing total is read as "nothing to compare" rather than as a
            // parse failure.
            $totals = $this->reportedTotals($parsed->osszegek->totalossz->netto ?? null, $parsed->osszegek->totalossz->brutto ?? null, $currency);

            return new FiscalDocumentResult(
                externalId: $found,
                number: $found,
                kind: $kind,
                isFiscal: true,
                // No PDF on this root: it has one of its own, and inventing an
                // empty archive entry is worse than having none.
                pdf: null,
                // And no claim about the tax authority. This answer carries no
                // reporting status, and `not_reported` is a STATEMENT — on a
                // document found by a query-back it would say the invoice has
                // not been reported, which is the opposite of what is likely
                // true. "We did not learn it here" is the honest value.
                navStatus: 'unknown',
                // What the provider calls it — `SZ` an invoice, `SS` a
                // cancellation. Carried rather than interpreted: the caller
                // knows which question it asked, and this adapter would have
                // to guess at a mapping it has not confirmed.
                providerType: trim((string) ($parsed->alap->tipus ?? '')) ?: null,
                reportedNet: $totals['reportedNet'],
                reportedGross: $totals['reportedGross'],
                reportedUnreadable: $totals['reportedUnreadable'],
            );
        }

        if (trim((string) ($parsed->sikeres ?? '')) !== 'true') {
            $code = trim((string) ($parsed->hibakod ?? ''));

            // The provider's own message is deliberately dropped. It is written
            // for somebody looking at their own account and quotes the request
            // back — the buyer's name, their tax number — and this becomes a
            // log line and an error_code column.
            throw InvoicerRejected::withCode($code === '' ? self::UNREADABLE : $code);
        }

        $number = trim((string) ($parsed->szamlaszam ?? ''));

        if ($number === '') {
            // Success with no serial number is not success. ventPay does not
            // generate one (the sixth prohibition), so there is nothing to
            // store and nothing to invent — and a retry is the right answer,
            // because the provider may well have issued it.
            throw InvoicerUnavailable::because('the answer reported success without a serial number');
        }

        // `szamlanetto`/`szamlabrutto` — NOT verified against the live
        // provider (see the class docblock; HUMAN-QUEUE #51 carries the
        // confirmation). Absent answers null, never an exception: a total
        // this adapter never received is not a reason to fail an
        // otherwise-successful issuance — but one it DID receive and could
        // not read is `reportedUnreadable`, which is not the same fact.
        $totals = $this->reportedTotals($parsed->szamlanetto ?? null, $parsed->szamlabrutto ?? null, $currency);

        return new FiscalDocumentResult(
            externalId: $number,
            number: $number,
            kind: $kind,
            // Issued by a provider that reports to the tax authority, so this
            // one is real — unlike everything the null driver hands out.
            isFiscal: true,
            pdf: $this->pdf($parsed),
            navStatus: trim((string) ($parsed->navStatus ?? 'not_reported')) ?: 'not_reported',
            reportedNet: $totals['reportedNet'],
            reportedGross: $totals['reportedGross'],
            reportedUnreadable: $totals['reportedUnreadable'],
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
            // The tax reference FIRST: the note is cut to one line, and a
            // long configured remark must never cut the legally required
            // reference off the end.
            note: implode(' ', array_filter(
                [$request->taxReference, $request->remark],
                fn (?string $part): bool => $part !== null && trim($part) !== '',
            )),
            description: $request->lineDescription === null || trim($request->lineDescription) === ''
                ? $this->lineDescription()
                : $this->oneLine($request->lineDescription),
            negate: false,
            withoutHungarianVat: $request->outsideHungarianVat,
            role: $request->role,
            advanceNumber: $request->advanceNumber,
            numberPrefix: $request->numberPrefix,
            sendEmail: $request->sendEmail,
            paid: $request->paid,
            exchangeRate: $request->exchangeRate,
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
            // Negated once, here — except the one correction that adds (v1.38.1).
            negate: ! $request->increases,
            withoutHungarianVat: $request->outsideHungarianVat,
            corrects: $request->number,
            numberPrefix: $request->numberPrefix,
            exchangeRate: $request->exchangeRate,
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
        bool $withoutHungarianVat,
        ?string $corrects = null,
        InvoiceRole $role = InvoiceRole::Standard,
        ?string $advanceNumber = null,
        ?string $numberPrefix = null,
        bool $sendEmail = false,
        bool $paid = false,
        ?FiscalExchangeRate $exchangeRate = null,
    ): string {
        $key = $this->agentKey();
        $version = self::RESPONSE_VERSION;
        $electronic = self::ELECTRONIC;
        $currency = $this->escape($amounts->gross->currency->code);
        $language = $this->language($language);

        $net = $this->amount($negate ? $amounts->net->negate() : $amounts->net);
        $vat = $this->amount($negate ? $amounts->vat->negate() : $amounts->vat);
        $gross = $this->amount($negate ? $amounts->gross->negate() : $amounts->gross);

        // Optional elements, each in its own place in the sequence. Built as
        // strings rather than interpolated conditionals so the order stays
        // readable against the XSD.
        $noteLine = $note === null || trim($note) === ''
            ? ''
            : '    <megjegyzes>'.$this->escape($this->oneLine($note))."</megjegyzes>\n";

        $rateLines = $this->rateLines($amounts->gross->currency->code, $exchangeRate);

        // "The invoice does not contain Hungarian VAT; Online Számla
        // reporting is not required" — the schema's own words. Without it an
        // OSS document goes up to the tax authority as a Hungarian-VAT
        // invoice bearing a rate that is not a Hungarian one.
        $eusAfaLine = $withoutHungarianVat ? "    <eusAfa>true</eusAfa>\n" : '';

        $correctionLines = $corrects === null ? '' : sprintf(
            "    <helyesbitoszamla>true</helyesbitoszamla>\n    <helyesbitettSzamlaszam>%s</helyesbitettSzamlaszam>\n",
            $this->escape($corrects),
        );

        // The advance / final invoice flags, in the schema's order: after the
        // order number, before the correction's. A final invoice names the
        // advance it deducts by NUMBER — the order number is ours per document
        // (the provider's duplicate guard), so it cannot link the two.
        $roleLines = match ($role) {
            InvoiceRole::Advance => "    <elolegszamla>true</elolegszamla>\n",
            InvoiceRole::Final => "    <vegszamla>true</vegszamla>\n"
                .($advanceNumber === null || trim($advanceNumber) === ''
                    ? ''
                    : '    <elolegSzamlaszam>'.$this->escape($advanceNumber)."</elolegSzamlaszam>\n"),
            InvoiceRole::Standard => '',
        };

        $paidLine = $paid ? "    <fizetve>true</fizetve>\n" : '';

        // The buyer's address for the provider's own sending (the merchant's
        // choice; ventPay sends nothing itself) — only with both an address and
        // the wish, so a document never claims to send to nobody.
        $emailLines = $sendEmail && $buyer->email !== null && trim($buyer->email) !== ''
            ? '    <email>'.$this->escape($buyer->email)."</email>\n    <sendEmail>true</sendEmail>\n"
            : '';

        $taxNumberLine = $buyer->taxNumber === null || trim($buyer->taxNumber) === ''
            ? ''
            : '    <adoszam>'.$this->escape($buyer->taxNumber)."</adoszam>\n";

        // The community number in its own element, after the domestic one —
        // the schema's order (#119).
        $taxNumberLine .= $buyer->euVatNumber === null || trim($buyer->euVatNumber) === ''
            ? ''
            : '    <adoszamEU>'.$this->escape($buyer->euVatNumber)."</adoszamEU>\n";

        return <<<XML
            <?xml version="1.0" encoding="UTF-8"?>
            <xmlszamla xmlns="http://www.szamlazz.hu/xmlszamla">
              <beallitasok>
                <szamlaagentkulcs>{$key}</szamlaagentkulcs>
                <eszamla>{$electronic}</eszamla>
                <szamlaLetoltes>true</szamlaLetoltes>
                <valaszVerzio>{$version}</valaszVerzio>
                <szamlaKulsoAzon>{$this->escape($idempotencyKey)}</szamlaKulsoAzon>
              </beallitasok>
              <fejlec>
                <teljesitesDatum>{$this->escape($fulfilmentDate)}</teljesitesDatum>
                <fizetesiHataridoDatum>{$this->escape($dueDate)}</fizetesiHataridoDatum>
                <fizmod>{$this->escape($paymentMethod)}</fizmod>
                <penznem>{$currency}</penznem>
                <szamlaNyelve>{$this->escape($language)}</szamlaNyelve>
            {$noteLine}{$rateLines}    <rendelesSzam>{$this->escape($reference)}</rendelesSzam>
            {$roleLines}{$correctionLines}{$this->prefixLine($numberPrefix)}{$paidLine}{$eusAfaLine}  </fejlec>
              <elado></elado>
              <vevo>
                <nev>{$this->escape($buyer->name)}</nev>
                {$this->countryLine($buyer->country)}
                <irsz>{$this->escape($buyer->postalCode)}</irsz>
                <telepules>{$this->escape($buyer->city)}</telepules>
                <cim>{$this->escape($buyer->street)}</cim>
            {$emailLines}{$taxNumberLine}  </vevo>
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
     * invoice carries — and it is the storno's ONLY self-given name, so it is
     * the name the query-back has to search on. `findByExternalKey` is that
     * query; the ordinary `findByReference` would look for a `rendelesSzam`
     * this body cannot send, come back empty, and have "empty" read as "the
     * cancellation never happened". And `eszamla` and `szamlaLetoltes` are REQUIRED here — the previous
     * round removed them on the reasoning that a minimal body is safer, which
     * was sound reasoning about the wrong facts.
     *
     * THE REASON DOES TRAVEL, and the schema says so in its own words: the
     * comment beside `fejlec/megjegyzes` reads *"itt megadhatod szövegesen a
     * sztornózás okát"* — here you may state the reason for the cancellation.
     * The previous round left it out on the reasoning that nothing required
     * it, which was true and beside the point: a cancellation whose reason
     * exists only in our database is a document the customer cannot read.
     *
     * Collapsed to one line and trimmed like any other printed text, because
     * that is what it becomes.
     *
     * No `teljesitesDatum` and no `keltDatum`. The first the provider takes
     * from the invoice being cancelled, which is the right answer and one a
     * `StornoRequest` does not carry — stating it here would mean inventing
     * it. The second the provider refuses unless it is today, so sending it
     * buys a rejection on the one day a retry crosses midnight.
     */
    private function stornoBody(StornoRequest $request): string
    {
        $key = $this->agentKey();
        $version = self::RESPONSE_VERSION;
        $electronic = self::ELECTRONIC;
        $number = $this->escape($request->number);
        $reference = $this->escape($request->documentReference);

        $reasonLine = trim($request->reason) === ''
            ? ''
            : '    <megjegyzes>'.$this->escape($this->oneLine($request->reason))."</megjegyzes>\n";

        return <<<XML
            <?xml version="1.0" encoding="UTF-8"?>
            <xmlszamlast xmlns="http://www.szamlazz.hu/xmlszamlast">
              <beallitasok>
                <szamlaagentkulcs>{$key}</szamlaagentkulcs>
                <eszamla>{$electronic}</eszamla>
                <szamlaLetoltes>false</szamlaLetoltes>
                <valaszVerzio>{$version}</valaszVerzio>
                <szamlaKulsoAzon>{$reference}</szamlaKulsoAzon>
              </beallitasok>
              <fejlec>
                <szamlaszam>{$number}</szamlaszam>
            {$reasonLine}  </fejlec>
            </xmlszamlast>
            XML;
    }

    /**
     * The query-back, and the PDF fetch — two roots that look like the
     * others and are not.
     *
     * READ, not assumed, after the second reviewer validated the generated
     * bodies against the real schemas and these two failed. `xmlszamlaxml`
     * and `xmlszamlapdf` are FLAT: no `beallitasok`, no `fejlec`, the
     * elements sit directly under the root. The old shared body wrapped them
     * in both, so every lookup would have been rejected — and `findByReference`
     * is the one thing standing between a timeout and a second real invoice.
     * A rejection there is not a duplicate (it reads as "we could not find
     * out", which stops issuing), but it never resolves either.
     *
     * `xmlszamlapdf` additionally requires `valaszVerzio`, which we never
     * sent: the PDF fetch would have failed permanently, and the eight-year
     * retention obligation would have had no document behind it.
     *
     * AND THEY HAVE THEIR OWN NAMESPACES. Each root declares a different
     * `targetNamespace` with `elementFormDefault="qualified"`, so one shared
     * constant would not do — the namespace goes on each root by name.
     */
    /**
     * The one line every ventPay invoice carries.
     *
     * Configuration beside the language, because the two have to move
     * together: a switch that renders the document in English and leaves its
     * only line saying "Szolgáltatás" is half a switch.
     */
    private function lineDescription(): string
    {
        return (string) Config::get('ventpay.invoicing.szamlazz.line_description', 'Szolgáltatás');
    }

    /**
     * @param  'rendelesSzam'|'szamlaKulsoAzon'  $field  which of the document's
     *                                                   two names to search on
     *
     * The element name is a literal from that union and never a caller's
     * string: an element name cannot be escaped the way a value can, and the
     * one place a name could arrive from outside is the one place this body
     * would stop being XML.
     */
    /**
     * The document's language, checked against the schema's own value set.
     *
     * Refused here rather than sent: an enumerated element the provider does
     * not recognise comes back as a rejection, and this adapter never retries
     * one — so a mistyped `SZAMLAZZ_LANGUAGE` would silently stop invoicing
     * for the tenant until somebody read a schema error out of a failed row.
     * The same class of fault as a mistyped endpoint, and refused the same
     * way, in words that name the fix.
     */
    /**
     * The buyer's country, as an ISO alpha-2 code — provisionally.
     *
     * The schema takes free text here and marks it optional; the published
     * documentation gives no example. So whether `orszag` wants "HU" or
     * "Hungary" is genuinely not settled by anything we can read, and
     * HUMAN-QUEUE #3 carries it to whoever runs the sandbox.
     *
     * Sending the code rather than omitting the element, and rather than
     * guessing a name: the tax facts do not ride on this field — `afakulcs`
     * states the rate and `eusAfa` states that the document carries no
     * Hungarian VAT — so the worst case is a printed line reading "HU" where
     * a reader expects "Magyarország". An omitted country on a cross-border
     * invoice is a worse document than an ugly one.
     */
    private function countryLine(string $country): string
    {
        return '<orszag>'.$this->escape($country).'</orszag>';
    }

    /**
     * The bank and the rate, which the schema takes between the note and the
     * order number (M6.16).
     *
     * Refused without a rate. Left out, the provider accepts the invoice and
     * the forint VAT on it is missing; named as 'MNB' with no figure, the
     * provider picks TODAY's rate, which is neither the supply's nor the one
     * in the books. `RequestNotBuildable`: nothing was sent, and the document
     * waits for the quotation, within the ordinary
     * retries (about two hours), and is then abandoned for a person to reopen.
     */
    private function rateLines(string $currency, ?FiscalExchangeRate $rate): string
    {
        if ($currency === 'HUF') {
            return '';
        }

        if ($rate === null) {
            throw RequestNotBuildable::because(
                "A fiscal document in {$currency} needs the exchange rate its VAT is stated in forint at, and there is no usable quotation."
            );
        }

        return '    <arfolyamBank>'.$this->escape(FiscalExchangeRate::BANK)."</arfolyamBank>\n"
            .'    <arfolyam>'.$this->escape($rate->perUnit)."</arfolyam>\n";
    }

    private function language(string $language): string
    {
        if (! in_array($language, self::LANGUAGES, true)) {
            // `RequestNotBuildable` and not the endpoint guard's
            // `InvalidArgumentException`, because the two faults are read by
            // different machinery. A request that cannot be built has a path
            // through the issuance that writes an attempt, puts a code on the
            // row and abandons loudly at the ceiling; anything else lands in
            // the catch-all, which releases the lease and rethrows — leaving
            // a row `pending` with no attempt, no code and no ceiling, its
            // count climbing past the maximum while the only trace is a
            // `failed_jobs` row. A configuration mistake deserves to be as
            // readable as a refusal.
            throw RequestNotBuildable::because(sprintf(
                "'%s' is not a document language this provider accepts; it takes one of: %s.",
                $language,
                implode(', ', self::LANGUAGES),
            ));
        }

        return $language;
    }

    /**
     * @param  string  $search  the ONE already-escaped element naming what is
     *                          looked for, written as a literal by the two
     *                          callers above and by nothing else
     *
     * The element arrives whole rather than being assembled from a name here:
     * a tag name cannot be escaped the way a value can, so the only safe shape
     * is one where no caller ever supplies one.
     */
    private function queryBody(string $search): string
    {
        $key = $this->agentKey();

        return <<<XML
            <?xml version="1.0" encoding="UTF-8"?>
            <xmlszamlaxml xmlns="http://www.szamlazz.hu/xmlszamlaxml">
              <szamlaagentkulcs>{$key}</szamlaagentkulcs>
              {$search}
            </xmlszamlaxml>
            XML;
    }

    private function pdfBody(string $externalId): string
    {
        $key = $this->agentKey();
        $version = self::RESPONSE_VERSION;
        $escaped = $this->escape($externalId);

        return <<<XML
            <?xml version="1.0" encoding="UTF-8"?>
            <xmlszamlapdf xmlns="http://www.szamlazz.hu/xmlszamlapdf">
              <szamlaagentkulcs>{$key}</szamlaagentkulcs>
              <szamlaszam>{$escaped}</szamlaszam>
              <valaszVerzio>{$version}</valaszVerzio>
            </xmlszamlapdf>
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
     * Both reported totals off one answer, and whether either was present but
     * unreadable — the shape `read()`'s two roots hand straight to
     * `FiscalDocumentResult` by named-argument spread, so the two call sites
     * cannot drift into reading one root's totals differently from the
     * other's.
     *
     * @param  ?SimpleXMLElement  $netNode  the net element itself, or null
     *                                      when the answer did not carry one
     * @param  ?SimpleXMLElement  $grossNode  the gross element itself, or null
     * @return array{reportedNet: ?Money, reportedGross: ?Money, reportedUnreadable: bool}
     */
    private function reportedTotals(?SimpleXMLElement $netNode, ?SimpleXMLElement $grossNode, ?Currency $currency): array
    {
        [$net, $netUnreadable] = $this->reportedTotal($netNode, $currency);
        [$gross, $grossUnreadable] = $this->reportedTotal($grossNode, $currency);

        return [
            'reportedNet' => $net,
            'reportedGross' => $gross,
            // EITHER is enough: a caller reading this result has no way to
            // ask "which one", and a total we could not read is exactly as
            // much a reason to alarm as one we read and it disagreed.
            'reportedUnreadable' => $netUnreadable || $grossUnreadable,
        ];
    }

    /**
     * One reported total, read off a SimpleXML node that may not exist.
     *
     * @param  ?SimpleXMLElement  $node  the element itself, or null when the
     *                                   answer did not carry one — an absent
     *                                   optional element, from SimpleXML's own
     *                                   `??`
     * @return array{0: ?Money, 1: bool} the parsed total, and whether an
     *                                   element that WAS present could not be
     *                                   read — two different facts, and never
     *                                   collapsed into one
     */
    private function reportedTotal(?SimpleXMLElement $node, ?Currency $currency): array
    {
        $raw = trim((string) $node);

        if ($raw === '') {
            // Absent. Nothing was reported, which is not the same claim as
            // "something was reported and disagreed" — the health check
            // reads this as "nothing to compare".
            return [null, false];
        }

        if ($currency === null) {
            // Not knowable HERE (a bare lookup carries no request of its own
            // to read a currency off) — a limitation of this call, not a
            // fault in the element itself, so this is not "unreadable".
            return [null, false];
        }

        $money = $this->parseReportedTotal($raw, $currency);

        return [$money, $money === null];
    }

    /**
     * The inverse of `amount()`: a decimal string the provider reported, back
     * into minor units — and never a rounding, in either direction.
     *
     * String arithmetic only, mirroring `amount()` the other way — turning
     * this into a float to split it would be the first prohibition arriving
     * through the same back door a second time. Null answers "unreadable":
     * a comma decimal point, a thousands separator, a leading `+`, exponent
     * notation, digits the currency's minor unit cannot hold, or an amount
     * outside PHP's own integer range. Every one of those is a total the
     * provider DID send, in a shape this adapter cannot trust itself to
     * divide correctly — which `reportedTotal()` above turns into
     * `reportedUnreadable`, never a silent null standing for "nothing was
     * reported".
     */
    private function parseReportedTotal(string $raw, Currency $currency): ?Money
    {
        // No `+`, no thousands separator, no exponent, no comma decimal
        // point: exactly one optional leading `-`, digits, and an optional
        // `.` with more digits. Anything else is a shape this adapter was
        // never taught, and guessing at it is how a hundred-times error gets
        // in — the same class of mistake `amount()` exists to keep out
        // going the other way.
        if (preg_match('/^-?\d+(?:\.\d+)?$/', $raw) !== 1) {
            return null;
        }

        $negative = str_starts_with($raw, '-');
        [$whole, $fraction] = array_pad(explode('.', ltrim($raw, '-'), 2), 2, '');

        // TRAILING ZEROS beyond the exponent are EXACT, not a rounding:
        // "127.500" EUR is 127.50 with a redundant zero, and "12700.00" HUF is
        // 12700 — some clients pad every amount to two decimals whether or
        // not the currency has any. `rtrim` only ever removes zeros, so this
        // can never change the value; it only accepts a shape `amount()`
        // itself never emits but a genuine total legitimately can carry.
        $fraction = rtrim($fraction, '0');

        if (strlen($fraction) > $currency->exponent) {
            // What is left AFTER trimming trailing zeros is real precision
            // the currency's minor unit cannot hold — a HUF total of
            // "127.005", say, or a non-zero digit past EUR's two. Rounding
            // here would be a SECOND rounding on a figure that already had
            // its one; refusing to guess is the safer failure.
            return null;
        }

        $fraction = str_pad($fraction, $currency->exponent, '0', STR_PAD_RIGHT);
        $unsignedMinor = bcadd(bcmul($whole, (string) $currency->minorUnits(), 0), $fraction === '' ? '0' : $fraction, 0);
        $signedMinor = $negative ? bcmul($unsignedMinor, '-1', 0) : $unsignedMinor;

        // BOUNDS BEFORE THE CAST. `(int)` on a numeric string outside PHP's
        // integer range does not throw and does not become a float — it
        // silently SATURATES to PHP_INT_MAX or PHP_INT_MIN, which is a real,
        // wrong number sitting on the row looking exactly like a genuine
        // total. An amount this large is exactly as unreadable as a
        // malformed one, and a saturated number is a worse failure than
        // either: it looks like an answer.
        if (bccomp($signedMinor, (string) PHP_INT_MAX) === 1 || bccomp($signedMinor, (string) PHP_INT_MIN) === -1) {
            return null;
        }

        return Money::of((int) $signedMinor, $currency);
    }

    /**
     * Everything interpolated into the body goes through here.
     *
     * A buyer's name is free text somebody typed, and an ampersand in it would
     * otherwise make the document unparseable at the provider — reported back
     * as a refusal that looks like our fault and is.
     */
    /**
     * The five markup characters — and the ones XML has no escape for at all.
     *
     * `htmlspecialchars` leaves C0 control characters exactly as they are, and
     * XML 1.0 forbids them outright: there is no entity that encodes 0x0B, so
     * the only thing to do with one is drop it. The buyer's name, city and
     * street do not pass through `oneLine()`, so a stray control character —
     * a paste from a spreadsheet, an import from an older system — reached the
     * body untouched and made the whole request unparseable. Refused by the
     * provider, never retried: that customer simply could not be invoiced, and
     * the error code would have pointed at them rather than at us.
     *
     * Tab, newline and carriage return are legal and kept; everything else
     * below 0x20, plus 0x7F, goes. Silently, because there is no meaning being
     * lost — the character was never displayable.
     */
    private function escape(string $value): string
    {
        // BYTE-WISE, no `/u`. On invalid UTF-8 a `/u` pattern returns null,
        // the cast turns that into an empty string, and a customer whose name
        // came out of a latin-1 import would appear on a numbered invoice as
        // nothing at all — worse than a refusal, because it succeeds. The
        // characters being removed are all single bytes below 0x80, so a byte
        // pass cannot touch a multi-byte sequence.
        $stripped = (string) preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/', '', $value);

        // ENT_SUBSTITUTE for the same reason: without it `htmlspecialchars`
        // answers invalid UTF-8 with an empty string. With it, the bad byte
        // becomes U+FFFD — visibly wrong on the document, which is what a
        // person can act on, instead of invisibly absent.
        return htmlspecialchars($stripped, ENT_XML1 | ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    }

    private function agentKey(): string
    {
        // The bound world's account (ADR 0004 §9): the test world issues on
        // the Számlázz.hu TEST account with its own key and never reaches the
        // live one — a test document there would be a real invoice. Nothing
        // bound is refused, not read as live (review).
        if (! $this->tenants->has()) {
            throw InvoicerUnavailable::because('no world is bound, so no agent key can be chosen');
        }

        // A merchant's own account (V7a): its key, whichever world is bound —
        // the caller decided the world may reach the provider.
        if ($this->merchantAgentKey !== null) {
            if (trim($this->merchantAgentKey) === '') {
                throw InvoicerUnavailable::because('the merchant agent key is empty');
            }

            return $this->escape(trim($this->merchantAgentKey));
        }

        $test = $this->inTestWorld();

        // ADR 0014 6.: the active account's stored key wins; the environment key is for an account that never
        // stored one; a stored key that will not open stops the issue — never a fall-back to the environment.
        try {
            $stored = $this->credentials->stored();
        } catch (CredentialUnavailable) {
            throw InvoicerUnavailable::because('the stored agent key of the active account cannot be used');
        }

        if ($stored !== null) {
            return $this->escape(trim($stored->reveal()));
        }

        $key = (string) Config::get($test ? 'ventpay.invoicing.szamlazz.test_agent_key' : 'ventpay.invoicing.szamlazz.agent_key');

        if (trim($key) === '') {
            // Refused here rather than sent empty: the provider would answer
            // with a refusal, which is never retried, and a missing credential
            // is an outage of ours rather than a bad request.
            throw InvoicerUnavailable::because($test ? 'no test-account agent key is configured' : 'no agent key is configured');
        }

        return $this->escape($key);
    }

    private function inTestWorld(): bool
    {
        return $this->tenants->has() && ! $this->tenants->mode()->isLive();
    }

    /**
     * The number series the document takes.
     *
     * The test account's own (ADR 0004, open question 3): a test document never
     * takes a number that reads like a real one. Outside the test world, a
     * merchant's own prefix when it has one (Connect V7b) — a platform document
     * has none, and its body is unchanged.
     */
    private function prefixLine(?string $merchantPrefix = null): string
    {
        if ($this->inTestWorld()) {
            $prefix = trim((string) Config::get('ventpay.invoicing.szamlazz.test_invoice_prefix', 'TEST'));
        } else {
            $prefix = trim((string) $merchantPrefix);
        }

        return $prefix === '' ? '' : '    <szamlaszamElotag>'.$this->escape($prefix)."</szamlaszamElotag>\n";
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
