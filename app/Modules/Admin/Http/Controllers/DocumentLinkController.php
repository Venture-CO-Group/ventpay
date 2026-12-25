<?php

declare(strict_types=1);

namespace App\Modules\Admin\Http\Controllers;

use App\Modules\Admin\Http\Middleware\RequireAdminSession;
use App\Modules\Billing\Domain\Contracts\BillingDocumentBrowse;
use App\Modules\Billing\Domain\Contracts\DocumentLinks;
use App\Modules\Identity\Domain\SsoIdentity;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/**
 * An admin withdraws a document's public link (M7.7, ADR 0007): from then on
 * `/p/invoice/{token}` and its PDF answer 404, exactly as for a token that
 * never existed. The audit's actor is the person — bound, with their roles,
 * by `RequireAdminSession` for the whole request. A new link is asked for the
 * usual way (`POST /v1/invoices/{id}/document-links`).
 *
 * Not money-moving, so no step-up and no limit: like a dunning stop, it only
 * ever ends something — and stays reachable on an offboarded tenant.
 */
final class DocumentLinkController
{
    public function revoke(string $document, Request $request, BillingDocumentBrowse $browse, DocumentLinks $links): RedirectResponse
    {
        abort_unless($request->session()->get(RequireAdminSession::SESSION_KEY) instanceof SsoIdentity, 403);

        $ref = $browse->detail($document);

        abort_if($ref === null, 404);

        // Idempotent: nothing live to withdraw is the same end state.
        $withdrawn = $links->revokeForDocument($ref->id, 'revoked_by_admin');

        return redirect("/admin/documents/{$ref->id}")->with('document_link_revoked', $withdrawn);
    }
}
