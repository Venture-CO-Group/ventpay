<?php

declare(strict_types=1);

namespace App\Modules\Identity\Infrastructure;

use App\Modules\Catalog\Domain\Contracts\Catalogue;
use App\Modules\Identity\Domain\Contracts\ServiceClients;
use App\Modules\Identity\Domain\CredentialStatus;
use App\Modules\Identity\Domain\CustomerRefPrefixTaken;
use App\Modules\Identity\Domain\PrefixRole;
use App\Modules\Identity\Domain\ServiceClientAlreadyRegistered;
use App\Modules\Identity\Domain\ServiceClientRef;
use App\Modules\Identity\Domain\ServiceScope;
use App\Modules\Identity\Infrastructure\Eloquent\ServiceClient;
use App\Modules\Platform\Domain\Contracts\AuditLog;
use App\Modules\Platform\Domain\Contracts\Authorization;
use App\Modules\Platform\Domain\Contracts\CurrentActor;
use App\Modules\Platform\Domain\Contracts\Tenants;
use App\Modules\Platform\Domain\Tenancy\TenantOffboarded;
use Illuminate\Database\DatabaseManager;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;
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

    public function __construct(
        private DatabaseManager $database,
        private AuditLog $audit,
        private CurrentActor $actors,
        private Authorization $authorization,
        // Through the contract, never the `plans` table directly
        // (`ModuleTableAccessTest`, wizard packet 1 review): a plan allow-list
        // entry's existence is Catalog's own question to answer.
        private Catalogue $catalogue,
        private Tenants $tenants,
    ) {}

    public function register(
        string $clientId,
        string $name,
        array $scopes,
        string $customerRefPrefix,
        ?array $planAllowList,
        string $actor,
        PrefixRole $prefixRole = PrefixRole::Owner,
        ?string $tokenProduct = null,
    ): ServiceClientRef {
        // Admin, always; the two reserved scopes need an owner on top of
        // that — checked below, once the requested scopes are known.
        $this->authorization->require('admin', 'service_client.register');

        // HUMAN-QUEUE #80 review (PR #100), wizard gap (1b): without this, a
        // NEW, active service client could be registered for a tenant that
        // has already left — and through it, a token order would charge
        // synchronously (the Payments choke point in `chargeOffSession()`
        // stops the money, but a client born here is still a client born
        // here). The same pattern `ProvisionWorkspaceMember` already uses.
        if ($this->tenants->isOffboarded()) {
            throw new TenantOffboarded('This tenant has been offboarded; no new service client may be registered.');
        }

        $scopes = array_values(array_unique($scopes));
        $this->assertKnownScopes($scopes);

        if (array_intersect($scopes, ServiceScope::ownerOnly()) !== []) {
            // ADR 0003 §2 step 2: an admin may grant every scope except
            // these two — authoring the catalogue and reading revenue are
            // owner-only, whatever else the request asks for.
            $this->authorization->require('owner', 'service_client.register_privileged_scope');
        }

        $this->assertValidClientId($clientId);
        $this->assertValidName($name);
        // REQUIRED is now the parameter's own type (SHOULD #4, PR #97
        // review): `$customerRefPrefix` is `string`, not `?string` — a
        // caller cannot pass `null` at all, so there is nothing left for a
        // runtime "is it present" check to catch. Only the shape is checked
        // here.
        $this->assertValidPrefix($customerRefPrefix);
        $this->assertValidPlanAllowList($planAllowList);
        $this->assertRoleScopes($prefixRole, $scopes);
        $this->assertTokenProduct($prefixRole, $tokenProduct);

        try {
            // Row and audit in ONE transaction (SHOULD #4, wizard packet 1
            // review): a client that exists with nobody able to say so in
            // the trail is the same shape `attestCredential()` and
            // `revoke()` already refuse to leave behind.
            return $this->database->connection()->transaction(
                function () use ($clientId, $name, $scopes, $customerRefPrefix, $planAllowList, $prefixRole, $tokenProduct): ServiceClientRef {
                    if ($prefixRole !== PrefixRole::Owner) {
                        $this->assertLiveOwner($customerRefPrefix);
                    }

                    $client = ServiceClient::create([
                        'client_id' => $clientId,
                        'name' => $name,
                        'scopes' => $scopes,
                        'customer_ref_prefix' => $customerRefPrefix,
                        'prefix_role' => $prefixRole->value,
                        'consumes_product' => $tokenProduct,
                        'plan_allow_list' => $planAllowList,
                        'credential_status' => CredentialStatus::PendingVentsso->value,
                    ]);

                    // The bound audit actor already records WHO did this —
                    // `$actor` below is never written into the trail
                    // (SHOULD #8, wizard packet 1 review): a free-text
                    // "requested_by" alongside the actual actor is a second,
                    // unverified claim about who asked, and nothing reads it
                    // back.
                    $this->audit->record(
                        action: 'service_client.registered',
                        resourceType: 'service_client',
                        resourceId: $client->id,
                        actor: $this->actors->actor(),
                        changes: [
                            'client_id' => $clientId,
                            'scopes' => $scopes,
                            'customer_ref_prefix' => $customerRefPrefix,
                            'prefix_role' => $prefixRole->value,
                            // Not `token_…`: the audit redactor blanks such a key.
                            'consumes_product' => $tokenProduct,
                            'plan_allow_list' => $planAllowList,
                        ],
                    );

                    return $this->toRef($client);
                }
            );
        } catch (UniqueConstraintViolationException $e) {
            // Two unique constraints on this table, two different stories: a
            // taken `client_id` and a taken `customer_ref_prefix` are not the
            // same refusal, and a caller fixing one must not be told about
            // the other (SHOULD #4, wizard packet 1 review).
            if (str_contains($e->getMessage(), 'service_clients_tenant_customer_ref_prefix_unique')) {
                throw CustomerRefPrefixTaken::create();
            }

            throw ServiceClientAlreadyRegistered::clientId($clientId);
        }
    }

    public function revoke(string $clientId, string $reasonRef, string $actor): void
    {
        $this->authorization->require('admin', 'service_client.revoke');

        $this->database->connection()->transaction(function () use ($clientId, $reasonRef): void {
            $client = ServiceClient::query()->where('client_id', $clientId)->lockForUpdate()->first();

            if ($client === null) {
                throw new InvalidArgumentException("No service client '{$clientId}' in this tenant.");
            }

            if ($client->isRevoked()) {
                // Idempotent, the same reading `attestCredential()` gives a
                // second call: an already-revoked client stays revoked at
                // its FIRST `revoked_at`, and a second call writes nothing —
                // overwriting it would make "when was this revoked" answer
                // with whichever caller happened to ask last, and a second
                // audit row would claim a second revocation that never
                // happened (SHOULD #3, wizard packet 1 review).
                return;
            }

            $client->update(['revoked_at' => now()]);

            $this->audit->record(
                action: 'service_client.revoked',
                resourceType: 'service_client',
                resourceId: $client->id,
                actor: $this->actors->actor(),
                // The reference only — the justification itself lives
                // somewhere deletable (HUMAN-QUEUE #72); the trail keeps a
                // pointer to it, never the text. The bound audit actor
                // already records who did this (SHOULD #8).
                changes: ['reason_ref' => $reasonRef],
            );
        });
    }

    public function attestCredential(string $clientId, string $actor): void
    {
        $this->authorization->require('owner', 'service_client.attest_credential');

        // HUMAN-QUEUE #80 review (PR #100), wizard gap (1b): the same rule
        // as `register()` — a client would otherwise go PENDING → ACTIVE for
        // a tenant that has already left, through the wizard's own
        // `complete` step.
        if ($this->tenants->isOffboarded()) {
            throw new TenantOffboarded('This tenant has been offboarded; no service client credential may be attested.');
        }

        $this->database->connection()->transaction(function () use ($clientId): void {
            $client = ServiceClient::query()->where('client_id', $clientId)->lockForUpdate()->first();

            if ($client === null) {
                throw new InvalidArgumentException("No service client '{$clientId}' in this tenant.");
            }

            if ($client->isRevoked()) {
                // A revoked client's credential is never re-attested back to
                // life through this door — `revoke()` is the one kill, and
                // letting attestation undo it silently would make the switch
                // meaningless the moment anybody else still held the old
                // ventSSO credential.
                throw new InvalidArgumentException("Service client '{$clientId}' is revoked; its credential cannot be attested.");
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

    public function prefixIsLive(string $customerRefPrefix): bool
    {
        // EXACTLY `revoked_at is null` (packet 2 review round 2) — the same
        // predicate `service_clients_tenant_customer_ref_prefix_unique`
        // itself uses, not `ServiceClient::isRevoked()`'s own NOT-future
        // reading. The two answering different questions about the same
        // future-dated row would mean the database already treats the
        // prefix as free while this still called it live (or the reverse):
        // a caller going straight to `register()` is caught by the unique
        // index regardless, but only if this fast-fail agrees with it on
        // exactly which rows that index excludes.
        //
        // Owners only, for the same reason (2026-12-26): the index counts
        // only owners, and a reader holds no prefix of its own — a person
        // may not write under a prefix only a reader still names, and a new
        // owner may take it.
        return ServiceClient::query()
            ->where('customer_ref_prefix', $customerRefPrefix)
            ->where('prefix_role', PrefixRole::Owner->value)
            ->whereNull('revoked_at')
            ->exists();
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
            prefixRole: PrefixRole::from($client->prefix_role),
            tokenProduct: $client->consumes_product,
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

    /**
     * A companion holds only what its role may (`PrefixRole::ceiling()`) —
     * refused here by name, before anything is written; the CHECK constraints
     * (`service_clients_reader_scopes_are_read_only`,
     * `service_clients_consumer_scopes_are_closed`) hold the same at the row.
     *
     * @param  list<string>  $scopes
     */
    private function assertRoleScopes(PrefixRole $prefixRole, array $scopes): void
    {
        $refused = array_values(array_diff($scopes, $prefixRole->ceiling($scopes)));

        if ($refused !== []) {
            throw new InvalidArgumentException(($prefixRole === PrefixRole::Reader
                ? 'A read-only (reader) client may hold only read scopes; refused: '
                : 'A token consumer may hold only '.implode(' and ', PrefixRole::CONSUMER_SCOPES).'; refused: ').implode(', ', $refused));
        }
    }

    /** The product key's own shape, as the catalogue accepts one. */
    private function assertTokenProduct(PrefixRole $prefixRole, ?string $tokenProduct): void
    {
        if ($prefixRole !== PrefixRole::Consumer) {
            if ($tokenProduct !== null) {
                throw new InvalidArgumentException('Only a token consumer is bound to a product.');
            }

            return;
        }

        if ($tokenProduct === null || preg_match('/^[a-z0-9_-]{1,64}\z/', $tokenProduct) !== 1) {
            throw new InvalidArgumentException("A token consumer needs the key of the one product it uses — expected to match '^[a-z0-9_-]{1,64}$'.");
        }
    }

    /**
     * A companion acts on what an OWNER of the same prefix wrote: with no live
     * owner there is nobody's customers to act on, and one registered
     * first would only be waiting for whoever claims the prefix next.
     *
     * `lockForUpdate`, inside `register()`'s transaction: `revoke()` locks
     * the same row, so the owner cannot be revoked between this check and
     * the companion's insert. (Revoked AFTER, it stays what it was — it is
     * never promoted, see `PrefixRole`.)
     */
    private function assertLiveOwner(string $customerRefPrefix): void
    {
        $owner = ServiceClient::query()
            ->where('customer_ref_prefix', $customerRefPrefix)
            ->where('prefix_role', PrefixRole::Owner->value)
            ->whereNull('revoked_at')
            ->lockForUpdate()
            ->first();

        if ($owner === null) {
            throw new InvalidArgumentException(
                'A companion client (reader or token consumer) needs a live owner of the same customer_ref prefix in this tenant; there is none.'
            );
        }
    }

    private function assertValidClientId(string $clientId): void
    {
        if ($clientId === '' || strlen($clientId) > 191) {
            throw new InvalidArgumentException('A service client id must be 1-191 characters.');
        }
    }

    /**
     * SHOULD #4 (wizard packet 1 review): a name is shown on every admin
     * screen that lists a tenant's family applications, and an empty one is
     * a row nobody can tell apart from another.
     */
    private function assertValidName(string $name): void
    {
        if (trim($name) === '' || strlen($name) > 255) {
            throw new InvalidArgumentException('A service client name must be 1-255 characters.');
        }
    }

    /**
     * The message never echoes `$customerRefPrefix` back, for the same
     * reason `ExternalRef::assertValid()` does not: it travels to the log
     * and to `failed_jobs`.
     */
    private function assertValidPrefix(string $customerRefPrefix): void
    {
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
     * The list holds plan IDS (uuid), never plan KEYS (B1, wizard packet 1
     * review): a key is unique only per product
     * (`unique(tenant_id, product_id, key)`), so `['pro']` would open every
     * product's own `pro` plan rather than one. Every id is additionally
     * checked against the Catalog module's OWN contract (`Catalogue::plan()`,
     * never a raw query of its `plans` table — `ModuleTableAccessTest`) — row
     * level security is what makes "in this tenant" true behind it — so a
     * typo or a stranger's id is refused here rather than silently filtering
     * to nothing on every read.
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
                'A plan allow-list is either null (every plan) or a non-empty list of plan ids.'
            );
        }

        foreach ($planAllowList as $id) {
            if (! is_string($id) || ! Str::isUuid($id)) {
                throw new InvalidArgumentException(
                    'A plan allow-list entry is a plan id (uuid) — the plan itself, never its key or a version id.'
                );
            }
        }

        $missing = [];

        foreach ($planAllowList as $id) {
            try {
                $this->catalogue->plan($id);
            } catch (InvalidArgumentException) {
                $missing[] = $id;
            }
        }

        if ($missing !== []) {
            throw new InvalidArgumentException(
                'A plan allow-list named '.count($missing).' plan id(s) this tenant does not have: '.implode(', ', $missing)
            );
        }
    }
}
