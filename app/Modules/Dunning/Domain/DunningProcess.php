<?php

declare(strict_types=1);

namespace App\Modules\Dunning\Domain;

use Illuminate\Support\Carbon;

/**
 * One document being chased, as the rest of the system sees it.
 */
final readonly class DunningProcess
{
    public function __construct(
        public string $id,
        public string $billingDocumentId,
        public string $customerId,
        public ?string $subscriptionId,
        public string $state,
        public int $attempts,
        public Carbon $startedAt,
        public ?Carbon $nextAttemptAt = null,
        public ?string $lastFailureCode = null,
        /** When the process ended — recovered, exhausted or stopped. Null while open. */
        public ?Carbon $endedAt = null,
    ) {}
}
