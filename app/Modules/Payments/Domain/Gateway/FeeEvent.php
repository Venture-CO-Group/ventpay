<?php

declare(strict_types=1);

namespace App\Modules\Payments\Domain\Gateway;

use InvalidArgumentException;
use Ramsey\Uuid\Uuid;

/**
 * Deterministic ids for the provider-fee events (HUMAN-QUEUE #96 c, PR #91
 * review B3).
 *
 * `psp_fee.observed` and `dispute.fee_charged` are re-emitted every time
 * `DatabasePayments::recordSettlement()`/`recordDisputeFee()` runs — a
 * settlement healed on a second pass, a dispute re-synced by every one of
 * its webhooks. `Outbox::recordOnce()`'s own dedupe key keeps that from
 * writing a second `outbox_events` row WHILE the first is still there — but
 * `outbox_events` is pruned after `ventpay.retention.outbox_days` (30 by
 * default), and a dispute's `balance_transactions` answer can still be
 * changing 60-75 days after it opened. Once the original row is gone, the
 * dedupe key protects nothing: `recordOnce()` inserts a brand new row, with
 * a brand new RANDOM id if nothing here fixed one — and the ledger, which
 * dedupes on `source_event_id`, has never seen that id before and books the
 * fee a second time.
 *
 * A deterministic id closes that gap the same way `VoidEvent`/
 * `FinalizedEvent` already do for their own events: the id is the same
 * value no matter how many outbox rows the fee has ever been announced
 * through, so `LedgerPoster`'s own `source_event_id` check recognises it as
 * already booked, permanently — pruning the row that first carried it
 * changes nothing.
 */
final class FeeEvent
{
    public const PSP_FEE_OBSERVED = 'psp_fee.observed';

    public const DISPUTE_FEE_CHARGED = 'dispute.fee_charged';

    /**
     * One namespace per event name, not per (tenant, object) — a single
     * shared namespace would need the event name folded into the hashed
     * string instead, and getting that concatenation wrong once is how a
     * payment's fee id collides with a dispute's. Fixed forever: changing
     * either would let a fee already booked be booked again.
     *
     * @var array<string, string>
     */
    private const NAMESPACES = [
        self::PSP_FEE_OBSERVED => '7a223e49-5389-44d0-bcff-12b49cc90514',
        self::DISPUTE_FEE_CHARGED => '07b143c6-95c1-4e7a-a72c-0d87cbca07ee',
    ];

    public static function idFor(string $name, string $tenantId, string $objectId): string
    {
        $namespace = self::NAMESPACES[$name] ?? null;

        if ($namespace === null) {
            throw new InvalidArgumentException("'{$name}' is not a fee event this class knows an id for.");
        }

        return Uuid::uuid5($namespace, $tenantId.':'.$objectId)->toString();
    }
}
