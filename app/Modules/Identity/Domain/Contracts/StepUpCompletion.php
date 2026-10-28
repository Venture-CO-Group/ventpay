<?php

declare(strict_types=1);

namespace App\Modules\Identity\Domain\Contracts;

use App\Modules\Identity\Domain\StepUpEvidence;
use App\Modules\Identity\Domain\StepUpRejected;

/**
 * The other half of the step-up (ADR 0005): the browser came back from
 * ventSSO, the ID token was verified, and the evidence it carries is written
 * onto the challenge — or refused.
 *
 * Every method answers inside the bound tenant and world (row level
 * security): another tenant's challenge does not exist here.
 */
interface StepUpCompletion
{
    /** True when `$challengeId` is open, unexpired and was opened for `$subject`. */
    public function isOpenFor(string $challengeId, string $subject): bool;

    /**
     * Records the evidence on the challenge. Checks it the way the operation
     * will check it again (subject, freshness, second factor, `acr`): a
     * challenge is never marked satisfied by evidence that would not pass.
     *
     * @throws StepUpRejected with the audit cause (`subject_mismatch`, `auth_time_stale`, `amr_missing`, `acr_mismatch`, `not_open`)
     */
    public function satisfy(string $challengeId, string $subject, StepUpEvidence $evidence): void;
}
