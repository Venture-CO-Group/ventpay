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
     * `service_clients.client_id` is `VARCHAR(191)`, but this is a BASE, not
     * the final value (packet 2 review round 2): `DatabaseIntegrationSetups::
     * registerClientWithFreshId()` may append `-2`, `-3`, … up to
     * `CLIENT_ID_SUFFIX_LIMIT` (50) on a collision with a revoked row, and
     * the suffixed id still has to fit the column. 191 minus a margin for
     * that suffix (`-50` is 3 characters; 4 is kept for headroom).
     */
    private const CLIENT_ID_MAX_LENGTH = 187;

    /**
     * @return array<string, mixed>
     */
    protected function stepRules(): array
    {
        return [
            'client_id' => ['required', 'string', 'min:1', 'max:'.self::CLIENT_ID_MAX_LENGTH],
        ];
    }

    public function clientId(): string
    {
        return trim((string) $this->validated('client_id'));
    }
}
