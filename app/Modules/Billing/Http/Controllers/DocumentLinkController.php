<?php

declare(strict_types=1);

namespace App\Modules\Billing\Http\Controllers;

use App\Modules\Billing\Domain\Contracts\DocumentLinks;
use App\Modules\Billing\Domain\DocumentLinks\DocumentCustomerNotice;
use App\Modules\Billing\Domain\DocumentLinks\DocumentLinkOrigin;
use App\Modules\Billing\Domain\DocumentLinks\IssuedDocumentLink;
use App\Modules\Billing\Http\Requests\StoreDocumentLinkRequest;
use App\Modules\Customers\Domain\Contracts\Customers;
use App\Modules\Invoicing\Domain\Contracts\CustomerInvoices;
use App\Modules\Invoicing\Domain\Invoicing\CustomerInvoice;
use App\Modules\Platform\Domain\Contracts\CurrentActor;
use App\Modules\Platform\Domain\Contracts\Mailer;
use App\Modules\Platform\Domain\Contracts\NotificationSettings;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * `POST /v1/invoices/{invoice}/document-links` (M7.7, ADR 0007) — additive:
 * ventPay's public document page for an issued invoice the consumer app may
 * reach (the same check `/v1/invoices/{id}/pdf` makes: the customer is the
 * app's own). The answer carries the address once; a retry under the same
 * Idempotency-Key finds the same link with `url` null. A new link revokes the
 * document's live one — and is how a link is asked for again after the 90
 * days. No provider field.
 *
 * `notify: true` has ventPay mail the link to the customer through ventMail
 * (the `document_url` variable, the body only); without it the app mails the
 * address itself.
 */
final class DocumentLinkController
{
    public function __construct(
        private readonly DocumentLinks $links,
        private readonly CustomerInvoices $invoices,
        private readonly Customers $customers,
        private readonly CurrentActor $actors,
        private readonly Mailer $mailer,
        private readonly NotificationSettings $notifications,
    ) {}

    public function store(StoreDocumentLinkRequest $request, string $invoice): JsonResponse
    {
        $found = $this->invoices->find($invoice);

        // The same answer a foreign tenant's id gets: a document the caller
        // may not see is not there.
        if ($found === null || ! $this->customers->visibleToCaller($found->customerId)) {
            abort(404);
        }

        $locale = $request->locale();
        $notify = $request->notify();

        $issued = $this->links->issue(
            $found->billingDocumentId,
            DocumentLinkOrigin::Api,
            $locale,
            $this->requestKey($request),
            hash('sha256', (string) json_encode([$found->billingDocumentId, $locale, $notify], JSON_THROW_ON_ERROR)),
        );

        return response()->json(['data' => [
            'id' => $issued->link->id,
            'invoice_id' => $found->id,
            'billing_document_id' => $issued->link->billingDocumentId,
            'status' => $issued->link->status,
            // Once: a retry under the same key answers null (ADR 0007).
            'url' => $issued->url,
            'notified' => $notify && $this->notify($found, $issued),
            'expires_at' => Carbon::instance($issued->link->expiresAt)->toIso8601ZuluString(),
            'created_at' => Carbon::instance($issued->link->createdAt)->toIso8601ZuluString(),
        ]], 201);
    }

    /** Mails the link — only the first time (`url` is null on a replay), only to a known address. */
    private function notify(CustomerInvoice $invoice, IssuedDocumentLink $issued): bool
    {
        if ($issued->url === null || ! $this->notifications->isEnabled(DocumentCustomerNotice::EVENT)) {
            return false;
        }

        $email = $this->customers->billingEmail($invoice->customerId);

        if ($email === null) {
            Log::warning('The document notice was not sent: no billing e-mail on file.', ['customer_id' => $invoice->customerId]);

            return false;
        }

        try {
            // ventMail owns e-mail (TODO ventMail while it is not live: the
            // mailer logs the intent).
            $this->mailer->send(DocumentCustomerNotice::message(
                to: $email,
                billingDocumentId: $invoice->billingDocumentId,
                documentNumber: $invoice->number,
                documentUrl: $issued->url,
                idempotencyKey: 'document-link:'.$issued->link->id,
                subjectRef: 'customer:'.$invoice->customerId,
            ));
        } catch (Throwable $e) {
            // The link exists; a mail that failed must not take the answer down.
            Log::error('The document notice could not be sent.', ['document_link_id' => $issued->link->id, 'exception' => $e::class]);

            return false;
        }

        return true;
    }

    /** The caller's key, bound to the caller: a retry finds the same link. */
    private function requestKey(Request $request): ?string
    {
        $key = $request->header('Idempotency-Key');

        if (! is_string($key) || $key === '') {
            return null;
        }

        $actor = $this->actors->actor();

        return hash('sha256', 'document-link|'.$actor->type.':'.($actor->id ?? '').'|'.$key);
    }
}
