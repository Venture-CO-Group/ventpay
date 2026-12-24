<?php

declare(strict_types=1);

namespace App\Modules\Subscriptions\Domain\Cancellation;

use DateTimeImmutable;

/** One cancellation request, as /v1 shows it: codes and times, never the customer's words. */
final readonly class CancellationRequestView
{
    public function __construct(
        public string $id,
        public string $subscriptionId,
        public CancellationChannel $channel,
        public ?CancellationReason $reason,
        public ?CancellationOutcome $outcome,
        public ?string $saveOfferId,
        public DateTimeImmutable $createdAt,
        public ?DateTimeImmutable $completedAt,
        public ?DateTimeImmutable $expiresAt = null,
    ) {}
}
