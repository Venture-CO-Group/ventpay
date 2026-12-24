<?php

declare(strict_types=1);

namespace App\Modules\Subscriptions\Domain\Cancellation;

/**
 * A hosted cancellation session. The address carries the token and is
 * handed out once (ADR 0007): a retry under the same Idempotency-Key finds
 * the same session with `url` null, and a fresh session is a new request.
 */
final readonly class IssuedCancellationSession
{
    public function __construct(
        public CancellationRequestView $session,
        public ?string $url,
    ) {}
}
