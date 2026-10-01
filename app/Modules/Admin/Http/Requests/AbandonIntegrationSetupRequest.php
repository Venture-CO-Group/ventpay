<?php

declare(strict_types=1);

namespace App\Modules\Admin\Http\Requests;

/**
 * A reason is mandatory (ADR 0003 §2) — kept on the setup row itself
 * (HUMAN-QUEUE #72), never in the audit trail.
 */
final class AbandonIntegrationSetupRequest extends IntegrationSetupStepRequest
{
    protected $errorBag = 'abandon';

    /**
     * @return array<string, mixed>
     */
    protected function stepRules(): array
    {
        return [
            'reason' => ['required', 'string', 'min:10', 'max:500'],
        ];
    }

    public function reason(): string
    {
        return trim((string) $this->validated('reason'));
    }
}
