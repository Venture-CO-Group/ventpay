<?php

declare(strict_types=1);

namespace App\Modules\Billing\Infrastructure;

use App\Modules\Billing\Domain\Contracts\BillingDocumentBrowse;
use App\Modules\Billing\Domain\Documents\DocumentBalance;
use App\Modules\Billing\Domain\Documents\DocumentLine;
use App\Modules\Billing\Domain\Documents\DocumentPage;
use App\Modules\Billing\Domain\Documents\DocumentRef;
use App\Modules\Billing\Domain\Documents\DocumentStatus;
use App\Modules\Billing\Domain\Documents\LineKind;
use App\Modules\Platform\Domain\Contracts\Currencies;
use App\Modules\Platform\Domain\Listing\ListFilter;
use App\Modules\Platform\Domain\Money\Money;
use App\Modules\Platform\Domain\Paging\KeysetCursor;
use Illuminate\Database\DatabaseManager;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;

/**
 * Billing documents for the admin screens, on the application connection.
 *
 * No tenant predicate, as in every browse: row level security scopes these
 * tables, and a test asserts that an unbound connection sees nothing.
 */
final readonly class DatabaseBillingDocumentBrowse implements BillingDocumentBrowse
{
    public function __construct(
        private DatabaseManager $database,
        private DocumentRows $rows,
        private Currencies $currencies,
    ) {}

    public function page(?string $cursor = null, int $limit = 25, ?DocumentStatus $status = null, ListFilter $filter = new ListFilter): DocumentPage
    {
        $limit = max(1, min($limit, 100));

        $query = $this->database->connection()->table('billing_documents')
            ->orderBy('created_at')
            ->orderBy('id')
            ->limit($limit + 1);

        if ($status !== null) {
            $query->where('status', $status->value);
        }

        // UI v2 U5: the filter bar's narrowing, every part a bound parameter.
        if (($from = $filter->fromBoundary()) !== null) {
            $query->where('created_at', '>=', $from);
        }

        if (($to = $filter->toExclusiveBoundary()) !== null) {
            $query->where('created_at', '<', $to);
        }

        if ($filter->currency !== null) {
            $query->where('currency', $filter->currency);
        }

        $after = KeysetCursor::decode($cursor);

        if ($after !== null) {
            $query->whereRaw('(created_at, id) > (?, ?)', $after->boundary());
        }

        $rows = $query->get()->all();
        $hasMore = count($rows) > $limit;
        $rows = array_slice($rows, 0, $limit);
        $last = $rows === [] ? null : $rows[count($rows) - 1];

        return new DocumentPage(
            documents: array_map(fn (object $row): DocumentRef => $this->rows->toRef($row), $rows),
            nextCursor: $hasMore && $last !== null
                ? KeysetCursor::at(Carbon::parse((string) $last->created_at), (string) $last->id)->encode()
                : null,
        );
    }

    public function documentIdsFor(string $customerId): array
    {
        return $this->database->connection()->table('billing_documents')
            ->where('customer_id', $customerId)
            ->orderBy('created_at')
            ->orderBy('id')
            ->pluck('id')
            ->map(fn (mixed $id): string => (string) $id)
            ->values()
            ->all();
    }

    public function issuedFor(string $customerId, Carbon $since): array
    {
        return $this->database->connection()->table('billing_documents')
            ->where('customer_id', $customerId)
            ->whereNotNull('finalized_at')
            ->where('finalized_at', '>=', $since)
            ->whereNotIn('status', [DocumentStatus::Draft->value, DocumentStatus::Void->value])
            ->orderBy('finalized_at')
            ->orderBy('id')
            ->get()
            ->map(fn (object $row): DocumentRef => $this->rows->toRef($row))
            ->values()
            ->all();
    }

    public function unsettledCountFor(string $customerId): int
    {
        return $this->database->connection()->table('billing_documents')
            ->where('customer_id', $customerId)
            ->whereIn('status', [DocumentStatus::Draft->value, DocumentStatus::Open->value])
            ->count();
    }

    public function detail(string $documentId): ?DocumentRef
    {
        // A uuid before the query: the id comes from a URL, and a non-uuid
        // would fail Postgres' cast with the value in the exception message.
        if (! Str::isUuid($documentId)) {
            return null;
        }

        $row = $this->database->connection()->table('billing_documents')->where('id', $documentId)->first();

        return $row === null ? null : $this->rows->toRef($row);
    }

    public function byIds(array $documentIds): array
    {
        $ids = array_values(array_unique(array_filter($documentIds, fn (string $id): bool => Str::isUuid($id))));
        $found = [];

        foreach (array_chunk($ids, 1_000) as $chunk) {
            foreach ($this->database->connection()->table('billing_documents')->whereIn('id', $chunk)->get() as $row) {
                $found[(string) $row->id] = $this->rows->toRef($row);
            }
        }

        return $found;
    }

    public function lines(string $documentId): array
    {
        if (! Str::isUuid($documentId)) {
            return [];
        }

        return $this->database->connection()->table('billing_document_lines')
            ->where('billing_document_id', $documentId)
            ->orderBy('line_number')
            ->get()
            ->map(function (object $row): DocumentLine {
                $currency = $this->currencies->get((string) $row->currency);

                return new DocumentLine(
                    lineNumber: (int) $row->line_number,
                    kind: LineKind::from((string) $row->kind),
                    quantity: (int) $row->quantity,
                    unitAmount: Money::of((int) $row->unit_amount_minor, $currency),
                    amount: Money::of((int) $row->amount_minor, $currency),
                    taxAmount: Money::of((int) $row->tax_amount_minor, $currency),
                    periodStart: Carbon::parse((string) $row->period_start),
                    periodEnd: Carbon::parse((string) $row->period_end),
                );
            })
            ->values()
            ->all();
    }

    public function balances(array $documents): array
    {
        if ($documents === []) {
            return [];
        }

        // What was credited after payment, as the credit rows split it: a
        // credit issued after payment goes to `refund_due_minor`, one issued
        // before it to `receivable_relief_minor`. Summing `credited` would
        // count both.
        $refunds = $this->database->connection()->table('billing_document_credits')
            ->selectRaw('billing_document_id, sum(refund_due_minor) as refund_due_minor')
            ->whereIn('billing_document_id', array_map(fn (DocumentRef $d): string => $d->id, $documents))
            ->groupBy('billing_document_id')
            ->pluck('refund_due_minor', 'billing_document_id');

        $balances = [];

        foreach ($documents as $document) {
            $afterPayment = Money::of((int) ($refunds[$document->id] ?? 0), $document->total->currency);
            $balances[$document->id] = DocumentBalance::of($document, $afterPayment);
        }

        return $balances;
    }
}
