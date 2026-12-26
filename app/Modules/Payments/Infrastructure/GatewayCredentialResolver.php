<?php

declare(strict_types=1);

namespace App\Modules\Payments\Infrastructure;

use App\Modules\Platform\Domain\Contracts\SecretSealer;
use App\Modules\Platform\Domain\Contracts\TenantContext;
use App\Modules\Platform\Domain\Secrets\CredentialUnavailable;
use App\Modules\Platform\Domain\Secrets\SealRefused;
use App\Modules\Platform\Domain\Secrets\Secret;
use App\Modules\Platform\Domain\Secrets\SecretBinding;
use Illuminate\Database\DatabaseManager;

/**
 * Which credential a provider call of the bound tenant and world goes out with
 * (ADR 0014 6.): the stored, sealed one when the account has it; the
 * deployment's environment key only for an account that NEVER stored one;
 * and nothing — fail closed — for an account whose stored key will not open or
 * was removed. Read per call, never memoised: a worker outlives a key change.
 */
final class GatewayCredentialResolver
{
    public function __construct(
        private readonly DatabaseManager $database,
        private readonly TenantContext $tenants,
        private readonly SecretSealer $sealer,
    ) {}

    /**
     * @return ?Secret null: the environment key applies (no tenant bound, no account on record, or an account that never stored a key)
     *
     * @throws CredentialUnavailable
     */
    public function stored(string $provider, string $slot = 'api_key'): ?Secret
    {
        if (! $this->tenants->has()) {
            return null;
        }

        $tenantId = $this->tenants->id();
        $world = $this->tenants->mode();

        $row = $this->database->connection()->table('gateway_accounts as a')
            ->leftJoin('gateway_account_secrets as s', function ($join) use ($slot): void {
                $join->on('s.account_id', '=', 'a.id')->on('s.tenant_id', '=', 'a.tenant_id')->on('s.livemode', '=', 'a.livemode')->where('s.slot', '=', $slot);
            })
            ->where('a.tenant_id', $tenantId)
            ->where('a.provider', $provider)
            ->where('a.livemode', $world->isLive())
            ->first(['a.id as account_id', 'a.credential_source', 's.sealed']);

        if ($row === null) {
            return null;
        }

        if ($row->sealed === null) {
            return (string) $row->credential_source === 'kms' ? throw CredentialUnavailable::removed() : null;
        }

        try {
            return $this->sealer->open((string) $row->sealed, new SecretBinding($tenantId, $world, SecretBinding::GATEWAY, (string) $row->account_id, $slot));
        } catch (SealRefused) {
            throw CredentialUnavailable::notOpenable();
        }
    }

    /** Whether the bound test world's account holds a stored TEST key (no unsealing): that alone may run the adapter with the live switch off. */
    public function holdsTestKey(string $provider, string $slot = 'api_key'): bool
    {
        if (! $this->tenants->has() || $this->tenants->mode()->isLive()) {
            return false;
        }

        return $this->database->connection()->table('gateway_account_secrets as s')
            ->join('gateway_accounts as a', fn ($join) => $join->on('a.id', '=', 's.account_id'))
            ->where('s.tenant_id', $this->tenants->id())
            ->where('s.livemode', false)
            ->where('s.key_mode', 'test')
            ->where('s.slot', $slot)
            ->where('a.provider', $provider)
            ->exists();
    }
}
