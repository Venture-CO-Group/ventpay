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
     * @param  string|null  $subject  Null when the stored template owns the
     *                                subject (ventMail v1.6.3 renders the
     *                                template's own with the same variables).
     *                                A subject given here wins over the
     *                                template's — an override, not a default.
     * @param  array<string, scalar|null>  $data
     * @param  string|null  $idempotencyKey  What makes two calls the same
     *                                       notification, in the caller's own
     *                                       words — a dunning process id, an
     *                                       invoice number. Optional and
     *                                       additive: today's one caller
     *                                       passes none, and a live mailer
     *                                       that gets none still owes ventMail
     *                                       a key of its own (the row it
     *                                       queued the send from), so a
     *                                       caller with no opinion is not a
     *                                       caller with no protection.
     * @param  string|null  $subjectRef  An opaque reference to who or what
     *                                   this mail is about — 'customer:<id>'
     *                                   for Dunning. Platform never reads it;
     *                                   it exists so an erasure request can
     *                                   find every row about a subject by a
     *                                   key that does not move when the
     *                                   address on file does.
     */
    public function __construct(
        public string $to,
        public ?string $subject,
        public string $template,
        public array $data = [],
        public ?string $idempotencyKey = null,
        public ?string $subjectRef = null,
    ) {}
}
