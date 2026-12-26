<?php

declare(strict_types=1);

namespace App\Modules\Payments\Infrastructure;

use App\Modules\Payments\Domain\Contracts\GatewayConnectionTest;
use App\Modules\Payments\Domain\Contracts\GatewayCredentials;
use App\Modules\Payments\Infrastructure\Stripe\StripeCredentialPolicy;
use App\Modules\Platform\Domain\ConnectionOutcome;
use App\Modules\Platform\Domain\Contracts\AuditLog;
use App\Modules\Platform\Domain\Contracts\Authorization;
use App\Modules\Platform\Domain\Contracts\CurrentActor;
use App\Modules\Platform\Domain\Contracts\Reasons;
use App\Modules\Platform\Domain\Contracts\SecretSealer;
use App\Modules\Platform\Domain\Contracts\TenantContext;
use App\Modules\Platform\Domain\Secrets\CredentialRejected;
use App\Modules\Platform\Domain\Secrets\CredentialStatus;
use App\Modules\Platform\Domain\Secrets\SealRefused;
use App\Modules\Platform\Domain\Secrets\Secret;
use App\Modules\Platform\Domain\Secrets\SecretBinding;
use Illuminate\Contracts\Container\Container;
use Illuminate\Database\DatabaseManager;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Date;
use Illuminate\Support\Str;
use InvalidArgumentException;

/**
 * The owner's write of a gateway key (ADR 0014 7., 8.), in one order: the role,
 * the account (this tenant, this world), the ring, the provider's rules and
 * identity read with the candidate, and only then the write — sealed, the
 * account's source and the audit line in one transaction, then the connection
 * test with the stored key. A refusal is audited as a code; no line, log or
 * exception ever carries the value.
 */
final readonly class DatabaseGatewayCredentials implements GatewayCredentials
{
    /** Providers that accept a per-tenant key from the admin. The others stay on the environment (BACKLOG). */
    private const POLICIES = ['stripe' => StripeCredentialPolicy::class];

    public function __construct(
        private DatabaseManager $database,
        private Authorization $authorization,
        private AuditLog $audit,
        private CurrentActor $actors,
        private TenantContext $tenants,
        private Reasons $reasons,
        private SecretSealer $sealer,
        private Container $container,
        private GatewayConnectionTest $connectionTest,
    ) {}

    public function replace(string $accountId, string $slot, Secret $secret, string $reason): ConnectionOutcome
    {
        $this->authorization->require('owner', 'gateway_credential.replace');

        $reason = trim($reason);

        if ($reason === '') {
            throw new InvalidArgumentException('Changing a credential needs a reason.');
        }

        if ($slot !== self::API_KEY) {
            throw new InvalidArgumentException('A gateway account has no such credential slot.');
        }

        $account = $this->account($accountId);
        $world = $this->tenants->mode();

        try {
            if (! $this->sealer->available()) {
                throw new CredentialRejected(CredentialRejected::SEALER_UNAVAILABLE);
            }

            $policy = self::POLICIES[(string) $account->provider] ?? throw new CredentialRejected(CredentialRejected::PROVIDER_UNSUPPORTED);
            $this->container->make($policy)->check($secret, $world, (string) $account->external_account_id);
        } catch (CredentialRejected $rejected) {
            $this->audit->record(
                action: 'connector_secret.rejected',
                resourceType: 'gateway_account',
                resourceId: $accountId,
                actor: $this->actors->actor(),
                changes: ['slot' => $slot, 'reason' => $rejected->reason, 'world' => $world->value, 'provider' => (string) $account->provider],
            );

            throw $rejected;
        }

        $binding = new SecretBinding($this->tenants->id(), $world, SecretBinding::GATEWAY, $accountId, $slot);

        try {
            $sealed = $this->sealer->seal($secret, $binding);
        } catch (SealRefused) {
            // A ring that reads as usable but will not seal: a rejection like any other, audited without a value.
            $this->audit->record(
                action: 'connector_secret.rejected',
                resourceType: 'gateway_account',
                resourceId: $accountId,
                actor: $this->actors->actor(),
                changes: ['slot' => $slot, 'reason' => CredentialRejected::SEALER_UNAVAILABLE, 'world' => $world->value, 'provider' => (string) $account->provider],
            );

            throw new CredentialRejected(CredentialRejected::SEALER_UNAVAILABLE);
        }

        $kid = (string) $this->sealer->keyIdOf($sealed);

        $this->database->connection()->transaction(function () use ($accountId, $slot, $sealed, $kid, $reason, $world, $account): void {
            $locked = $this->database->connection()->table('gateway_accounts')->where('id', $accountId)
                ->where('tenant_id', $this->tenants->id())->where('livemode', $world->isLive())->lockForUpdate()->first(['credential_source']);
            $now = Date::now();
            $actor = $this->actors->actor();
            $values = [
                'sealed' => $sealed, 'kid' => $kid, 'key_mode' => $world->value, 'set_by_sub' => $actor->id, 'set_at' => $now, 'updated_at' => $now,
            ];

            $updated = $this->secrets()->where('account_id', $accountId)->where('slot', $slot)->update($values);

            if ($updated === 0) {
                $this->secrets()->insert($values + [
                    'id' => (string) Str::uuid(), 'tenant_id' => $this->tenants->id(), 'livemode' => $world->isLive(),
                    'account_id' => $accountId, 'slot' => $slot, 'created_at' => $now,
                ]);
            }

            $this->database->connection()->table('gateway_accounts')->where('id', $accountId)->update(['credential_source' => 'kms', 'updated_at' => $now]);

            $this->audit->record(
                action: 'connector_secret.replaced',
                resourceType: 'gateway_account',
                resourceId: $accountId,
                actor: $actor,
                changes: [
                    'slot' => $slot, 'key_mode' => $world->value, 'kid' => $kid,
                    'previous_source' => (string) $locked?->credential_source,
                    'reason_ref' => $this->reasons->store('gateway_account', $accountId, 'connector_secret.replaced', $reason),
                    'world' => $world->value, 'provider' => (string) $account->provider,
                ],
            );
        });

        return $this->connectionTest->run($accountId);
    }

    public function remove(string $accountId, string $reason): void
    {
        $this->authorization->require('owner', 'gateway_credential.remove');

        $reason = trim($reason);

        if ($reason === '') {
            throw new InvalidArgumentException('Removing a credential needs a reason.');
        }

        $account = $this->account($accountId);
        $world = $this->tenants->mode();

        $this->database->connection()->transaction(function () use ($accountId, $reason, $world, $account): void {
            $row = $this->secrets()->where('account_id', $accountId)->where('slot', self::API_KEY)->lockForUpdate()->first(['id', 'kid', 'key_mode']);

            if ($row === null) {
                return;
            }

            $this->secrets()->where('id', $row->id)->delete();
            $this->database->connection()->table('gateway_accounts')->where('id', $accountId)->update(['credential_source' => 'kms', 'updated_at' => Date::now()]);

            $this->audit->record(
                action: 'connector_secret.removed',
                resourceType: 'gateway_account',
                resourceId: $accountId,
                actor: $this->actors->actor(),
                changes: [
                    'slot' => self::API_KEY, 'key_mode' => (string) $row->key_mode, 'kid' => (string) $row->kid, 'previous_source' => 'kms',
                    'reason_ref' => $this->reasons->store('gateway_account', $accountId, 'connector_secret.removed', $reason),
                    'world' => $world->value, 'provider' => (string) $account->provider,
                ],
            );
        });
    }

    public function statuses(): array
    {
        $rows = $this->database->connection()->table('gateway_accounts as a')
            ->leftJoin('gateway_account_secrets as s', function ($join): void {
                $join->on('s.account_id', '=', 'a.id')->on('s.tenant_id', '=', 'a.tenant_id')->on('s.livemode', '=', 'a.livemode');
            })
            ->where('a.tenant_id', $this->tenants->id())
            ->get(['a.id', 'a.credential_source', 's.set_at', 's.set_by_sub', 's.id as secret_id']);

        $out = [];

        foreach ($rows as $row) {
            $out[(string) $row->id] = new CredentialStatus(
                source: (string) $row->credential_source,
                set: $row->secret_id !== null,
                setAt: $row->set_at === null ? null : Carbon::parse((string) $row->set_at),
                setBy: $row->set_by_sub === null ? null : (string) $row->set_by_sub,
            );
        }

        return $out;
    }

    /** The bound world's account of this tenant — another tenant's or the other world's does not exist here. */
    private function account(string $accountId): object
    {
        return $this->database->connection()->table('gateway_accounts')
            ->where('id', $accountId)
            ->where('tenant_id', $this->tenants->id())
            ->where('livemode', $this->tenants->mode()->isLive())
            ->first(['id', 'provider', 'external_account_id', 'credential_source'])
            ?? throw new InvalidArgumentException("No gateway account {$accountId} in this tenant and world.");
    }

    private function secrets(): Builder
    {
        return $this->database->connection()->table('gateway_account_secrets')->where('tenant_id', $this->tenants->id());
    }
}
