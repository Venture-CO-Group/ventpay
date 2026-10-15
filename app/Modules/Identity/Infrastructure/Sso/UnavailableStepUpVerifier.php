<?php

declare(strict_types=1);

namespace App\Modules\Identity\Infrastructure\Sso;

use App\Modules\Identity\Domain\Contracts\StepUpVerifier;
use App\Modules\Identity\Domain\StepUpBinding;
use App\Modules\Identity\Domain\StepUpEvidence;
use App\Modules\Identity\Domain\StepUpUnavailable;

/**
 * The only step-up verifier there is until ventSSO offers one
 * (`ventsso/docs/handoff/ventpay-step-up.md`, HUMAN-QUEUE #125): it refuses,
 * always. There is no local mechanism behind it and no emergency path (owner
 * decision D11) — an admin money action above the threshold waits for ventSSO.
 *
 * TODO ventSSO: replace with the verifier that completes the `max_age=0` /
 * `acr_values` flow and reads `auth_time` and `amr` from the ID token.
 */
final class UnavailableStepUpVerifier implements StepUpVerifier
{
    public function evidenceFor(StepUpBinding $binding): ?StepUpEvidence
    {
        throw new StepUpUnavailable('ventSSO does not offer a step-up yet (HUMAN-QUEUE #125).');
    }

    public function consume(StepUpBinding $binding): void
    {
        throw new StepUpUnavailable('ventSSO does not offer a step-up yet (HUMAN-QUEUE #125).');
    }
}
