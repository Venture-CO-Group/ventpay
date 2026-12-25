<?php

declare(strict_types=1);

namespace App\Modules\Customers\Domain\Contracts;

use App\Modules\Customers\Domain\Search\CustomerSearchCandidate;
use App\Modules\Customers\Domain\Search\CustomerSearchDocument;
use App\Modules\Customers\Domain\Search\SearchIndexUnavailable;
use App\Modules\Platform\Domain\Search\SearchTerm;
use App\Modules\Platform\Domain\Tenancy\Mode;

/**
 * The customer search index (M7.1, ADR 0013): one index per tenant and world.
 *
 * Every method names the tenant and the world explicitly and takes them from
 * the SERVER — the bound tenant context, never a request. There is no method
 * that reads across tenants or worlds, and none that takes a filter.
 */
interface CustomerSearchIndex
{
    /**
     * Whether Meilisearch is both selected (`SEARCH_DRIVER`) and configured
     * (host and key). False is the default: nothing then calls the index.
     */
    public function enabled(): bool;

    /**
     * @param  list<CustomerSearchDocument>  $documents  all of one tenant and world
     *
     * @throws SearchIndexUnavailable
     */
    public function put(string $tenantId, Mode $mode, array $documents): void;

    /**
     * @throws SearchIndexUnavailable
     */
    public function remove(string $tenantId, Mode $mode, string $customerId): void;

    /**
     * @return list<CustomerSearchCandidate> best first, at most $limit
     *
     * @throws SearchIndexUnavailable
     */
    public function search(string $tenantId, Mode $mode, SearchTerm $term, int $limit): array;

    /**
     * @return list<string> every customer id the index holds for this tenant and world
     *
     * @throws SearchIndexUnavailable
     */
    public function indexedIds(string $tenantId, Mode $mode): array;
}
