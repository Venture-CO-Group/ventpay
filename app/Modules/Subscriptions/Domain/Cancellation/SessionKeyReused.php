<?php

declare(strict_types=1);

namespace App\Modules\Subscriptions\Domain\Cancellation;

use App\Modules\Platform\Domain\Problem\Unprocessable;
use DomainException;

/** The Idempotency-Key of a cancellation session, used again with another body. */
final class SessionKeyReused extends DomainException implements Unprocessable
{
    public static function make(): self
    {
        return new self('This Idempotency-Key was used for a different cancellation session.');
    }

    public function problemType(): string
    {
        return 'idempotency-key-reused';
    }

    public function problemParameters(): array
    {
        return [];
    }
}
