<?php

declare(strict_types=1);

namespace App\Modules\Subscriptions\Domain\Cancellation;

/** What a customer said, if anything: both halves optional (ADR 0009 3.). */
final readonly class CancellationDraft
{
    public const TEXT_LIMIT = 500;

    public function __construct(
        public CancellationChannel $channel,
        public ?CancellationReason $reason = null,
        public ?string $text = null,
    ) {}
}
