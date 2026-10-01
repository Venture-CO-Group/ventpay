<?php

declare(strict_types=1);

namespace App\Modules\Admin\Http\Requests;

/**
 * The steps that carry nothing but `expected_version`: the signing-key
 * reveal, the probe, `awaiting_ventsso`, and `complete`.
 */
final class IntegrationSetupVersionRequest extends IntegrationSetupStepRequest
{
    protected $errorBag = 'wizard';

    /**
     * @return array<string, mixed>
     */
    protected function stepRules(): array
    {
        return [];
    }
}
