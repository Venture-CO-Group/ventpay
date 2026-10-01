<?php

declare(strict_types=1);

namespace App\Modules\Integrations\Infrastructure;

use App\Modules\Identity\Domain\Contracts\ServiceClients;
use App\Modules\Identity\Domain\ServiceClientAlreadyRegistered;
use App\Modules\Identity\Domain\ServiceClientRef;
use App\Modules\Identity\Domain\ServiceScope;
use App\Modules\Integrations\Domain\AlreadyRevealed;
use App\Modules\Integrations\Domain\Contracts\IntegrationSetups;
use App\Modules\Integrations\Domain\IntegrationSetup;
use App\Modules\Integrations\Domain\InvalidTransition;
use App\Modules\Integrations\Domain\PrefixHeldByLiveClient;
use App\Modules\Integrations\Domain\RevealedSigningKey;
use App\Modules\Integrations\Domain\SetupNotFound;
use App\Modules\Integrations\Domain\SetupPrefixTaken;
use App\Modules\Integrations\Domain\SetupState;
use App\Modules\Integrations\Domain\VersionConflict;
use App\Modules\Platform\Domain\Contracts\AuditLog;
use App\Modules\Platform\Domain\Contracts\Authorization;
use App\Modules\Platform\Domain\Contracts\CurrentActor;
use App\Modules\Platform\Domain\Contracts\TenantContext;
use App\Modules\Webhooks\Domain\Contracts\WebhookEndpoints;
use App\Modules\Webhooks\Domain\Contracts\WebhookProbe;
use App\Modules\Webhooks\Domain\ProbeResult;
use Illuminate\Database\DatabaseManager;
use Illuminate\Database\Query\Builder;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Date;
use Illuminate\Support\Str;
use InvalidArgumentException;

/**
 * The wizard's state machine, written down (ADR 0003 §2).
 */
final readonly class DatabaseIntegrationSetups implements IntegrationSetups
{
    private const PREFIX_FORMAT = '/^[a-z][a-z0-9-]*\z/';

    /**
     * How many `{clientId}-{n}` suffixes `registerClient()` tries before
     * giving up and letting the collision surface (owner decision,
     * 2026-10-01) — generous enough that it is never actually the limit on a
     * legitimate restart, and finite so a genuinely exhausted namespace
     * fails loudly instead of looping.
     */
    private const CLIENT_ID_SUFFIX_LIMIT = 50;

    /**
     * `service_clients.client_id` is `VARCHAR(191)`. A caller inside this
     * codebase goes through `RegisterIntegrationClientRequest`, which already
     * caps at this same length — this is the Domain's OWN guarantee for a
     * caller that does not (packet 2 review round 2): the suffix
     * `registerClientWithFreshId()` may append (`-2` … `-{CLIENT_ID_SUFFIX_
     * LIMIT}`) must still fit the column after it is added.
     */
    private const CLIENT_ID_BASE_MAX_LENGTH = 187;

    public function __construct(
        private DatabaseManager $database,
        private TenantContext $tenants,
        private AuditLog $audit,
        private CurrentActor $actors,
        private Authorization $authorization,
        private ServiceClients $serviceClients,
        private WebhookEndpoints $endpoints,
        private WebhookProbe $probe,
    ) {}

    public function start(string $appName, string $customerRefPrefix, string $actor): IntegrationSetup
    {
        $this->authorization->require('admin', 'integration_setup.start');

        $this->assertValidAppName($appName);
        $this->assertValidPrefix($customerRefPrefix);

        if ($this->serviceClients->prefixIsLive($customerRefPrefix)) {
            // Fail fast (owner decision, 2026-10-01), before a single row of
            // THIS setup is written: a prefix a live client already holds
            // would only ever fail later, at step 4.
            throw PrefixHeldByLiveClient::create();
        }

        try {
            return $this->database->connection()->transaction(function () use ($appName, $customerRefPrefix, $actor): IntegrationSetup {
                $id = (string) Str::uuid();
                $now = Date::now();

                // `draft`, then `named` in the same call — ADR 0003 §2 step
                // 1 asks for the name and the prefix together, so nothing
                // outside this module ever sees the row before it is named.
                $this->setups()->insert([
                    'id' => $id,
                    'tenant_id' => $this->tenants->id(),
                    'state' => SetupState::Named->value,
                    'version' => 1,
                    'app_name' => $appName,
                    'customer_ref_prefix' => $customerRefPrefix,
                    'created_by' => $actor,
                    'created_at' => $now,
                    'updated_at' => $now,
                ]);

                $this->audit->record(
                    action: 'integration_setup.started',
                    resourceType: 'integration_setup',
                    resourceId: $id,
                    actor: $this->actors->actor(),
                    changes: ['app_name' => $appName, 'customer_ref_prefix' => $customerRefPrefix],
                );

                return $this->find($id);
            });
        } catch (UniqueConstraintViolationException) {
            throw SetupPrefixTaken::create();
        }
    }

    public function chooseScopes(
        string $setupId,
        int $expectedVersion,
        array $scopes,
        ?array $planAllowList,
        string $actor,
    ): IntegrationSetup {
        $scopes = array_values(array_unique($scopes));
        $this->assertKnownScopes($scopes);

        $this->authorization->require('admin', 'integration_setup.choose_scopes');

        if (array_intersect($scopes, ServiceScope::ownerOnly()) !== []) {
            // ADR 0003 §2 step 2: an admin may grant every scope except
            // these two.
            $this->authorization->require('owner', 'integration_setup.choose_scopes_privileged');
        }

        $this->assertValidPlanAllowList($planAllowList);

        return $this->transition(
            $setupId,
            $expectedVersion,
            SetupState::Scoped,
            [
                'scopes' => json_encode($scopes),
                'plan_allow_list' => $planAllowList === null ? null : json_encode($planAllowList),
            ],
            'integration_setup.scopes_chosen',
            ['scopes' => $scopes, 'plan_allow_list' => $planAllowList],
        );
    }

    public function registerClient(
        string $setupId,
        int $expectedVersion,
        string $clientId,
        string $actor,
    ): IntegrationSetup {
        if (strlen($clientId) > self::CLIENT_ID_BASE_MAX_LENGTH) {
            throw new InvalidArgumentException(
                'A client_id base must be at most '.self::CLIENT_ID_BASE_MAX_LENGTH.' characters, to leave room for a collision suffix.'
            );
        }

        return $this->database->connection()->transaction(function () use ($setupId, $expectedVersion, $clientId, $actor): IntegrationSetup {
            $row = $this->lockRow($setupId);
            $this->assertVersion($row, $expectedVersion);
            SetupState::from((string) $row->state)->assertCanMoveTo(SetupState::ClientRegistered);

            /** @var list<string> $scopes */
            $scopes = $row->scopes === null ? [] : (array) json_decode((string) $row->scopes, true);
            /** @var list<string>|null $planAllowList */
            $planAllowList = $row->plan_allow_list === null ? null : (array) json_decode((string) $row->plan_allow_list, true);

            $ref = $this->registerClientWithFreshId(
                $clientId,
                (string) $row->app_name,
                $scopes,
                (string) $row->customer_ref_prefix,
                $planAllowList,
                $actor,
            );

            return $this->write(
                $row,
                SetupState::ClientRegistered,
                ['service_client_id' => $ref->clientId],
                'integration_setup.client_registered',
                ['service_client_id' => $ref->clientId, 'requested_client_id' => $clientId],
            );
        });
    }

    public function registerEndpoint(
        string $setupId,
        int $expectedVersion,
        string $url,
        array $eventNames,
        ?string $description,
        string $actor,
    ): IntegrationSetup {
        return $this->database->connection()->transaction(function () use ($setupId, $expectedVersion, $url, $eventNames, $description): IntegrationSetup {
            $row = $this->lockRow($setupId);
            $this->assertVersion($row, $expectedVersion);
            SetupState::from((string) $row->state)->assertCanMoveTo(SetupState::EndpointRegistered);

            $endpoint = $this->endpoints->register(
                $url,
                $eventNames,
                $description,
                // ADR 0003 §2 step 5: mandatory, and always this setup's own
                // prefix — never re-entered by the caller.
                (string) $row->customer_ref_prefix,
            );

            return $this->write(
                $row,
                SetupState::EndpointRegistered,
                [
                    'webhook_endpoint_id' => $endpoint->id,
                    'event_names' => json_encode($endpoint->eventNames),
                ],
                'integration_setup.endpoint_registered',
                ['webhook_endpoint_id' => $endpoint->id, 'event_names' => $endpoint->eventNames],
            );
        });
    }

    public function revealKey(string $setupId, int $expectedVersion, string $actor): RevealedSigningKey
    {
        return $this->database->connection()->transaction(function () use ($setupId, $expectedVersion): RevealedSigningKey {
            $row = $this->lockRow($setupId);

            if ($row->signing_key_revealed_at !== null) {
                // "Once" is the whole rule (ADR 0003 §2 step 6) — checked
                // BEFORE the version (packet 2 review): a replay of the
                // ORIGINAL request, carrying the pre-reveal `expected_
                // version`, must answer `already_revealed`, not a version
                // conflict that invites a caller to simply resubmit with the
                // new version and get a second live key.
                throw AlreadyRevealed::forSetup($setupId);
            }

            $this->assertVersion($row, $expectedVersion);
            SetupState::from((string) $row->state)->assertCanMoveTo(SetupState::KeyRevealed);

            $key = $this->endpoints->revealFirstSigningKey((string) $row->webhook_endpoint_id);

            $setup = $this->write(
                $row,
                SetupState::KeyRevealed,
                [
                    'signing_key_version' => 1,
                    'signing_key_revealed_at' => Date::now(),
                ],
                'integration_setup.key_revealed',
                // The version only — never the key (ADR 0003 "Titkok").
                ['signing_key_version' => 1],
            );

            return new RevealedSigningKey($key, $setup);
        });
    }

    public function runProbe(string $setupId, int $expectedVersion, string $actor): IntegrationSetup
    {
        // UNLOCKED: no row lock and no open transaction around either this
        // check or the HTTP calls below (packet 2 review) — a probe is two
        // live requests to an address the caller named, which may take
        // seconds, and holding a lock for that long would stall every other
        // write to this setup, or to the row behind it if the connection
        // itself stalls.
        $row = $this->setups()->where('id', $setupId)->first();

        if ($row === null) {
            throw SetupNotFound::id($setupId);
        }

        $this->assertVersion($row, $expectedVersion);

        if (SetupState::from((string) $row->state) !== SetupState::KeyRevealed) {
            throw InvalidTransition::between(
                SetupState::from((string) $row->state),
                SetupState::Tested,
            );
        }

        $result = $this->probe->probe((string) $row->webhook_endpoint_id, $setupId);

        // The evidence — the probe row and its audit line — is committed on
        // its own, before the state write is even attempted: a probe is a
        // fact about what just happened, and it survives even if the write
        // below hits a version conflict because something else changed the
        // row while the HTTP calls were in flight.
        $this->database->connection()->transaction(function () use ($setupId, $result): void {
            $this->probes()->insert([
                'id' => (string) Str::uuid(),
                'tenant_id' => $this->tenants->id(),
                'setup_id' => $setupId,
                'outcome' => $result->value,
                'created_at' => Date::now(),
            ]);

            $this->audit->record(
                action: 'integration_setup.probed',
                resourceType: 'integration_setup',
                resourceId: $setupId,
                actor: $this->actors->actor(),
                changes: ['outcome' => $result->value],
            );
        });

        // SHORT: lock, re-check the version — it may have moved while the
        // probe ran — and write the outcome. BLOCKS PROGRESSION on anything
        // but `Passed` (owner decision, ADR 0003 §2 step 7): the setup stays
        // `key_revealed`, so the caller may run the probe again.
        return $this->database->connection()->transaction(function () use ($setupId, $expectedVersion, $result): IntegrationSetup {
            $row = $this->lockRow($setupId);
            $this->assertVersion($row, $expectedVersion);

            $fromState = SetupState::from((string) $row->state);
            $nextState = $result === ProbeResult::Passed ? SetupState::Tested : SetupState::KeyRevealed;

            $this->setups()->where('id', $setupId)->update([
                'probe_outcome' => $result->value,
                'state' => $nextState->value,
                'version' => (int) $row->version + 1,
                'updated_at' => Date::now(),
            ]);

            if ($nextState !== $fromState) {
                // Its OWN audit row (packet 2 review round 2): `probed`,
                // recorded above, says what the probe found; this says the
                // setup's own state actually moved because of it — the same
                // shape every other transition gets from `write()`, which
                // this method does not call (the probe's evidence has to
                // survive on its own, independent of this write).
                $this->audit->record(
                    action: 'integration_setup.tested',
                    resourceType: 'integration_setup',
                    resourceId: $setupId,
                    actor: $this->actors->actor(),
                    changes: ['from' => $fromState->value, 'to' => $nextState->value],
                );
            }

            return $this->find($setupId);
        });
    }

    public function markAwaitingVentsso(string $setupId, int $expectedVersion, string $actor): IntegrationSetup
    {
        $this->authorization->require('admin', 'integration_setup.mark_awaiting_ventsso');

        return $this->transition(
            $setupId,
            $expectedVersion,
            SetupState::AwaitingVentsso,
            [],
            'integration_setup.awaiting_ventsso',
            [],
        );
    }

    public function complete(string $setupId, int $expectedVersion, string $actor): IntegrationSetup
    {
        return $this->database->connection()->transaction(function () use ($setupId, $expectedVersion, $actor): IntegrationSetup {
            $row = $this->lockRow($setupId);
            $this->assertVersion($row, $expectedVersion);
            SetupState::from((string) $row->state)->assertCanMoveTo(SetupState::Completed);

            // `owner`, through `ServiceClients::attestCredential()` itself —
            // not re-checked here, so there is exactly one place this rule
            // lives.
            $this->serviceClients->attestCredential((string) $row->service_client_id, $actor);

            return $this->write(
                $row,
                SetupState::Completed,
                ['completed_at' => Date::now()],
                'integration_setup.completed',
                [],
            );
        });
    }

    public function abandon(string $setupId, int $expectedVersion, string $reason, string $actor): IntegrationSetup
    {
        // First, and unconditionally — "also from early states" (packet 2
        // review): abandoning is the same operation whatever state the
        // setup is in, and the check must not be reachable only through
        // whichever code path happens to run after it.
        $this->authorization->require('admin', 'integration_setup.abandon');

        $reason = trim($reason);

        if ($reason === '') {
            throw new InvalidArgumentException('An abandoned integration setup must carry a reason.');
        }

        return $this->database->connection()->transaction(function () use ($setupId, $expectedVersion, $reason, $actor): IntegrationSetup {
            $row = $this->lockRow($setupId);
            $this->assertVersion($row, $expectedVersion);
            SetupState::from((string) $row->state)->assertCanMoveTo(SetupState::Abandoned);

            // Compensations — no delete, anywhere. Only what this setup
            // actually created.
            if ($row->webhook_endpoint_id !== null) {
                $this->endpoints->deactivate((string) $row->webhook_endpoint_id);
            }

            if ($row->service_client_id !== null) {
                // The reference, not the text — HUMAN-QUEUE #72. The text
                // itself is `$reason`, kept on this row below.
                $this->serviceClients->revoke((string) $row->service_client_id, $setupId, $actor);
            }

            return $this->write(
                $row,
                SetupState::Abandoned,
                [
                    'abandoned_at' => Date::now(),
                    'abandon_reason' => $reason,
                ],
                'integration_setup.abandoned',
                // The reference only (HUMAN-QUEUE #72) — `$reason` itself
                // lives on the row, pruned on its own retention
                // (`ventpay:prune-integration-abandon-reasons`).
                ['reason_ref' => $setupId],
            );
        });
    }

    public function find(string $setupId): IntegrationSetup
    {
        $this->authorization->require('admin', 'integration_setup.find');

        $row = $this->setups()->where('id', $setupId)->first();

        if ($row === null) {
            throw SetupNotFound::id($setupId);
        }

        return $this->hydrate($row);
    }

    public function forTenant(): array
    {
        $this->authorization->require('admin', 'integration_setup.list');

        return $this->setups()
            ->orderByDesc('created_at')
            ->orderByDesc('id')
            ->get()
            ->map($this->hydrate(...))
            ->all();
    }

    /**
     * `$baseClientId` is a request, not a guarantee (owner decision,
     * 2026-10-01): on a `ServiceClientAlreadyRegistered` collision — most
     * often a revoked client from an earlier, abandoned attempt at the same
     * prefix, whose OWN `client_id` the prefix's own release does not free —
     * this tries `{$baseClientId}-2`, `{$baseClientId}-3`, … until one
     * succeeds or the attempts run out, in which case the last collision is
     * what the caller sees.
     *
     * ONLY when the collision is with a REVOKED row (packet 2 review round
     * 2): a LIVE one means a DIFFERENT, still-active application already
     * holds that exact id, and trying `{$baseClientId}-2` next would be
     * guessing at a name that was never this setup's to begin with — the
     * caller sees `ServiceClientAlreadyRegistered` immediately instead, the
     * same refusal a plain, un-suffixed collision always gave.
     *
     * @param  list<string>  $scopes
     * @param  list<string>|null  $planAllowList
     */
    private function registerClientWithFreshId(
        string $baseClientId,
        string $name,
        array $scopes,
        string $customerRefPrefix,
        ?array $planAllowList,
        string $actor,
    ): ServiceClientRef {
        $attempt = $baseClientId;
        $suffix = 1;

        while (true) {
            try {
                return $this->serviceClients->register(
                    clientId: $attempt,
                    name: $name,
                    scopes: $scopes,
                    customerRefPrefix: $customerRefPrefix,
                    planAllowList: $planAllowList,
                    actor: $actor,
                );
            } catch (ServiceClientAlreadyRegistered $e) {
                if (! $this->serviceClients->find($attempt)->isRevoked()) {
                    throw $e;
                }

                $suffix++;

                if ($suffix > self::CLIENT_ID_SUFFIX_LIMIT) {
                    throw $e;
                }

                $attempt = $baseClientId.'-'.$suffix;
            }
        }
    }

    /**
     * A plain forward transition that touches no other module — scopes,
     * `awaiting_ventsso`. The steps that call another module's contract
     * (`registerClient`, `registerEndpoint`, `revealKey`, `complete`,
     * `abandon`) lock and write by hand, around that call; `runProbe` is its
     * own shape entirely, for the external call it has to make without a
     * lock held.
     *
     * @param  array<string, mixed>  $columns
     * @param  array<string, mixed>  $auditChanges
     */
    private function transition(
        string $setupId,
        int $expectedVersion,
        SetupState $to,
        array $columns,
        string $auditAction,
        array $auditChanges,
    ): IntegrationSetup {
        return $this->database->connection()->transaction(function () use ($setupId, $expectedVersion, $to, $columns, $auditAction, $auditChanges): IntegrationSetup {
            $row = $this->lockRow($setupId);
            $this->assertVersion($row, $expectedVersion);
            SetupState::from((string) $row->state)->assertCanMoveTo($to);

            return $this->write($row, $to, $columns, $auditAction, $auditChanges);
        });
    }

    /**
     * The one place every write lands: the new state, the version bump, the
     * audit row — all inside the caller's own transaction.
     *
     * @param  array<string, mixed>  $columns
     * @param  array<string, mixed>  $auditChanges
     */
    private function write(
        object $row,
        SetupState $to,
        array $columns,
        string $auditAction,
        array $auditChanges,
    ): IntegrationSetup {
        $id = (string) $row->id;

        $this->setups()->where('id', $id)->update($columns + [
            'state' => $to->value,
            'version' => (int) $row->version + 1,
            'updated_at' => Date::now(),
        ]);

        $this->audit->record(
            action: $auditAction,
            resourceType: 'integration_setup',
            resourceId: $id,
            actor: $this->actors->actor(),
            changes: $auditChanges === [] ? null : $auditChanges,
        );

        return $this->find($id);
    }

    private function lockRow(string $setupId): object
    {
        $row = $this->setups()->where('id', $setupId)->lockForUpdate()->first();

        if ($row === null) {
            throw SetupNotFound::id($setupId);
        }

        return $row;
    }

    private function assertVersion(object $row, int $expectedVersion): void
    {
        if ((int) $row->version !== $expectedVersion) {
            throw VersionConflict::expected($expectedVersion, (int) $row->version);
        }
    }

    private function hydrate(object $row): IntegrationSetup
    {
        return new IntegrationSetup(
            id: (string) $row->id,
            state: SetupState::from((string) $row->state),
            version: (int) $row->version,
            appName: $row->app_name === null ? null : (string) $row->app_name,
            customerRefPrefix: $row->customer_ref_prefix === null ? null : (string) $row->customer_ref_prefix,
            scopes: $row->scopes === null ? [] : (array) json_decode((string) $row->scopes, true),
            planAllowList: $row->plan_allow_list === null ? null : (array) json_decode((string) $row->plan_allow_list, true),
            serviceClientId: $row->service_client_id === null ? null : (string) $row->service_client_id,
            webhookEndpointId: $row->webhook_endpoint_id === null ? null : (string) $row->webhook_endpoint_id,
            eventNames: $row->event_names === null ? [] : (array) json_decode((string) $row->event_names, true),
            signingKeyVersion: $row->signing_key_version === null ? null : (int) $row->signing_key_version,
            signingKeyRevealedAt: $row->signing_key_revealed_at === null ? null : Carbon::parse((string) $row->signing_key_revealed_at),
            probeOutcome: $row->probe_outcome === null ? null : (string) $row->probe_outcome,
            completedAt: $row->completed_at === null ? null : Carbon::parse((string) $row->completed_at),
            abandonedAt: $row->abandoned_at === null ? null : Carbon::parse((string) $row->abandoned_at),
            abandonReason: $row->abandon_reason === null ? null : (string) $row->abandon_reason,
            createdAt: Carbon::parse((string) $row->created_at),
        );
    }

    private function assertValidAppName(string $appName): void
    {
        if (trim($appName) === '' || strlen($appName) > 255) {
            throw new InvalidArgumentException('An integration setup name must be 1-255 characters.');
        }
    }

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
     * @param  list<string>  $scopes
     */
    private function assertKnownScopes(array $scopes): void
    {
        if ($scopes === []) {
            throw new InvalidArgumentException('An integration setup needs at least one scope.');
        }

        foreach ($scopes as $scope) {
            if (! ServiceScope::isKnown($scope)) {
                throw new InvalidArgumentException(
                    "'{$scope}' is not a known ventPay scope; the valid ones are: ".implode(', ', ServiceScope::values())
                );
            }
        }
    }

    /**
     * Shape only — uuid, non-empty — the same reading
     * `DatabaseServiceClients::assertValidPlanAllowList()` gives the list
     * before checking it against the real catalogue. The catalogue check
     * itself happens again at `registerClient()`, inside
     * `ServiceClients::register()` — this module holds no `Catalogue`
     * dependency of its own (ADR 0003's module boundary lists it only for
     * the wizard's screens, not for this validation).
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
    }

    private function setups(): Builder
    {
        return $this->database->connection()->table('integration_setups');
    }

    private function probes(): Builder
    {
        return $this->database->connection()->table('integration_probes');
    }
}
