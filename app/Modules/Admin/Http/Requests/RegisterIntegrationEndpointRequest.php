<?php

declare(strict_types=1);

namespace App\Modules\Admin\Http\Requests;

/**
 * ADR 0003 §2 step 5: the webhook endpoint's URL and events.
 */
final class RegisterIntegrationEndpointRequest extends IntegrationSetupStepRequest
{
    protected $errorBag = 'endpoint';

    /**
     * @return array<string, mixed>
     */
    protected function stepRules(): array
    {
        return [
            'url' => ['required', 'string', 'max:500'],
            'event_names' => ['required', 'array', 'min:1'],
            'event_names.*' => ['required', 'string'],
            'description' => ['nullable', 'string', 'max:190'],
        ];
    }

    public function url(): string
    {
        return trim((string) $this->validated('url'));
    }

    /**
     * @return list<string>
     */
    public function eventNames(): array
    {
        /** @var list<string> $names */
        $names = $this->validated('event_names');

        return $names;
    }

    public function description(): ?string
    {
        $description = $this->validated('description');

        return $description === null ? null : (string) $description;
    }
}
