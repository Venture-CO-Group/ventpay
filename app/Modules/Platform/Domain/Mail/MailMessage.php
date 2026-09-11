<?php

declare(strict_types=1);

namespace App\Modules\Platform\Domain\Mail;

/**
 * What would be sent, if ventMail were wired up.
 *
 * A template name and its data, never a rendered body: composing mail is
 * ventMail's job, and a body built here would be the start of a second mail
 * system.
 */
final readonly class MailMessage
{
    /**
     * @param  array<string, scalar|null>  $data
     */
    public function __construct(
        public string $to,
        public string $subject,
        public string $template,
        public array $data = [],
    ) {}
}
