<?php

declare(strict_types=1);

namespace App\Modules\Payments\Domain\Gateway;

/**
 * The outcome of checking a webhook's signature.
 *
 * A rejected verification carries a reason for the log, and no payload: the
 * payload of an unverified webhook is not evidence of anything.
 */
final readonly class WebhookVerification
{
    private function __construct(
        public bool $verified,
        public ?string $eventId = null,
        public ?string $reason = null,
    ) {}

    public static function verified(string $eventId): self
    {
        return new self(true, $eventId);
    }

    public static function rejected(string $reason): self
    {
        return new self(false, null, $reason);
    }
}
