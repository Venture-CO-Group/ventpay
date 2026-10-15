<?php

declare(strict_types=1);

namespace App\Modules\Billing\Infrastructure;

use App\Modules\Billing\Domain\Contracts\SearchDocuments;
use App\Modules\Platform\Domain\Search\SearchHit;
use App\Modules\Platform\Domain\Search\SearchTerm;
use Illuminate\Database\DatabaseManager;

/**
 * Billing documents have no number of their own — the fiscal serial belongs
 * to the invoicer and is searched by `SearchFiscalDocuments`. Here only the id.
 */
final readonly class DatabaseSearchDocuments implements SearchDocuments
{
    public function __construct(private DatabaseManager $database) {}

    public function search(SearchTerm $term, int $limit): array
    {
        if (! $term->is(SearchTerm::KIND_UUID)) {
            return [];
        }

        return $this->database->connection()->table('billing_documents')
            ->select(['id', 'status'])
            ->where('id', $term->lower())
            ->limit($limit)->get()
            ->map(fn (object $row): SearchHit => new SearchHit(
                type: 'document',
                id: (string) $row->id,
                label: (string) $row->id,
                sublabel: (string) $row->status,
            ))
            ->all();
    }
}
