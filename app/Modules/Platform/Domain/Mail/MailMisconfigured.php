<?php

declare(strict_types=1);

namespace App\Modules\Platform\Domain\Mail;

use RuntimeException;

/**
 * ventMail said the credential is wrong — 401 or 403.
 *
 * Not a `MailRefused`: the REQUEST was not the problem, the API key is, and
 * refusing to retry would leave every mail queued behind a broken deployment
 * silently `failed` instead of loudly stuck. Not a `MailTemporarilyUnavailable`
 * either, though the job retries it the same way: a human has to fix the
 * credential before a retry can succeed, and that is worth its own loud line
 * rather than reading as an ordinary network blip.
 */
final class MailMisconfigured extends RuntimeException
{
    public static function withCode(?string $providerCode): self
    {
        return new self(
            'ventMail rejected the request as unauthenticated or forbidden'
            .($providerCode !== null ? " ({$providerCode})" : '')
            .'. Check VENTMAIL_API_KEY — retrying will not help until it is fixed.'
        );
    }
}
