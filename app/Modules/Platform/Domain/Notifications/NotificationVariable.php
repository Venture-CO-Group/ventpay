<?php

declare(strict_types=1);

namespace App\Modules\Platform\Domain\Notifications;

/**
 * One variable ventPay sends to ventMail for a notification: the contract a
 * ventMail template author reads. A name, a type and an example — never a
 * rendered sentence, because the words are ventMail's.
 */
final readonly class NotificationVariable
{
    /**
     * @param  'string'|'integer'|'boolean'  $type
     */
    public function __construct(
        public string $name,
        public string $type,
        public bool $nullable,
        public string $example,
    ) {}
}
