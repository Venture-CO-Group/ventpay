<?php

declare(strict_types=1);

namespace App\Modules\Admin\Http\Requests;

/**
 * ADR 0003 §2 step 4: the `client_id` for the new `service_clients` row.
 */
final class RegisterIntegrationClientRequest extends IntegrationSetupStepRequest
{
    protected $errorBag = 'client';

    /**
     * @return array<string, mixed>
     */
    protected function stepRules(): array
    {
        return [
            'client_id' => ['required', 'string', 'min:1', 'max:191'],
        ];
    }

    public function clientId(): string
    {
        return trim((string) $this->validated('client_id'));
    }
}
