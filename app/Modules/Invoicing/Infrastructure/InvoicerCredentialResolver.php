<?php

declare(strict_types=1);

namespace App\Modules\Invoicing\Infrastructure;

use App\Modules\Platform\Domain\Contracts\SecretSealer;
use App\Modules\Platform\Domain\Contracts\TenantContext;
use App\Modules\Platform\Domain\Secrets\CredentialUnavailable;
use App\Modules\Platform\Domain\Secrets\SealRefused;
use App\Modules\Platform\Domain\Secrets\Secret;
use App\Modules\Platform\Domain\Secrets\SecretBinding;
use Illuminate\Database\DatabaseManager;

/**
 * The agent key of the bound world's ACTIVE invoicer account (ADR 0014 6.): the
 * stored, sealed one; the environment's only for an account that never stored
 * one; nothing — fail closed — for one whose stored key will not open or was
 * removed. Read per call.
 */
final class InvoicerCredentialResolver
{
    public function __construct(
        private readonly DatabaseManager $database,
        private readonly TenantContext $tenants,
        private readonly SecretSealer $sealer,
    ) {}

    /**
     * @return ?Secret null: the environment key applies
     *
     * @throws CredentialUnavailable
     */
    public function stored(string $slot = 'agent_key'): ?Secret
    {
        if (! $this->tenants->has()) {
            return null;
        }

        $tenantId = $this->tenants->id();
        $world = $this->tenants->mode();

        $row = $this->database->connection()->table('invoicer_accounts as a')
            ->leftJoin('invoicer_account_secrets as s', function ($join) use ($slot): void {
                $join->on('s.account_id', '=', 'a.id')->on('s.tenant_id', '=', 'a.tenant_id')->on('s.livemode', '=', 'a.livemode')->where('s.slot', '=', $slot);
            })
            ->where('a.tenant_id', $tenantId)
            ->where('a.livemode', $world->isLive())
            ->where('a.active', true)
            ->where('a.provider', 'szamlazz')
            ->first(['a.id as account_id', 'a.credential_source', 's.sealed']);

        if ($row === null) {
            return null;
        }

        if ($row->sealed === null) {
            return (string) $row->credential_source === 'kms' ? throw CredentialUnavailable::removed() : null;
        }

        try {
            return $this->sealer->open((string) $row->sealed, new SecretBinding($tenantId, $world, SecretBinding::INVOICER, (string) $row->account_id, $slot));
        } catch (SealRefused) {
            throw CredentialUnavailable::notOpenable();
        }
    }

    /** Whether the bound TEST world's active account holds a stored key (no unsealing): that alone makes the world issue through szamlazz. */
    public function holdsTestKey(): bool
    {
        if (! $this->tenants->has() || $this->tenants->mode()->isLive()) {
            return false;
        }

        return $this->database->connection()->table('invoicer_account_secrets as s')
            ->join('invoicer_accounts as a', 'a.id', '=', 's.account_id')
            ->where('s.tenant_id', $this->tenants->id())
            ->where('s.livemode', false)
            ->where('s.slot', 'agent_key')
            ->where('a.active', true)
            ->where('a.provider', 'szamlazz')
            ->exists();
    }
}
