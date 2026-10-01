<?php

declare(strict_types=1);

namespace App\Modules\Admin\Http\Requests;

/**
 * ADR 0003 §2 step 2: the scope list and the plan allow-list.
 *
 * Shape only — which scopes exist (`ServiceScope`), and which plan ids are
 * this tenant's real ones — is `DatabaseIntegrationSetups`'s and
 * `ServiceClients::register()`'s to check, not a form request's.
 */
final class ChooseIntegrationScopesRequest extends IntegrationSetupStepRequest
{
    protected $errorBag = 'scopes';

    /**
     * @return array<string, mixed>
     */
    protected function stepRules(): array
    {
        return [
            'scopes' => ['required', 'array', 'min:1'],
            'scopes.*' => ['required', 'string'],
            'plan_allow_list' => ['nullable', 'array', 'min:1'],
            'plan_allow_list.*' => ['required', 'string', 'uuid'],
        ];
    }

    /**
     * @return list<string>
     */
    public function scopes(): array
    {
        /** @var list<string> $scopes */
        $scopes = $this->validated('scopes');

        return $scopes;
    }

    /**
     * @return list<string>|null
     */
    public function planAllowList(): ?array
    {
        /** @var list<string>|null $list */
        $list = $this->validated('plan_allow_list');

        return $list;
    }
}
