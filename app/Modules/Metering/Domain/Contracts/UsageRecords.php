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
     * NOT a date range at the lower end. A report can arrive after the period
     * it belongs to has been invoiced, and a range query would either bill it
     * twice — once in its own period and once in the next — or never,
     * depending on which end of the range somebody wrote. What is unbilled is
     * a fact in the row.
     *
     * The UPPER end is a range, and has to be. Without it a period's invoice
     * carries whatever happened between the period ending and the run starting
     * — and since a run never fires exactly on the boundary, every metered
     * invoice would contain a slice of the next period, labelled with the last
     * one's dates and a tax point earlier than the usage it charges for.
     *
     * The rows are named, not just counted: the caller marks exactly what it
     * billed. Marking by predicate instead would also catch whatever committed
     * between the read and the mark — rows stamped with a document whose lines
     * do not include them, which is money that can never be billed again.
     *
     * That rolling-forward rule is right for an ADDITIVE meter and wrong for
     * the others. A `sum` that arrives late is only delayed — the total comes
     * out right in the end. A `max` or a `last` is not a total: a late reading
     * for May becomes June's peak, and the customer is billed for a high-water
     * mark that June never had, on a fiscal document. Measured: 120 then a
     * late 200 then 50 billed 320 where the right answer was 250.
     *
     * So a non-additive meter is bound at BOTH ends: only readings inside the
     * window count. A late one stays unbilled and is reported by
     * `lateGaugeReadingsFor()`, because the period it belongs to has been
     * invoiced and a fiscal document is corrected with a credit note, never by
     * moving the charge to a month it did not happen in.
     *
     * @return array<string, array{quantity: int, record_ids: list<string>}>
     */
    public function unbilledFor(string $subscriptionId, ?Carbon $from = null, ?Carbon $upTo = null): array;

    /**
     * Non-additive readings that belong to a period already invoiced.
     *
     * They are not billed and not discarded: the charge for a closed period is
     * settled, and putting a May peak on a June invoice would say something
     * false about June. Somebody has to decide whether the earlier document
     * needs correcting, and this is what tells them.
     *
     * @return list<UsageRecord>
     */
    public function lateGaugeReadingsFor(string $subscriptionId, Carbon $windowStart): array;

    /**
     * Mark exactly these records as billed by this document.
     *
     * @param  list<string>  $recordIds
     */
    public function markBilled(array $recordIds, string $documentId): int;

    /**
     * Take a report out of the reckoning, keeping the row.
     *
     * A reporter that sends nanoseconds where it meant milliseconds writes a
     * quantity nothing can price, and the billing run then fails for that
     * subscription every hour for ever — the table is append-only, so without
     * this there is no way back that is not a person with a psql prompt.
     * The row stays and says it was voided and why; deleting it would take the
     * evidence with it.
     */
    public function void(string $recordId, string $reason): void;
}
