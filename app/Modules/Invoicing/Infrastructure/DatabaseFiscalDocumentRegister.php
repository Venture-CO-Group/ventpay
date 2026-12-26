<?php

declare(strict_types=1);

namespace App\Modules\Invoicing\Infrastructure;

use App\Modules\Invoicing\Domain\Contracts\FiscalDocumentRegister;
use App\Modules\Invoicing\Domain\Invoicing\FiscalDocumentKind;
use App\Modules\Invoicing\Domain\Invoicing\FiscalDocumentState;
use App\Modules\Invoicing\Domain\Invoicing\FiscalRegisterRow;
use Illuminate\Database\DatabaseManager;
use Illuminate\Support\Carbon;

final readonly class DatabaseFiscalDocumentRegister implements FiscalDocumentRegister
{
    public function __construct(private DatabaseManager $database) {}

    public function issuedBetween(Carbon $from, Carbon $to): array
    {
        // Named columns: the provider's id, the idempotency key and the archive
        // path never leave the database for this read.
        $rows = $this->database->connection()->table('fiscal_documents')
            ->select(['number', 'kind', 'issued_at', 'billing_document_id', 'is_fiscal'])
            ->where('state', FiscalDocumentState::Issued->value)
            ->whereNotNull('number')
            ->where('issued_at', '>=', $from)
            ->where('issued_at', '<', $to)
            ->orderBy('issued_at')
            ->orderBy('number')
            ->get();

        return $rows->map(fn (object $row): FiscalRegisterRow => new FiscalRegisterRow(
            number: (string) $row->number,
            kind: FiscalDocumentKind::from((string) $row->kind),
            issuedAt: Carbon::parse((string) $row->issued_at),
            billingDocumentId: (string) $row->billing_document_id,
            isFiscal: (bool) $row->is_fiscal,
        ))->values()->all();
    }
}
