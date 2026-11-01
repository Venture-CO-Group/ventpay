<?php

declare(strict_types=1);

namespace App\Modules\Payments\Infrastructure;

use App\Modules\Payments\Domain\Contracts\GatewayProviders;
use App\Modules\Platform\Domain\Contracts\TenantContext;
use Illuminate\Contracts\Config\Repository;
use Illuminate\Contracts\Container\Container;
use Illuminate\Database\DatabaseManager;
use RuntimeException;

/**
 * The one reader of `ventpay.payments.driver` (owner decision, 2026-11-01).
 *
 * A tenant's choice lives on its gateway accounts: the ACTIVE one of the bound
 * world names the provider. No active account is the old behaviour — the
 * configured driver — so a deployment that never activates anything behaves
 * exactly as it did before per-tenant choice existed.
 *
 * Credentials stay one set per provider per deployment, from the environment
 * (HUMAN-QUEUE #22): choosing a provider here chooses WHICH of the
 * deployment's credentials the tenant's money goes through, never a secret of
 * its own.
 */
final readonly class DatabaseGatewayProviders implements GatewayProviders
{
    public function __construct(
        private Repository $config,
        private DatabaseManager $database,
        private TenantContext $tenants,
        private Container $container,
    ) {}

    public function configured(): string
    {
        $driver = $this->config->get('ventpay.payments.driver', 'null');

        return is_string($driver) && $driver !== '' ? $driver : 'null';
    }

    public function active(): string
    {
        if (! $this->tenants->has()) {
            return $this->configured();
        }

        // The bound world's active account (ADR 0004 §11): choosing Elavon for
        // the live world says nothing about where test charges go.
        $provider = $this->database->connection()->table('gateway_accounts')
            ->where('livemode', $this->tenants->mode()->isLive())
            ->where('active', true)
            ->value('provider');

        return is_string($provider) && $provider !== '' ? $provider : $this->configured();
    }

    public function ofReference(string $reference): string
    {
        if ($reference === '' || ! $this->tenants->has()) {
            return $this->active();
        }

        // The register has no tenant policy (it is how a webhook finds the
        // tenant), so the tenant is named here. Two providers claiming one
        // reference for one tenant would be two providers inventing the same
        // id; the newest claim wins, and the claim order is the register's.
        $provider = $this->database->connection()->table('gateway_object_owners')
            ->where('tenant_id', $this->tenants->id())
            ->where('object_reference', $reference)
            ->orderByDesc('created_at')
            ->value('provider');

        // A claim made while the deployment ran on the Null driver names no
        // real gateway: such objects were always asked of the active one.
        return is_string($provider) && $provider !== '' && $provider !== 'null' ? $provider : $this->active();
    }

    public function acceptsEventsFrom(string $provider): bool
    {
        if ($provider === 'null' || ! array_key_exists($provider, GatewayFactory::ADAPTERS)) {
            return false;
        }

        if ($provider === $this->configured()) {
            return true;
        }

        // Another adapter only when (1) some tenant already has objects with
        // it — the owner register is the one unscoped record of that, and a
        // stale secret on a deployment nobody charges through it names none —
        // and (2) the deployment can actually build it: a credential, and the
        // live switch or a test-mode credential (the factory's own gate). The
        // event still finds its tenant only through that register, and every
        // sync goes through the tenant's account gate.
        $used = $this->database->connection()->table('gateway_object_owners')->where('provider', $provider)->exists();

        if (! $used) {
            return false;
        }

        try {
            $this->container->make(GatewayFactory::class)->make($provider);

            return true;
        } catch (RuntimeException) {
            return false;
        }
    }
}
