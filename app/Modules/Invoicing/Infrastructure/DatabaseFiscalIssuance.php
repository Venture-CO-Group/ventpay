<?php

declare(strict_types=1);

namespace App\Modules\Invoicing\Infrastructure;

use App\Modules\Billing\Domain\Contracts\BillingDocuments;
use App\Modules\Customers\Domain\Contracts\Customers;
use App\Modules\Invoicing\Domain\Contracts\DocumentArchive;
use App\Modules\Invoicing\Domain\Contracts\FiscalIssuance;
use App\Modules\Invoicing\Domain\Contracts\Invoicer;
use App\Modules\Invoicing\Domain\InvoicerRejected;
use App\Modules\Invoicing\Domain\InvoicerUnavailable;
use App\Modules\Invoicing\Domain\Invoicing\FiscalDocumentResult;
use App\Modules\Invoicing\Domain\Invoicing\IssueInvoiceRequest;
use App\Modules\Platform\Domain\Contracts\AuditLog;
use App\Modules\Platform\Domain\Contracts\CurrentActor;
use App\Modules\Platform\Domain\Contracts\TenantContext;
use Illuminate\Database\DatabaseManager;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\Date;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use InvalidArgumentException;
use RuntimeException;
use Throwable;

/**
 * Asking the provider, and writing down both the question and the answer
 * (specifikáció 13.2).
 *
 * The shape follows from the rule that fiscal issuance must never block
 * payment. Nothing here touches the billing document: a refusal leaves a failed
 * fiscal row and an invoice that is still perfectly payable, and an outage
 * leaves a pending one that the retry picks up. The two lifecycles meet only
 * through the foreign key.
 *
 * Three outcomes, three different next moves, and keeping them apart is most of
 * this class:
 *
 * Issued — the number and the external id are written, and they cannot be
 * absent: the schema refuses an `issued` row without them, because such a row
 * would assert an invoice exists when none does.
 *
 * Unavailable — the document stays `pending` with the SAME idempotency key, so
 * the retry asks the same question. The provider may well have issued it while
 * the connection died; the key is what stops that becoming a second invoice.
 *
 * Rejected — `failed`, and never retried. The provider understood and refused;
 * the same request gets the same answer, and a loop around it is a document
 * that stays unissued while nobody is told. It needs a person, and the error
 * code is what they start from.
 */
final readonly class DatabaseFiscalIssuance implements FiscalIssuance
{
    public function __construct(
        private DatabaseManager $database,
        private Invoicer $invoicer,
        private DocumentArchive $archive,
        private BillingDocuments $documentsRead,
        private Customers $customers,
        private TenantContext $tenants,
        private AuditLog $audit,
        private CurrentActor $actors,
    ) {}

    public function issueFor(string $billingDocumentId): string
    {
        $existing = $this->documents()
            ->where('billing_document_id', $billingDocumentId)
            ->where('kind', 'invoice')
            ->first();

        if ($existing !== null && (string) $existing->state !== 'pending') {
            // Issued, failed or abandoned: all three are answers, and none of
            // them is a reason to ask again. A failed one needs a person, not
            // another identical request.
            if ((string) $existing->state === 'issued' && $existing->pdf_reference === null) {
                // Except the file. An issued document whose PDF never arrived
                // is the one case worth another try, and it costs a download
                // rather than a second invoice.
                $this->archivePdf((string) $existing->id, (string) $existing->external_id);
            }

            return (string) $existing->id;
        }

        $document = $existing ?? $this->open($billingDocumentId);
        $id = (string) $document->id;

        $request = $this->request($billingDocumentId, (string) $document->idempotency_key);
        $digest = $this->digest($request);
        $attempt = (int) $document->attempts + 1;

        try {
            $result = $this->invoicer->issue($request);
        } catch (InvoicerUnavailable $e) {
            $this->recordAttempt($id, $attempt, $digest, 'unknown', null, $e->getMessage());

            $exhausted = $attempt >= (int) Config::get('ventpay.invoicing.max_attempts', 8);

            $this->documents()->where('id', $id)->update([
                // Pending while there are attempts left — the same key goes out
                // next time, which is what makes asking again safe. Past the
                // threshold it is abandoned rather than left pending for ever:
                // a week-old pending row looks exactly like a minute-old one,
                // and a supply with no document that nobody is told about is
                // the worst of the available failures.
                'state' => $exhausted ? 'abandoned' : 'pending',
                'attempts' => $attempt,
                'updated_at' => Date::now(),
            ]);

            if ($exhausted) {
                Log::error('A fiscal document was abandoned after repeated failures.', [
                    'fiscal_document_id' => $id,
                    'billing_document_id' => $billingDocumentId,
                    'attempts' => $attempt,
                ]);
            }

            return $id;
        } catch (InvoicerRejected $e) {
            $this->recordAttempt($id, $attempt, $digest, 'failed', $e->errorCode, $e->getMessage());
            $this->documents()->where('id', $id)->update([
                'state' => 'failed',
                'last_error_code' => $e->errorCode,
                'attempts' => $attempt,
                'updated_at' => Date::now(),
            ]);

            return $id;
        }

        $this->recordIssued($id, $attempt, $digest, $result);

        // After the document is recorded, and unable to unmake it. See
        // archivePdf(): by this point the invoice exists at the provider and
        // has a serial number, and nothing about a file download may put that
        // in doubt.
        $this->archivePdf($id, $result->externalId);

        return $id;
    }

    private function open(string $billingDocumentId): object
    {
        $account = $this->database->connection()
            ->table('invoicer_accounts')
            ->where('active', true)
            ->first();

        if ($account === null) {
            // Not a silent skip. Without an account there is no provider and no
            // serial number range, and a supply that quietly goes uninvoiced is
            // worse than one that stops and says so.
            throw new RuntimeException(
                'No active invoicer account is configured for this tenant; nothing can be issued.'
            );
        }

        $id = (string) Str::uuid();
        $now = Date::now();

        $this->documents()->insert([
            'id' => $id,
            'tenant_id' => $this->tenants->id(),
            'billing_document_id' => $billingDocumentId,
            'invoicer_account_id' => (string) $account->id,
            'kind' => 'invoice',
            'state' => 'pending',
            // Derived from the document, never random: a repeated job has to
            // send the same key, or the provider issues a second real invoice.
            'idempotency_key' => 'fiscal:invoice:'.$billingDocumentId,
            'attempts' => 0,
            'created_at' => $now,
            'updated_at' => $now,
        ]);

        return (object) $this->documents()->where('id', $id)->first();
    }

    private function request(string $billingDocumentId, string $idempotencyKey): IssueInvoiceRequest
    {
        // Through the other modules' contracts, not their tables. The contract
        // test caught this reading `billing_documents` and `customers`
        // directly — which works, and is exactly the boundary crossing the
        // third rule of CLAUDE.md forbids: the day Billing changes a column,
        // Invoicing breaks with no import anybody could have grepped for.
        $document = $this->documentsRead->find($billingDocumentId);
        $customer = $this->customers->find($document->customerId);

        if (trim($customer->name) === '') {
            // Refused here rather than sent empty. An invoice with no buyer is
            // rejected by the provider, and a rejection is never retried — so
            // the document would sit failed with an error code pointing at
            // them instead of at us.
            throw new RuntimeException(
                "The customer on billing document {$billingDocumentId} has no name; an invoice needs a buyer."
            );
        }

        return new IssueInvoiceRequest(
            documentReference: $billingDocumentId,
            buyerName: $customer->name,
            total: $document->total,
            // The period's end is the supply, not today: a document finalised
            // in August for a July period was supplied in July, and the
            // fulfilment date is a tax statement.
            fulfilmentDate: $document->periodEnd->toDateString(),
            idempotencyKey: $idempotencyKey,
        );
    }

    private function recordIssued(string $id, int $attempt, string $digest, FiscalDocumentResult $result): void
    {
        $now = Date::now();

        $this->database->connection()->transaction(function () use ($id, $attempt, $digest, $result, $now): void {
            $this->recordAttempt($id, $attempt, $digest, 'issued', null, null);

            $this->documents()->where('id', $id)->update([
                'state' => 'issued',
                'external_id' => $result->externalId,
                'number' => $result->number,
                'nav_status' => $result->navStatus,
                'issued_at' => $now,
                'attempts' => $attempt,
                'last_error_code' => null,
                'updated_at' => $now,
            ]);

            $this->audit->record(
                action: 'fiscal_document.issued',
                resourceType: 'fiscal_document',
                resourceId: $id,
                actor: $this->actors->actor(),
                changes: [
                    'number' => $result->number,
                    'nav_status' => $result->navStatus,
                    'attempts' => $attempt,
                ],
            );
        });
    }

    /**
     * Fetching the PDF and putting it away (specifikáció 13.4).
     *
     * Nothing here may fail the issuance. The number exists at the provider
     * and is reported to the tax authority; a document that fell back to
     * `pending` because a download timed out would be asked for again, and the
     * idempotency key is what stops that becoming a second invoice — not
     * something to lean on when the answer is simply "the file can wait".
     *
     * So a failure leaves `pdf_reference` null and says so. The next call
     * picks it up, and until then the row itself shows which documents are
     * issued without a file.
     */
    private function archivePdf(string $id, string $externalId): void
    {
        try {
            $reference = $this->archive->store($id, $this->invoicer->fetchPdf($externalId));
        } catch (InvoicerUnavailable|InvoicerRejected|InvalidArgumentException $e) {
            // The provider could not give us the file, or gave us something
            // that is not one. Both are ordinary, and both are recoverable.
            Log::warning('The invoice PDF could not be archived; the document is issued regardless.', [
                'fiscal_document_id' => $id,
                'reason' => $e->getMessage(),
            ]);

            return;
        } catch (Throwable $e) {
            // Neither the provider nor the content: a misconfiguration, most
            // likely VENTVAULT_ENABLED with no vault behind it. Louder,
            // because nobody's next retry fixes it.
            Log::error('The invoice PDF could not be archived for a reason that is not the provider.', [
                'fiscal_document_id' => $id,
                'reason' => $e->getMessage(),
            ]);

            return;
        }

        $this->documents()->where('id', $id)->update([
            'pdf_reference' => $reference,
            'updated_at' => Date::now(),
        ]);
    }

    private function recordAttempt(
        string $id,
        int $attempt,
        string $digest,
        string $outcome,
        ?string $errorCode,
        ?string $message,
    ): void {
        $now = Date::now();

        $this->database->connection()->table('fiscal_document_attempts')->insert([
            'id' => (string) Str::uuid(),
            'tenant_id' => $this->tenants->id(),
            'fiscal_document_id' => $id,
            'attempt' => $attempt,
            'payload_digest' => $digest,
            'outcome' => $outcome,
            'error_code' => $errorCode,
            // Truncated, and it is the adapter's already-redacted message —
            // never the provider's response body, which quotes the invoice back.
            'error_message' => $message === null ? null : Str::limit($message, 190, ''),
            'attempted_at' => $now,
            'created_at' => $now,
            'updated_at' => $now,
        ]);
    }

    /**
     * What was sent, as a hash.
     *
     * The dispute question is whether the same thing was asked again, which a
     * digest answers — and it does not keep a buyer's name and address for the
     * eight years the document is kept.
     */
    private function digest(IssueInvoiceRequest $request): string
    {
        return hash('sha256', implode('|', [
            $request->documentReference,
            $request->buyerName,
            (string) $request->total->amountMinor,
            $request->total->currency->code,
            $request->fulfilmentDate,
            $request->idempotencyKey,
        ]));
    }

    private function documents(): Builder
    {
        return $this->database->connection()->table('fiscal_documents');
    }
}
