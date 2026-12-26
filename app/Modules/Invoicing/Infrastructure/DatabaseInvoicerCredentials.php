<?php

declare(strict_types=1);

namespace App\Modules\Invoicing\Infrastructure;

use App\Modules\Invoicing\Domain\Contracts\InvoicerConnectionTest;
use App\Modules\Invoicing\Domain\Contracts\InvoicerCredentials;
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
use Illuminate\Database\DatabaseManager;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\Date;
use Illuminate\Support\Str;
use InvalidArgumentException;

/**
 * The owner's write of a Számlázz.hu agent key (ADR 0014 7., 8.): role, account
 * (this tenant, this world), ring, the world's switch and the key's shape — and
 * then the sealed write with its audit line. There is no probe of the provider:
 * a Számlázz.hu key carries no test/live marker and no identity read, so the
 * guards are INVOICING_LIVE, the per-world slot and the audit (owner decision,
 * 2026-12-26). The connection test then runs for the active account.
 */
final readonly class DatabaseInvoicerCredentials implements InvoicerCredentials
{
    private const PROVIDER = 'szamlazz';

    private const MAX_LENGTH = 200;

    public function __construct(
        private DatabaseManager $database,
        private Authorization $authorization,
        private AuditLog $audit,
        private CurrentActor $actors,
        private TenantContext $tenants,
        private Reasons $reasons,
        private SecretSealer $sealer,
        private InvoicerConnectionTest $connectionTest,
    ) {}

    public function replace(string $accountId, string $slot, Secret $secret, string $reason): ConnectionOutcome
    {
        $this->authorization->require('owner', 'invoicer_credential.replace');

        $reason = trim($reason);

        if ($reason === '') {
            throw new InvalidArgumentException('Changing a credential needs a reason.');
        }

        if ($slot !== self::AGENT_KEY) {
            throw new InvalidArgumentException('An invoicer account has no such credential slot.');
        }

        $account = $this->account($accountId);
        $world = $this->tenants->mode();

        try {
            $this->assertAcceptable($secret, $account);
        } catch (CredentialRejected $rejected) {
            $this->audit->record(
                action: 'connector_secret.rejected',
                resourceType: 'invoicer_account',
                resourceId: $accountId,
                actor: $this->actors->actor(),
                changes: ['slot' => $slot, 'reason' => $rejected->reason, 'world' => $world->value, 'provider' => (string) $account->provider],
            );

            throw $rejected;
        }

        try {
            $sealed = $this->sealer->seal($secret, new SecretBinding($this->tenants->id(), $world, SecretBinding::INVOICER, $accountId, $slot));
        } catch (SealRefused) {
            // A ring that reads as usable but will not seal: a rejection like any other, audited without a value.
            $this->audit->record(
                action: 'connector_secret.rejected',
                resourceType: 'invoicer_account',
                resourceId: $accountId,
                actor: $this->actors->actor(),
                changes: ['slot' => $slot, 'reason' => CredentialRejected::SEALER_UNAVAILABLE, 'world' => $world->value, 'provider' => (string) $account->provider],
            );

            throw new CredentialRejected(CredentialRejected::SEALER_UNAVAILABLE);
        }

        $kid = (string) $this->sealer->keyIdOf($sealed);

        $this->database->connection()->transaction(function () use ($accountId, $slot, $sealed, $kid, $reason, $world, $account): void {
            $locked = $this->database->connection()->table('invoicer_accounts')->where('id', $accountId)
                ->where('tenant_id', $this->tenants->id())->where('livemode', $world->isLive())->lockForUpdate()->first(['credential_source']);
            $now = Date::now();
            $actor = $this->actors->actor();
            $values = ['sealed' => $sealed, 'kid' => $kid, 'key_mode' => $world->value, 'set_by_sub' => $actor->id, 'set_at' => $now, 'updated_at' => $now];

            if ($this->secrets()->where('account_id', $accountId)->where('slot', $slot)->update($values) === 0) {
                $this->secrets()->insert($values + [
                    'id' => (string) Str::uuid(), 'tenant_id' => $this->tenants->id(), 'livemode' => $world->isLive(),
                    'account_id' => $accountId, 'slot' => $slot, 'created_at' => $now,
                ]);
            }

            $this->database->connection()->table('invoicer_accounts')->where('id', $accountId)->update(['credential_source' => 'kms', 'updated_at' => $now]);

            $this->audit->record(
                action: 'connector_secret.replaced',
                resourceType: 'invoicer_account',
                resourceId: $accountId,
                actor: $actor,
                changes: [
                    'slot' => $slot, 'key_mode' => $world->value, 'kid' => $kid, 'previous_source' => (string) $locked?->credential_source,
                    'reason_ref' => $this->reasons->store('invoicer_account', $accountId, 'connector_secret.replaced', $reason),
                    'world' => $world->value, 'provider' => (string) $account->provider,
                ],
            );
        });

        // The test goes out with the ACTIVE account's key; a spare account's key is not what it would test.
        return (bool) $account->active ? $this->connectionTest->run($accountId) : ConnectionOutcome::NotConfigured;
    }

    public function remove(string $accountId, string $reason): void
    {
        $this->authorization->require('owner', 'invoicer_credential.remove');

        $reason = trim($reason);

        if ($reason === '') {
            throw new InvalidArgumentException('Removing a credential needs a reason.');
        }

        $account = $this->account($accountId);
        $world = $this->tenants->mode();

        $this->database->connection()->transaction(function () use ($accountId, $reason, $world, $account): void {
            $row = $this->secrets()->where('account_id', $accountId)->where('slot', self::AGENT_KEY)->lockForUpdate()->first(['id', 'kid', 'key_mode']);

            if ($row === null) {
                return;
            }

            $this->secrets()->where('id', $row->id)->delete();
            $this->database->connection()->table('invoicer_accounts')->where('id', $accountId)->update(['credential_source' => 'kms', 'updated_at' => Date::now()]);

            $this->audit->record(
                action: 'connector_secret.removed',
                resourceType: 'invoicer_account',
                resourceId: $accountId,
                actor: $this->actors->actor(),
                changes: [
                    'slot' => self::AGENT_KEY, 'key_mode' => (string) $row->key_mode, 'kid' => (string) $row->kid, 'previous_source' => 'kms',
                    'reason_ref' => $this->reasons->store('invoicer_account', $accountId, 'connector_secret.removed', $reason),
                    'world' => $world->value, 'provider' => (string) $account->provider,
                ],
            );
        });
    }

    /** @throws CredentialRejected */
    private function assertAcceptable(Secret $secret, object $account): void
    {
        if ((string) $account->provider !== self::PROVIDER) {
            throw new CredentialRejected(CredentialRejected::PROVIDER_UNSUPPORTED);
        }

        if (! $this->sealer->available()) {
            throw new CredentialRejected(CredentialRejected::SEALER_UNAVAILABLE);
        }

        if ($this->tenants->mode()->isLive() && Config::get('ventpay.live.invoicing') !== true) {
            throw new CredentialRejected(CredentialRejected::LIVE_WORLD_DISABLED);
        }

        $key = $secret->reveal();

        if (trim($key) !== $key || strlen($key) > self::MAX_LENGTH || preg_match('/[\x00-\x20\x7F]/', $key) === 1) {
            throw new CredentialRejected(CredentialRejected::INVALID_KEY);
        }
    }

    public function statuses(): array
    {
        $rows = $this->database->connection()->table('invoicer_accounts as a')
            ->leftJoin('invoicer_account_secrets as s', function ($join): void {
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

    private function account(string $accountId): object
    {
        return $this->database->connection()->table('invoicer_accounts')
            ->where('id', $accountId)
            ->where('tenant_id', $this->tenants->id())
            ->where('livemode', $this->tenants->mode()->isLive())
            ->first(['id', 'provider', 'active', 'credential_source'])
            ?? throw new InvalidArgumentException("No invoicer account {$accountId} in this tenant and world.");
    }

    private function secrets(): Builder
    {
        return $this->database->connection()->table('invoicer_account_secrets')->where('tenant_id', $this->tenants->id());
    }
}
