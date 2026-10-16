<?php

declare(strict_types=1);

namespace App\Modules\Billing\Domain\Contracts;

use App\Modules\Billing\Domain\Documents\DocumentBalance;
use App\Modules\Billing\Domain\Documents\DocumentLine;
use App\Modules\Billing\Domain\Documents\DocumentPage;
use App\Modules\Billing\Domain\Documents\DocumentRef;
use App\Modules\Billing\Domain\Documents\DocumentStatus;
use App\Modules\Platform\Domain\Listing\ListFilter;

/**
 * Billing documents for people who look at them — the admin list and detail.
 *
 * SEPARATE FROM `BillingDocuments`, which finalizes, voids, credits and writes
 * off. That one throws for a document it cannot find, because a caller asking
 * to finalize a missing document has a bug; a URL naming a missing document
 * is ordinary, and gets null here — which the screen answers with a 404.
 */
interface BillingDocumentBrowse
{
    /**
     * Newest issuance last — oldest first, keyset-paged, like every list.
     */
    public function page(?string $cursor = null, int $limit = 25, ?DocumentStatus $status = null, ListFilter $filter = new ListFilter): DocumentPage;

    /**
     * One document, or null for anything that is not this tenant's document
     * — another tenant's, a missing one, and a string that is not an id at
     * all are indistinguishable.
     */
    public function detail(string $documentId): ?DocumentRef;

    /**
     * How many of this customer's documents are not yet settled — drafts and
     * open ones. What stands between a customer and being forgotten (M6.6):
     * an unsettled document would be collected from somebody the system can
     * no longer name.
     */
    public function unsettledCountFor(string $customerId): int;

    /**
     * Every billing document of this customer, any status, oldest first —
     * for a caller that has to ask another module about all of them.
     *
     * @return list<string>
     */
    public function documentIdsFor(string $customerId): array;

    /**
     * The document's lines, in their printed order.
     *
     * @return list<DocumentLine>
     */
    public function lines(string $documentId): array;

    /**
     * Each document's balance as a person reads it — owed, refund due,
     * written off, tax awaiting reversal — by status (`DocumentBalance`).
     *
     * One query for all of them, so a list page does not ask once per row.
     *
     * @param  list<DocumentRef>  $documents
     * @return array<string, DocumentBalance> keyed by document id
     */
    public function balances(array $documents): array;
}
