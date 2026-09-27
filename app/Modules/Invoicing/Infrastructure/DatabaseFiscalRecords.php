<?php

declare(strict_types=1);

namespace App\Modules\Invoicing\Infrastructure;

use App\Modules\Invoicing\Domain\Contracts\FiscalRecords;
use App\Modules\Invoicing\Domain\Invoicing\FiscalDocumentKind;
use App\Modules\Invoicing\Domain\Invoicing\FiscalDocumentState;
use App\Modules\Invoicing\Domain\Invoicing\FiscalRecord;
use Illuminate\Database\DatabaseManager;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;

final readonly class DatabaseFiscalRecords implements FiscalRecords
{
    public function __construct(private DatabaseManager $database) {}

    public function unfinishedAmong(array $billingDocumentIds): int
    {
        if ($billingDocumentIds === []) {
            return 0;
        }

        return $this->database->connection()->table('fiscal_documents')
            ->whereIn('billing_document_id', $billingDocumentIds)
            ->whereIn('state', [FiscalDocumentState::Pending->value, FiscalDocumentState::Failed->value])
            ->count();
    }

    public function forBillingDocument(string $billingDocumentId): array
    {
        if (! Str::isUuid($billingDocumentId)) {
            return [];
        }

        // Named columns, so the provider id, the idempotency key and the
        // archive path never leave the database for this read.
        return $this->database->connection()->table('fiscal_documents')
            ->select(['kind', 'state', 'number', 'issued_at', 'attempts', 'last_error_code'])
            ->where('billing_document_id', $billingDocumentId)
            ->orderBy('created_at')
            ->orderBy('id')
            ->get()
            ->map(fn (object $row): FiscalRecord => new FiscalRecord(
                kind: FiscalDocumentKind::from((string) $row->kind),
                state: FiscalDocumentState::from((string) $row->state),
                number: $row->number === null ? null : (string) $row->number,
                issuedAt: $row->issued_at === null ? null : Carbon::parse((string) $row->issued_at),
                attempts: (int) $row->attempts,
                lastErrorCode: $row->last_error_code === null ? null : (string) $row->last_error_code,
            ))
            ->values()
            ->all();
    }
}
