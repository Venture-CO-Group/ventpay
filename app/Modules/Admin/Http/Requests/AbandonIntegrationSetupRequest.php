<?php

declare(strict_types=1);

namespace App\Modules\Admin\Http\Requests;

use Illuminate\Contracts\Validation\Validator;
use Illuminate\Validation\ValidationException;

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

    /**
     * Never flashed back to the session on a validation failure (NIT, packet
     * 2 review): the reason is free text that may name a customer, and a
     * copy sitting in the session's old-input store is one more place for it
     * to linger beyond the row it is meant to live and die with.
     *
     * `$dontFlash` is the EXCEPTION HANDLER'S own property, global across
     * every form in the app — setting it here would do nothing (it lives on
     * `Handler`, not on `FormRequest`) and setting it globally would also
     * silence `DunningOverrideRequest`'s and `ConnectorWriteRequest`'s own
     * `reason` fields, which ARE meant to come back to the form. This
     * overrides the redirect for THIS request only.
     */
    protected function failedValidation(Validator $validator): void
    {
        $response = redirect($this->getRedirectUrl())
            ->withInput($this->except('reason'))
            ->withErrors($validator->errors(), $this->errorBag);

        throw new ValidationException($validator, $response);
    }
}
