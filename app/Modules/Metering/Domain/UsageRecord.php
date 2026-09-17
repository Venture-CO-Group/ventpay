<?php

declare(strict_types=1);

namespace App\Modules\Metering\Domain;

use Illuminate\Support\Carbon;

/**
 * One report of what a customer used.
 */
final readonly class UsageRecord
{
    public function __construct(
        public string $id,
        public string $subscriptionId,
        public string $meterKey,
        public int $quantity,
        public Carbon $occurredAt,
        public string $reference,
        public ?string $billedOnDocumentId = null,
    ) {}
}
