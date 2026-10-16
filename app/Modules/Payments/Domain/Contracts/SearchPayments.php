<?php

declare(strict_types=1);

namespace App\Modules\Payments\Domain\Contracts;

use App\Modules\Platform\Domain\Search\SearchHit;
use App\Modules\Platform\Domain\Search\SearchTerm;

/**
 * The Payments module's part of the admin search (ADR 0010): payments by id or by the gateway's stored reference, and the customer behind a card's last four digits.
 *
 * Runs under the bound tenant and mode, so row level security does the
 * scoping; there is no tenant predicate to forget. Returns only what this
 * module recognises in the term — a term of another kind yields nothing, not
 * an error.
 */
interface SearchPayments
{
    /**
     * @return list<SearchHit> at most $limit hits
     */
    public function search(SearchTerm $term, int $limit): array;
}
