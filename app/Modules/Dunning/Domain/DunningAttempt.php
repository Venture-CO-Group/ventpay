<?php

declare(strict_types=1);

namespace App\Modules\Dunning\Domain;

use Illuminate\Support\Carbon;

final readonly class DunningAttempt
{
    public function __construct(
        public int $attempt,
        public Carbon $scheduledFor,
        public Carbon $attemptedAt,
        public DunningAttemptOutcome $outcome,
        public ?string $failureCode,
    ) {}
}
