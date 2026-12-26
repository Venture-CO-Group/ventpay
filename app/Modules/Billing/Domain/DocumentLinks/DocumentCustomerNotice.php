<?php

declare(strict_types=1);

namespace App\Modules\Billing\Domain\DocumentLinks;

use App\Modules\Platform\Domain\Contracts\NotificationSource;
use App\Modules\Platform\Domain\Mail\MailMessage;
use App\Modules\Platform\Domain\Notifications\NotificationDefinition;
use App\Modules\Platform\Domain\Notifications\NotificationVariable;

/**
 * "Your document is ready" — the notice that carries the public document
 * link (M7.7, ADR 0007). The ONE place its ventMail message is built and its
 * variable contract lives, like `DunningCustomerNotice`.
 *
 * `document_url` is a bearer address, so it ends in `_url`: ventMail's send
 * puts every such variable into the single `t:variables` JSON field (encrypted at ventMail, wiped
 * after the send, echoed nowhere) and ventPay drops it from its own
 * `mail_dispatches` row once the row settles. It belongs in the body only —
 * the subject is the stored template's own, never one built here.
 */
final class DocumentCustomerNotice implements NotificationSource
{
    public const EVENT = 'invoice.document_ready';

    /** The key of ventMail's stored template (namespaced by app, unlike the event). */
    public const TEMPLATE = 'ventpay.invoice.document_ready';

    /**
     * @return array<string, scalar|null>
     */
    public static function payload(string $billingDocumentId, ?string $documentNumber, string $documentUrl): array
    {
        return [
            'billing_document_id' => $billingDocumentId,
            'document_number' => $documentNumber,
            'document_url' => $documentUrl,
        ];
    }

    public static function message(
        string $to,
        string $billingDocumentId,
        ?string $documentNumber,
        string $documentUrl,
        string $idempotencyKey,
        string $subjectRef,
    ): MailMessage {
        return new MailMessage(
            to: $to,
            subject: null,
            template: self::TEMPLATE,
            data: self::payload($billingDocumentId, $documentNumber, $documentUrl),
            idempotencyKey: $idempotencyKey,
            subjectRef: $subjectRef,
        );
    }

    public function notifications(): array
    {
        return [new NotificationDefinition(
            event: self::EVENT,
            template: self::TEMPLATE,
            subject: null,
            variables: [
                new NotificationVariable('billing_document_id', 'string', false, '0f6c1a52-3b7e-4c1d-9a55-2d3e8f0b7a11'),
                new NotificationVariable('document_number', 'string', true, 'VEM-2026-1'),
                new NotificationVariable('document_url', 'string', false, 'https://pay.example.test/p/invoice/example-link'),
            ],
            sample: self::payload('0f6c1a52-3b7e-4c1d-9a55-2d3e8f0b7a11', 'VEM-2026-1', 'https://pay.example.test/p/invoice/example-link'),
        )];
    }
}
