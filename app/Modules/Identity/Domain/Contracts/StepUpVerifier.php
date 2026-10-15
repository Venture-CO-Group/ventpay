<?php

declare(strict_types=1);

namespace App\Modules\Identity\Domain\Contracts;

use App\Modules\Identity\Domain\StepUpBinding;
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
     * Spends the challenge: one step-up lets exactly one request through.
     * Called only after the operation it was for has succeeded — a refusal
     * before the money moves leaves it, and the Idempotency-Key, usable.
     */
    public function consume(StepUpBinding $binding): void;
}
