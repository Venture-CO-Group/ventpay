<?php

declare(strict_types=1);

namespace App\Modules\Customers\Application;

use App\Modules\Customers\Domain\Contracts\CustomerSearchIndex;
use App\Modules\Platform\Domain\Contracts\TenantContext;
use App\Modules\Platform\Domain\Tenancy\Mode;
use Illuminate\Support\Facades\Config;

/**
 * Makes one tenant's and one world's index equal to Postgres (M7.1).
 *
 * Idempotent by construction: documents are upserted by id, and what the
 * index holds that Postgres does not (a customer forgotten while the index
 * was down, a document from an older shape) is removed. Run twice, the second
 * run changes nothing. The index is never emptied first, so a search during a
 * reindex sees the old documents, not none.
 */
final readonly class ReindexCustomerSearch
{
    public function __construct(
        private CustomerSearchIndex $index,
        private CustomerSearchDocuments $documents,
        private TenantContext $tenants,
    ) {}

    /**
     * @return array{indexed: int, removed: int}
     */
    public function handle(string $tenantId, Mode $mode): array
    {
        return $this->tenants->runFor($tenantId, function () use ($tenantId, $mode): array {
            $indexed = 0;

            foreach ($this->documents->all((int) Config::get('ventpay.search.meilisearch.batch', 200)) as $page) {
                $this->index->put($tenantId, $mode, $page);
                $indexed += count($page);
            }

            // The sweep reads Postgres AFTER the writes, not before: a customer
            // forgotten while the pages were going out was in the list taken at
            // the start, and a sweep against that list would keep the document
            // the forget had just asked to remove. Whatever the index holds that
            // is not a live customer NOW — forgotten, deleted, or never ours —
            // goes.
            $held = $this->index->indexedIds($tenantId, $mode);
            $live = array_flip($this->documents->stillLive($held));
            $removed = 0;

            foreach ($held as $id) {
                if (! isset($live[$id])) {
                    $this->index->remove($tenantId, $mode, $id);
                    $removed++;
                }
            }

            return ['indexed' => $indexed, 'removed' => $removed];
        }, $mode);
    }
}
