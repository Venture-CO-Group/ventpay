<?php

declare(strict_types=1);

namespace App\Modules\Metering\Domain\Contracts;

use App\Modules\Metering\Domain\UsageRecord;
use Illuminate\Support\Carbon;

/**
 * What a customer used, and what has not been billed yet (specifikáció 3.4).
 */
interface UsageRecords
{
    /**
     * Define a meter. Idempotent on the key.
     */
    public function defineMeter(string $key, string $unit, string $aggregation = 'sum'): void;

    /**
     * Record a report. The same reference twice returns the first record.
     *
     * @param  string  $reference  the reporter's own name for this batch
     */
    public function record(
        string $subscriptionId,
        string $meterKey,
        int $quantity,
        Carbon $occurredAt,
        string $reference,
    ): UsageRecord;

    /**
     * Usage this subscription has not been billed for, per meter.
     *
     * NOT a date range. A report can arrive after the period it belongs to has
     * been invoiced, and a range query would either bill it twice — once in
     * its own period and once in the next — or never, depending on which end
     * of the range somebody wrote. What is unbilled is a fact in the row.
     *
     * @return array<string, int> meter key → aggregated quantity
     */
    public function unbilledFor(string $subscriptionId): array;

    /**
     * Mark what a document billed, so the next run does not bill it again.
     *
     * @param  list<string>  $meterKeys
     */
    public function markBilled(string $subscriptionId, array $meterKeys, string $documentId): int;
}
