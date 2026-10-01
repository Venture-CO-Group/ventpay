<?php

declare(strict_types=1);

namespace App\Modules\Identity\Infrastructure;

use App\Modules\Identity\Domain\Contracts\ServiceClients;
use App\Modules\Identity\Domain\CredentialStatus;
use App\Modules\Identity\Domain\ServiceClientAlreadyRegistered;
use App\Modules\Identity\Domain\ServiceClientRef;
use App\Modules\Identity\Domain\ServiceScope;
use App\Modules\Identity\Infrastructure\Eloquent\ServiceClient;
use App\Modules\Platform\Domain\Contracts\AuditLog;
use App\Modules\Platform\Domain\Contracts\Authorization;
use App\Modules\Platform\Domain\Contracts\CurrentActor;
use Illuminate\Database\DatabaseManager;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Carbon;
use InvalidArgumentException;

/**
 * A tenant's family applications (ADR 0003 §2).
 */
final readonly class DatabaseServiceClients implements ServiceClients
{
    /**
     * The shape `client_id` and `customer_ref_prefix` must have — the latter
     * the same slug `DatabaseWebhookEndpoints` already enforces for the
     * identical column on `webhook_endpoints`.
     */
    private const PREFIX_FORMAT = '/^[a-z][a-z0-9-]*\z/';

    /**
     * A published plan's key (`Catalog\Domain\PlanRef::$key`), which is what
     * `plan_allow_list` is a closed list of.
     */
    private const PLAN_KEY_FORMAT = '/^[a-z0-9_-]+\z/';

    public function __construct(
        private DatabaseManager $database,
        private AuditLog $audit,
        private CurrentActor $actors,
        private Authorization $authorization,
    ) {}

    public function register(
        string $clientId,
        string $name,
        array $scopes,
        ?string $customerRefPrefix,
        ?array $planAllowList,
        string $actor,
    ): ServiceClientRef {
        // Admin, always; the two reserved scopes need an owner on top of
        // that — checked below, once the requested scopes are known.
        $this->authorization->require('admin', 'service_client.register');

        $scopes = array_values(array_unique($scopes));
        $this->assertKnownScopes($scopes);

        if (array_intersect($scopes, ServiceScope::ownerOnly()) !== []) {
            // ADR 0003 §2 step 2: an admin may grant every scope except
            // these two — authoring the catalogue and reading revenue are
            // owner-only, whatever else the request asks for.
            $this->authorization->require('owner', 'service_client.register_privileged_scope');
        }

        $this->assertValidClientId($clientId);
        $this->assertValidPrefix($customerRefPrefix);
        $this->assertValidPlanAllowList($planAllowList);

        try {
            $client = ServiceClient::create([
                'client_id' => $clientId,
                'name' => $name,
                'scopes' => $scopes,
                'customer_ref_prefix' => $customerRefPrefix,
                'plan_allow_list' => $planAllowList,
                'credential_status' => CredentialStatus::PendingVentsso->value,
            ]);
        } catch (UniqueConstraintViolationException) {
            throw ServiceClientAlreadyRegistered::clientId($clientId);
        }

        $this->audit->record(
            action: 'service_client.registered',
            resourceType: 'service_client',
            resourceId: $client->id,
            actor: $this->actors->actor(),
            changes: [
                'client_id' => $clientId,
                'scopes' => $scopes,
                'customer_ref_prefix' => $customerRefPrefix,
                'plan_allow_list' => $planAllowList,
                'requested_by' => $actor,
            ],
        );

        return $this->toRef($client);
    }

    public function revoke(string $clientId, string $reasonRef, string $actor): void
    {
        $this->authorization->require('admin', 'service_client.revoke');

        $this->database->connection()->transaction(function () use ($clientId, $reasonRef, $actor): void {
            $client = ServiceClient::query()->where('client_id', $clientId)->lockForUpdate()->first();

            if ($client === null) {
                throw new InvalidArgumentException("No service client '{$clientId}' in this tenant.");
            }

            $client->update(['revoked_at' => now()]);

            $this->audit->record(
                action: 'service_client.revoked',
                resourceType: 'service_client',
                resourceId: $client->id,
                actor: $this->actors->actor(),
                // The reference only — the justification itself lives
                // somewhere deletable (HUMAN-QUEUE #72); the trail keeps a
                // pointer to it, never the text.
                changes: ['reason_ref' => $reasonRef, 'requested_by' => $actor],
            );
        });
    }

    public function attestCredential(string $clientId, string $actor): void
    {
        $this->authorization->require('owner', 'service_client.attest_credential');

        $this->database->connection()->transaction(function () use ($clientId, $actor): void {
            $client = ServiceClient::query()->where('client_id', $clientId)->lockForUpdate()->first();

            if ($client === null) {
                throw new InvalidArgumentException("No service client '{$clientId}' in this tenant.");
            }

            if ($client->credential_status === CredentialStatus::Active->value) {
                // Idempotent, the same reading `Customers::forget()` gives a
                // second call: nothing changed, so nothing is written — a
                // second audit row would say a transition happened that did
                // not.
                return;
            }

            $client->update(['credential_status' => CredentialStatus::Active->value]);

            $this->audit->record(
                action: 'service_client.credential_attested',
                resourceType: 'service_client',
                resourceId: $client->id,
                actor: $this->actors->actor(),
                changes: [
                    'from' => CredentialStatus::PendingVentsso->value,
                    'to' => CredentialStatus::Active->value,
                    'requested_by' => $actor,
                ],
            );
        });
    }

    public function find(string $clientId): ServiceClientRef
    {
        $client = ServiceClient::query()->where('client_id', $clientId)->first();

        if ($client === null) {
            throw new InvalidArgumentException("No service client '{$clientId}' in this tenant.");
        }

        return $this->toRef($client);
    }

    private function toRef(ServiceClient $client): ServiceClientRef
    {
        return new ServiceClientRef(
            clientId: $client->client_id,
            name: $client->name,
            scopes: $client->scopes ?? [],
            customerRefPrefix: $client->customer_ref_prefix,
            planAllowList: $client->plan_allow_list,
            credentialStatus: CredentialStatus::from($client->credential_status),
            // The model casts this `immutable_datetime` (CarbonImmutable);
            // the domain's own value objects use the mutable Carbon, the
            // same type `WebhookEndpoint::$rotatedAt` carries.
            revokedAt: $client->revoked_at === null ? null : Carbon::instance($client->revoked_at),
        );
    }

    /**
     * @param  list<string>  $scopes
     */
    private function assertKnownScopes(array $scopes): void
    {
        foreach ($scopes as $scope) {
            if (! ServiceScope::isKnown($scope)) {
                throw new InvalidArgumentException(
                    "'{$scope}' is not a known ventPay scope; the valid ones are: ".implode(', ', ServiceScope::values())
                );
            }
        }
    }

    private function assertValidClientId(string $clientId): void
    {
        if ($clientId === '' || strlen($clientId) > 191) {
            throw new InvalidArgumentException('A service client id must be 1-191 characters.');
        }
    }

    /**
     * `null` is always valid — unconfigured, backward compatible with every
     * client registered before the prefix guard existed (PR #96's own
     * precedent on `webhook_endpoints.customer_ref_prefix`). The message
     * never echoes `$customerRefPrefix` back, for the same reason
     * `ExternalRef::assertValid()` does not: it travels to the log and to
     * `failed_jobs`.
     */
    private function assertValidPrefix(?string $customerRefPrefix): void
    {
        if ($customerRefPrefix === null) {
            return;
        }

        if (strlen($customerRefPrefix) > 50) {
            throw new InvalidArgumentException('A customer_ref prefix is at most 50 characters.');
        }

        if (preg_match(self::PREFIX_FORMAT, $customerRefPrefix) !== 1) {
            throw new InvalidArgumentException(
                "A customer_ref prefix is a lowercase slug — expected to match '^[a-z][a-z0-9-]*$'."
            );
        }
    }

    /**
     * `null` means every plan. An explicit empty list is refused rather than
     * silently read as "no plans" or as "all plans" — either guess would be
     * wrong half the time, and the caller meant one of the two and typed the
     * other.
     *
     * The interface types this `list<string>|null`, which is the promise a
     * caller inside this codebase keeps — but this is the one place that
     * promise is actually checked, so the element type is read as `mixed`
     * here rather than trusted.
     *
     * @param  list<mixed>|null  $planAllowList
     */
    private function assertValidPlanAllowList(?array $planAllowList): void
    {
        if ($planAllowList === null) {
            return;
        }

        if ($planAllowList === []) {
            throw new InvalidArgumentException(
                'A plan allow-list is either null (every plan) or a non-empty list of plan keys.'
            );
        }

        foreach ($planAllowList as $key) {
            if (! is_string($key) || strlen($key) > 64 || preg_match(self::PLAN_KEY_FORMAT, $key) !== 1) {
                throw new InvalidArgumentException(
                    "A plan allow-list entry is a plan key — expected to match '^[a-z0-9_-]+$', at most 64 characters."
                );
            }
        }
    }
}
