<?php

declare(strict_types=1);

namespace App\Modules\Invoicing\Infrastructure;

use App\Modules\Invoicing\Domain\Contracts\SearchFiscalDocuments;
use App\Modules\Platform\Domain\Search\SearchHit;
use App\Modules\Platform\Domain\Search\SearchTerm;
use Illuminate\Database\DatabaseManager;

/**
 * The fiscal document number — or the invoicer's own id — leads to the BILLING
 * document it belongs to, which is the screen an operator opens.
 */
final readonly class DatabaseSearchFiscalDocuments implements SearchFiscalDocuments
{
    public function __construct(private DatabaseManager $database) {}

    public function search(SearchTerm $term, int $limit): array
    {
        if (! $term->is(SearchTerm::KIND_TEXT)) {
            return [];
        }

        return $this->database->connection()->table('fiscal_documents')
            ->select(['billing_document_id', 'number', 'external_id', 'kind'])
            ->where(function ($any) use ($term): void {
                $any->where('number', $term->raw)->orWhere('external_id', $term->raw);
            })
            ->orderByDesc('created_at')->orderBy('id')
            ->limit($limit)->get()
            ->map(fn (object $row): SearchHit => new SearchHit(
                type: 'document',
                id: (string) $row->billing_document_id,
                label: (string) ($row->number ?? $row->external_id),
                sublabel: (string) $row->kind,
            ))
            ->all();
    }
}
