<?php

declare(strict_types=1);

namespace App\Modules\Admin\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

/**
 * The one field every step after the first carries: the version the caller
 * believes the setup is at (ADR 0003 §2) — optimistic concurrency, checked
 * by `IntegrationSetups` itself and never by this request.
 */
abstract class IntegrationSetupStepRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'expected_version' => ['required', 'integer', 'min:1'],
            ...$this->stepRules(),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    abstract protected function stepRules(): array;

    public function expectedVersion(): int
    {
        return (int) $this->validated('expected_version');
    }
}
