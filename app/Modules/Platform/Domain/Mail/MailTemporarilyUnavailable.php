<?php

declare(strict_types=1);

namespace App\Modules\Platform\Domain\Mail;

use RuntimeException;

/**
 * ventMail did not answer, or answered with a code that means "not now".
 *
 * A connection failure, a timeout, a 5xx, or the two 4xx codes a provider
 * legitimately uses for throttling rather than refusal (408, 429) — none of
 * them say the request was wrong, so a later attempt has a real chance of a
 * different answer. `SendVentMailMessage` lets this one reach the queue,
 * which is what its own backoff is for.
 */
final class MailTemporarilyUnavailable extends RuntimeException
{
    public static function because(string $reason): self
    {
        return new self("ventMail could not be reached or did not answer in time ({$reason}). Worth a retry.");
    }
}
