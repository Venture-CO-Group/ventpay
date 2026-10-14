<?php

declare(strict_types=1);

namespace App\Modules\Payments\Domain\Gateway;

use App\Modules\Payments\Domain\WebhookNotVerified;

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
        /**
         * The world of the secret that verified the signature (ADR 0004 §7)
         * — never the payload's say-so. Null for a provider with one world.
         */
        public ?bool $livemode = null,
    ) {}

    public static function verified(string $eventId, ?bool $livemode = null): self
    {
        return new self(true, $eventId, null, $livemode);
    }

    public static function rejected(string $reason): self
    {
        return new self(false, null, $reason);
    }

    /**
     * The safe way to read this.
     *
     * Every object is truthy in PHP, so `if ($gateway->verifyWebhook(...))`
     * lets a rejected verification through — the mistake costs nothing to
     * make and everything to find. A caller that asks for the event id
     * either gets one or gets an exception.
     */
    public function eventIdOrFail(): string
    {
        if (! $this->verified || $this->eventId === null) {
            throw new WebhookNotVerified($this->reason ?? 'The webhook signature could not be verified.');
        }

        return $this->eventId;
    }
}
