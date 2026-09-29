<?php

declare(strict_types=1);

namespace App\Modules\Platform\Domain\Mail;

use RuntimeException;

/**
 * ventMail read the request and said no.
 *
 * A 4xx that is not one of the timeout/throttling codes a provider can also
 * answer with — see `MailTemporarilyUnavailable` for those. Raised rather
 * than retried: the request was ours to get right, and sending the identical
 * fields again asks the same question and gets the same answer.
 *
 * Carries ventMail's own error code and nothing else it sent back — never the
 * response body, which is free-form JSON that may echo a fragment of the
 * request contents.
 */
final class MailRefused extends RuntimeException
{
    private function __construct(string $message, public readonly ?string $providerCode)
    {
        parent::__construct($message);
    }

    public static function withCode(?string $providerCode): self
    {
        return new self(
            'ventMail refused the request'.($providerCode !== null ? " ({$providerCode})" : '').
            '. Retrying would send the same fields and be refused the same way.',
            $providerCode,
        );
    }
}
