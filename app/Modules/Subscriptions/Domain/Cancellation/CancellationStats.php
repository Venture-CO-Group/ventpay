<?php

declare(strict_types=1);

namespace App\Modules\Subscriptions\Domain\Cancellation;

/**
 * The cancellation statistics of the bound tenant and world (ADR 0009):
 * counts per reason code, and per month and plan how many were offered a
 * discount, how many took it, cancelled or walked away. Counts only — the
 * free text is never part of it (no export, no ventOS).
 */
final readonly class CancellationStats
{
    /**
     * @param  array<string, int>  $byReason  reason code (or `none`) => cancellations
     * @param  list<CancellationStatsRow>  $rows
     */
    public function __construct(
        public array $byReason,
        public array $rows,
    ) {}
}
