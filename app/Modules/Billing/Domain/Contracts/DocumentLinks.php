<?php

declare(strict_types=1);

namespace App\Modules\Billing\Domain\Contracts;

use App\Modules\Billing\Domain\DocumentLinks\DocumentLinkKeyReused;
use App\Modules\Billing\Domain\DocumentLinks\DocumentLinkOrigin;
use App\Modules\Billing\Domain\DocumentLinks\DocumentLinkUnavailable;
use App\Modules\Billing\Domain\DocumentLinks\DocumentPage;
use App\Modules\Billing\Domain\DocumentLinks\DocumentPdf;
use App\Modules\Billing\Domain\DocumentLinks\DocumentPdfUnavailable;
use App\Modules\Billing\Domain\DocumentLinks\IssuedDocumentLink;

/**
 * The public document page's links (M7.7, ADR 0007): `/p/invoice/{token}`.
 *
 * A link is bound to one billing document, lives 90 days from its issue
 * (owner decision D13) and can be revoked. One live link per document: a new
 * one revokes the old, and after the 90 days a new one is asked for the same
 * way. The token is 256 random bits, only its hash is kept, and it is handed
 * out once. An unknown, a revoked and an expired link answer the same (null).
 *
 * Nothing here numbers, renders or sends a document to a tax authority: the
 * number and the PDF are the invoicer's (spec 13), read through Invoicing.
 */
interface DocumentLinks
{
    public const KIND = 'document';

    /**
     * Inside the bound tenant and world. `$requestKey`: the caller's key,
     * bound to the caller — a repeat finds the same link (`url` null).
     *
     * @throws DocumentLinkUnavailable
     * @throws DocumentLinkKeyReused
     */
    public function issue(
        string $billingDocumentId,
        DocumentLinkOrigin $origin,
        ?string $locale = null,
        ?string $requestKey = null,
        ?string $requestHash = null,
    ): IssuedDocumentLink;

    /** The page for a token; null for one that names nothing (or nothing any more). */
    public function page(string $token): ?DocumentPage;

    /**
     * The issuer's PDF for a token. Null for an unknown, revoked or expired
     * token.
     *
     * @throws DocumentPdfUnavailable the document is not issued, or not archived yet
     */
    public function pdf(string $token): ?DocumentPdf;

    /**
     * Whether the document has a link that still answers: not revoked, not
     * past its 90 days. A question for the admin screen (does it offer to
     * withdraw one?) — it never reveals a token. Inside the bound tenant and world.
     */
    public function hasLiveLink(string $billingDocumentId): bool;

    /**
     * Withdraws the document's live link — an admin's decision. Inside the
     * bound tenant and world.
     *
     * @return int how many were withdrawn
     */
    public function revokeForDocument(string $billingDocumentId, string $reason): int;

    /**
     * Withdraws every live link of the customer (forget-customer, offboarding).
     * Inside the bound tenant and world.
     *
     * @return int how many were withdrawn
     */
    public function revokeForCustomer(string $customerId, string $reason): int;
}
