<?php

declare(strict_types=1);

namespace App\Modules\Dunning\Domain;

use App\Modules\Platform\Domain\Contracts\NotificationSource;
use App\Modules\Platform\Domain\Mail\MailMessage;
use App\Modules\Platform\Domain\Notifications\NotificationDefinition;
use App\Modules\Platform\Domain\Notifications\NotificationVariable;

/**
 * The "action needed on your payment" notice to a customer — the ONE place
 * its ventMail message is built, and the place its variable contract lives.
 *
 * `DatabaseDunningProcesses` sends what `message()` builds; the notifications
 * screen previews what `payload()` returns for a sample; the contract test
 * holds `notifications()`' variable list equal to that payload's keys. A
 * variable added to the payload without a line in the contract (or the other
 * way round) is a red test, not a template that quietly renders empty.
 */
final class DunningCustomerNotice implements NotificationSource
{
    public const EVENT = 'dunning.customer_action_required';

    /**
     * The key of ventMail's stored template (v1.6.3, bilingual HU then EN, the
     * subject included). Not the same string as EVENT: the event is ventPay's
     * own webhook name, the template is ventMail's, namespaced by app.
     */
    public const TEMPLATE = 'ventpay.dunning.customer_action_required';

    /**
     * The code, not a sentence about it. What the customer is told is
     * ventMail's template to decide.
     *
     * @return array<string, scalar|null>
     */
    public static function payload(string $billingDocumentId, ?string $failureCode, ?string $cardUpdateUrl = null): array
    {
        return [
            'billing_document_id' => $billingDocumentId,
            'failure_code' => $failureCode,
            // M7.6 (ADR 0007): the customer's hosted card update link — a
            // bearer address, in the message body only: never the subject,
            // never the published event, never a log line.
            'card_update_url' => $cardUpdateUrl,
        ];
    }

    public static function message(
        string $to,
        string $billingDocumentId,
        ?string $failureCode,
        string $idempotencyKey,
        string $subjectRef,
        ?string $cardUpdateUrl = null,
    ): MailMessage {
        return new MailMessage(
            to: $to,
            subject: null,
            template: self::TEMPLATE,
            data: self::payload($billingDocumentId, $failureCode, $cardUpdateUrl),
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
                new NotificationVariable('failure_code', 'string', true, 'card_declined'),
                new NotificationVariable('card_update_url', 'string', true, 'https://pay.example.test/p/card/example-link'),
            ],
            sample: self::payload('0f6c1a52-3b7e-4c1d-9a55-2d3e8f0b7a11', 'card_declined', 'https://pay.example.test/p/card/example-link'),
        )];
    }
}
