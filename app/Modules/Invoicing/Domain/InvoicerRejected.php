<?php

declare(strict_types=1);

namespace App\Modules\Invoicing\Domain;

use RuntimeException;

/**
 * The provider understood the request and refused it.
 *
 * Never retried, and that is the whole reason it is a separate type. A bad
 * agent key, an invalid tax number, a malformed line — asking again with the
 * same content gets the same answer, and a retry loop around it is a loop that
 * never ends while the fiscal document sits unissued and nobody is told.
 *
 * The error CODE travels; the provider's message does not. The message is
 * written for a person looking at their own account and quotes back what was
 * sent — the buyer's name, their tax number — and this exception reaches a log.
 */
final class InvoicerRejected extends RuntimeException
{
    public function __construct(
        public readonly string $errorCode,
        string $message,
    ) {
        parent::__construct($message);
    }

    public static function withCode(string $code): self
    {
        return new self(
            $code,
            "The invoicing provider refused the request with code {$code}. Asking again unchanged would be "
            .'refused again; this document needs a person.'
        );
    }
}
