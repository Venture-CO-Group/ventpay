<?php

declare(strict_types=1);

namespace App\Modules\Invoicing\Domain;

use RuntimeException;
use Throwable;

/**
 * The invoicing provider gave no usable answer.
 *
 * Distinct from InvoicerRejected, and the distinction decides what happens
 * next. This one is retried: the service is down, the answer was not a
 * document, the connection failed. Specifikáció 13.2 puts an exponential retry
 * behind exactly this case, and the fiscal document stays pending.
 *
 * Nothing about the request was wrong, so asking again with the same
 * idempotency key is the correct next move — and the key is what makes it safe.
 */
final class InvoicerUnavailable extends RuntimeException
{
    public static function because(string $reason, ?Throwable $previous = null): self
    {
        return new self(
            "The invoicing provider gave no usable answer: {$reason}. The document stays pending and the "
            .'same idempotency key will be used again.',
            previous: $previous,
        );
    }
}
