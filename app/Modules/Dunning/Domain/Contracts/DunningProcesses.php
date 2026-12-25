<?php

declare(strict_types=1);

namespace App\Modules\Dunning\Domain\Contracts;

use App\Modules\Dunning\Domain\DunningAttemptInFlight;
use App\Modules\Dunning\Domain\DunningClaim;
use App\Modules\Dunning\Domain\DunningNotOverridable;
use App\Modules\Dunning\Domain\DunningProcess;
use App\Modules\Dunning\Domain\DunningProcessNotFound;
use App\Modules\Dunning\Domain\DunningTooSoon;
use Illuminate\Support\Carbon;

/**
 * Asking again for money that did not arrive (specifikáció 15).
 *
 * The module's whole surface is four verbs, and the shape is deliberate: a
 * failure and a success are FACTS reported to it, while running the schedule
 * is something done to it. Nothing here decides whether to charge — that is
 * Payments — and nothing here decides what a customer may still use, which is
 * Entitlements reading the subscription's state.
 */
interface DunningProcesses
{
    /**
     * A payment for this document failed.
     *
     * Opens a process or advances the one that exists. Idempotent by the
     * document: the same failure arriving twice must not produce two schedules
     * against one invoice.
     */
    public function recordFailure(
        string $billingDocumentId,
        string $customerId,
        ?string $failureCode,
        /** Which payment failed — the card to take off file, when it comes to that. */
        ?string $paymentId = null,
    ): ?DunningProcess;

    /** The document was paid — by a retry, by the customer, by anybody. */
    public function recordPayment(string $billingDocumentId): void;

    /**
     * The document stopped being owed without being paid: voided, or written
     * off.
     *
     * Kept apart from recordPayment() because the difference is the whole
     * point of having separate closing states. A voided invoice is not a
     * recovery — nobody paid it — and a written-off one is a loss. Reported as
     * recoveries they would flatter every collection figure the business
     * looks at.
     */
    public function recordNoLongerOwed(string $billingDocumentId, string $reason): void;

    /**
     * @return list<DunningProcess> processes whose next attempt is due
     */
    public function due(Carbon $moment): array;

    /**
     * An administrator moves the next attempt (the override, specifikáció
     * 20.1). The charge itself stays with the scheduled run and its claim.
     * Active processes only; refused while an attempt is in flight.
     *
     *
     * @return Carbon the moment actually set — off the weekend where the tenant only charges on business days
     *
     * @throws DunningProcessNotFound
     * @throws DunningNotOverridable
     * @throws DunningAttemptInFlight
     * @throws DunningTooSoon
     */
    public function reschedule(string $processId, Carbon $at, string $reason): Carbon;

    /**
     * An administrator ends the chase, with our reason. Active or awaiting
     * the customer; refused while an attempt is in flight.
     *
     * @throws DunningProcessNotFound
     * @throws DunningNotOverridable
     * @throws DunningAttemptInFlight
     */
    public function stopByAdmin(string $processId, string $reason): void;

    /**
     * The customer saved a new card through the hosted card update link
     * (M7.6): the subscription's processes waiting on the customer resume,
     * and active ones are asked no later than today's next pass — on the
     * tenant's charging days. A process with an attempt in flight is left
     * alone. Audited per process.
     *
     * @return int how many processes were moved
     */
    public function resumeAfterCardUpdate(string $subscriptionId): int;

    /**
     * Claim the process's due moment before the card is asked. Null when
     * another pass holds a live claim, or the process is no longer due at
     * that moment — the caller does nothing.
     */
    public function claim(string $processId, Carbon $scheduledFor): ?DunningClaim;

    /**
     * Give a claim back without recording an attempt — the pass failed
     * before the card was asked. Only THAT claim: the moment, and when it was
     * taken, so a pass that stalled past its lease cannot release another's.
     */
    public function releaseClaim(string $processId, Carbon $scheduledFor, ?Carbon $claimedAt = null): void;

    /**
     * Record what one scheduled attempt did, and schedule the next — or end
     * the process when the schedule has run out. Releases the claim for
     * `$scheduledFor`; a call without one leaves any claim alone.
     *
     * @return bool whether THIS call wrote the attempt — false when it stood
     *              down (the moment was already recorded, the process is no
     *              longer active), so a caller counts only what it recorded
     */
    public function recordAttempt(
        string $processId,
        string $outcome,
        ?string $failureCode = null,
        ?string $paymentId = null,
        // The moment the caller saw the process due. A pass whose moment is
        // already recorded stands down. NULL means no guard at all — a caller
        // outside the scheduled run (an admin override) passes it knowingly.
        ?Carbon $scheduledFor = null,
    ): bool;
}
