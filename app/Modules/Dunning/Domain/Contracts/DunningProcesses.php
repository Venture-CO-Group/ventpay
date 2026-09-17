<?php

declare(strict_types=1);

namespace App\Modules\Dunning\Domain\Contracts;

use App\Modules\Dunning\Domain\DunningProcess;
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
     * @return list<DunningProcess> processes whose next attempt is due
     */
    public function due(Carbon $moment): array;

    /**
     * Record what one scheduled attempt did, and schedule the next — or end
     * the process when the schedule has run out.
     */
    public function recordAttempt(
        string $processId,
        string $outcome,
        ?string $failureCode = null,
        ?string $paymentId = null,
    ): void;
}
