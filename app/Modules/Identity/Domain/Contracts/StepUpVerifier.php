<?php

declare(strict_types=1);

namespace App\Modules\Identity\Domain\Contracts;

use App\Modules\Identity\Domain\StepUpBinding;
use App\Modules\Identity\Domain\StepUpChallenge;
use App\Modules\Identity\Domain\StepUpEvidence;
use App\Modules\Identity\Domain\StepUpUnavailable;

/**
 * The ventSSO step-up, consumed as a resource server (ADR 0005): ventPay has
 * no second factor of its own and never builds one (8th prohibition).
 *
 * FAIL-CLOSED. The consumer of this contract re-checks whatever comes back —
 * subject, `auth_time`, `amr`, `acr` — so an implementation that is wrong
 * cannot open the door on its own.
 */
interface StepUpVerifier
{
    /**
     * The evidence of a completed, still unused challenge bound to exactly
     * this request, or null when there is none.
     *
     * @throws StepUpUnavailable when ventSSO does not offer a step-up
     */
    public function evidenceFor(StepUpBinding $binding): ?StepUpEvidence;

    /**
     * Opens (or finds the still open) challenge for exactly this request: the
     * person completes it at ventSSO, then sends the SAME request again with
     * the same Idempotency-Key.
     *
     * @throws StepUpUnavailable when ventSSO does not offer a step-up
     */
    public function challenge(StepUpBinding $binding): StepUpChallenge;

    /**
     * Spends the challenge: one step-up lets exactly one request through.
     * Called BEFORE the operation runs, once everything that can refuse it
     * short of the Domain has held: the evidence is claimed first, so it cannot
     * be used again while the money is moving. An implementation that cannot
     * claim it throws, and the operation is refused (fail-closed).
     */
    public function consume(StepUpBinding $binding): void;
}
