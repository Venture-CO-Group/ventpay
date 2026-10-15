<?php

declare(strict_types=1);

namespace App\Modules\Customers\Domain\Contracts;

use App\Modules\Platform\Domain\Search\SearchHit;
use App\Modules\Platform\Domain\Search\SearchTerm;

/**
 * The Customers module's part of the admin search (ADR 0010): customers, by e-mail or name prefix, by external reference, or by id.
 *
 * Runs under the bound tenant and mode, so row level security does the
 * scoping; there is no tenant predicate to forget. Returns only what this
 * module recognises in the term — a term of another kind yields nothing, not
 * an error.
 */
interface SearchCustomers
{
    /**
     * @return list<SearchHit> at most $limit hits
     */
    public function search(SearchTerm $term, int $limit): array;
}
