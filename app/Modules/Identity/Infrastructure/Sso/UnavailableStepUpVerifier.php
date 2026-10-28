<?php

declare(strict_types=1);

namespace App\Modules\Identity\Infrastructure\Sso;

use App\Modules\Identity\Domain\Contracts\StepUpVerifier;
use App\Modules\Identity\Domain\StepUpBinding;
use App\Modules\Identity\Domain\StepUpChallenge;
use App\Modules\Identity\Domain\StepUpEvidence;
use App\Modules\Identity\Domain\StepUpUnavailable;

/**
 * The verifier with the step-up switched off (`VENTPAY_STEP_UP_ENABLED=false`):
 * it refuses, always. There is no local mechanism behind it and no emergency
 * path (owner decision D11) — an admin money action above the threshold is
 * then impossible for everybody. A switch that can only CLOSE the door.
 *
 * The working verifier is `DatabaseStepUpVerifier` (ventSSO v1.6.1 step-up,
 * HUMAN-QUEUE #125, owner decision D8 of 2026-10-28).
 */
final class UnavailableStepUpVerifier implements StepUpVerifier
{
    public function evidenceFor(StepUpBinding $binding): ?StepUpEvidence
    {
        throw new StepUpUnavailable('The step-up is switched off (VENTPAY_STEP_UP_ENABLED=false).');
    }

    public function challenge(StepUpBinding $binding): StepUpChallenge
    {
        throw new StepUpUnavailable('The step-up is switched off (VENTPAY_STEP_UP_ENABLED=false).');
    }

    public function consume(StepUpBinding $binding): void
    {
        throw new StepUpUnavailable('The step-up is switched off (VENTPAY_STEP_UP_ENABLED=false).');
    }
}
