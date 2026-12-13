<?php

declare(strict_types=1);

namespace App\Modules\Platform\Domain\Notifications;

/**
 * A notification ventPay sends to a customer through ventMail.
 *
 * `$sample` is the payload the OWNING module's own builder produced for
 * sample input — not a second copy typed here — so the preview is the payload
 * that would be sent, and `$variables` is what the contract test holds equal
 * to its keys.
 */
final readonly class NotificationDefinition
{
    /**
     * @param  string|null  $subject  Null when the stored template owns it
     * @param  list<NotificationVariable>  $variables
     * @param  array<string, scalar|null>  $sample
     */
    public function __construct(
        public string $event,
        public string $template,
        public ?string $subject,
        public array $variables,
        public array $sample,
    ) {}
}
