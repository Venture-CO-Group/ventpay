<?php

declare(strict_types=1);

namespace App\Modules\Invoicing\Infrastructure;

use App\Modules\Billing\Domain\Contracts\BillingDocumentBrowse;
use App\Modules\Billing\Domain\Contracts\BillingDocuments;
use App\Modules\Invoicing\Domain\Contracts\CustomerInvoices;
use App\Modules\Invoicing\Domain\Contracts\DocumentArchive;
use App\Modules\Invoicing\Domain\InvoicePdfNotReady;
use App\Modules\Invoicing\Domain\Invoicing\CustomerInvoice;
use App\Modules\Invoicing\Domain\Invoicing\CustomerInvoicePage;
use App\Modules\Invoicing\Domain\Invoicing\FiscalDocumentKind;
use App\Modules\Invoicing\Domain\Invoicing\PdfResult;
use App\Modules\Platform\Domain\Contracts\Currencies;
use App\Modules\Platform\Domain\Money\Money;
use App\Modules\Platform\Domain\Paging\KeysetCursor;
use Illuminate\Database\DatabaseManager;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use InvalidArgumentException;
use RuntimeException;

/**
 * The customer's issued documents (Vemoa M3.4, 2026-10-23).
 *
 * Which billing documents are the customer's is Billing's answer, asked
 * through its contract — not a join onto its table (the boundary rule the
 * issuance path learned the hard way, `DatabaseFiscalIssuance::request()`).
 * Row level security scopes both to the bound tenant and world.
 */
final readonly class DatabaseCustomerInvoices implements CustomerInvoices
{
    public function __construct(
        private DatabaseManager $database,
        private BillingDocumentBrowse $billingBrowse,
        private BillingDocuments $billingDocuments,
        private Currencies $currencies,
        private DocumentArchive $archive,
    ) {}

    public function page(string $customerId, ?string $cursor, int $limit): CustomerInvoicePage
    {
        if ($limit < 1 || $limit > 200) {
            throw new InvalidArgumentException('A page limit must be between 1 and 200.');
        }

        $after = null;

        if ($cursor !== null && $cursor !== '') {
            $after = KeysetCursor::decode($cursor);

            // Refused, not restarted: a list that quietly answered page one
            // to a bad cursor would let a consumer believe it had seen
            // everything.
            if ($after === null) {
                throw new InvalidArgumentException('The cursor is not usable.');
            }
        }

        $documentIds = $this->billingBrowse->documentIdsFor($customerId);

        if ($documentIds === []) {
            return new CustomerInvoicePage([], null, $limit);
        }

        $query = $this->issued()
            ->whereIn('billing_document_id', $documentIds)
            ->orderByDesc('issued_at')
            ->orderByDesc('id')
            ->limit($limit + 1);

        if ($after !== null) {
            $query->whereRaw('(issued_at, id) < (?, ?)', $after->boundary());
        }

        $rows = $query->get()->all();
        $hasMore = count($rows) > $limit;
        $rows = array_slice($rows, 0, $limit);
        $last = $rows === [] ? null : $rows[count($rows) - 1];

        return new CustomerInvoicePage(
            invoices: array_map(fn (object $row): CustomerInvoice => $this->toInvoice($row, $customerId), $rows),
            nextCursor: $hasMore && $last !== null
                ? KeysetCursor::at(Carbon::parse((string) $last->issued_at), (string) $last->id)->encode()
                : null,
            limit: $limit,
        );
    }

    public function find(string $fiscalDocumentId): ?CustomerInvoice
    {
        if (! Str::isUuid($fiscalDocumentId)) {
            return null;
        }

        $row = $this->issued()->where('id', $fiscalDocumentId)->first();

        if ($row === null) {
            return null;
        }

        return $this->toInvoice($row, $this->billingDocuments->find((string) $row->billing_document_id)->customerId);
    }

    public function invoiceOf(string $billingDocumentId): ?CustomerInvoice
    {
        if (! Str::isUuid($billingDocumentId)) {
            return null;
        }

        $row = $this->issued()
            ->where('billing_document_id', $billingDocumentId)
            ->where('kind', FiscalDocumentKind::Invoice->value)
            ->orderByDesc('issued_at')
            ->orderByDesc('id')
            ->first();

        if ($row === null) {
            return null;
        }

        return $this->toInvoice($row, $this->billingDocuments->find($billingDocumentId)->customerId);
    }

    public function pdf(string $fiscalDocumentId): PdfResult
    {
        $reference = $this->issued()->where('id', $fiscalDocumentId)->first()?->pdf_reference;

        if (! is_string($reference) || $reference === '') {
            throw InvoicePdfNotReady::create();
        }

        try {
            return $this->archive->retrieve($reference);
        } catch (InvalidArgumentException|RuntimeException $e) {
            // A reference that no longer reads back — a file gone missing,
            // a refused path — is ours to look into, not the caller's: logged
            // with the document's id, never the path's contents; answered as
            // "not ready", which a consumer retries rather than shows.
            Log::warning('An archived invoice PDF could not be read back.', [
                'fiscal_document_id' => $fiscalDocumentId,
                'exception' => $e::class,
            ]);

            throw InvoicePdfNotReady::create();
        }
    }

    /**
     * Issued documents only: a pending or failed attempt has no number and is
     * not a document yet (the schema's own `issued_has_number` check).
     */
    private function issued(): Builder
    {
        return $this->database->connection()->table('fiscal_documents')
            ->where('state', 'issued')
            ->select([
                'id', 'billing_document_id', 'kind', 'number', 'is_fiscal', 'issued_at',
                'expected_gross_minor', 'amount_currency', 'pdf_reference', 'issuer_name', 'due_on',
            ]);
    }

    private function toInvoice(object $row, string $customerId): CustomerInvoice
    {
        $kind = FiscalDocumentKind::from((string) $row->kind);

        return new CustomerInvoice(
            id: (string) $row->id,
            billingDocumentId: (string) $row->billing_document_id,
            customerId: $customerId,
            kind: $kind,
            number: (string) $row->number,
            isFiscal: (bool) $row->is_fiscal,
            total: $this->total($row, $kind),
            issuedAt: Carbon::parse((string) $row->issued_at),
            pdfAvailable: is_string($row->pdf_reference) && $row->pdf_reference !== '',
            issuerName: is_string($row->issuer_name) && $row->issuer_name !== '' ? $row->issuer_name : null,
            dueOn: is_string($row->due_on) ? Carbon::parse($row->due_on)->startOfDay() : null,
        );
    }

    /**
     * What the document says it is for: the gross recorded when its request
     * was built (HUMAN-QUEUE #62 (c)) — the frozen billing document's total
     * for a row from before that column existed, the same fallback
     * `invoice.issued` uses. A storno carries no amount: it says the supply
     * never happened, not that it happened for a different figure.
     */
    private function total(object $row, FiscalDocumentKind $kind): ?Money
    {
        if ($row->expected_gross_minor !== null && is_string($row->amount_currency)) {
            return Money::of((int) $row->expected_gross_minor, $this->currencies->get($row->amount_currency));
        }

        if ($kind === FiscalDocumentKind::Storno) {
            return null;
        }

        return $this->billingDocuments->find((string) $row->billing_document_id)->total;
    }
}
