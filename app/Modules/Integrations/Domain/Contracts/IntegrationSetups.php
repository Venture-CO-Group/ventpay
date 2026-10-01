<?php

declare(strict_types=1);

namespace App\Modules\Integrations\Domain\Contracts;

use App\Modules\Integrations\Domain\AlreadyRevealed;
use App\Modules\Integrations\Domain\IntegrationSetup;
use App\Modules\Integrations\Domain\InvalidTransition;
use App\Modules\Integrations\Domain\PrefixHeldByLiveClient;
use App\Modules\Integrations\Domain\RevealedSigningKey;
use App\Modules\Integrations\Domain\SetupNotFound;
use App\Modules\Integrations\Domain\SetupPrefixTaken;
use App\Modules\Integrations\Domain\VersionConflict;
use InvalidArgumentException;

/**
 * The self-service integration wizard's state machine (ADR 0003 §2) — one
 * verb per step, in order.
 *
 * EVERY WRITE TAKES `$expectedVersion`: optimistic concurrency, so two tabs
 * open on the same setup — or a retried request racing a human click —
 * conflict loudly (`VersionConflict`, 409) instead of one silently
 * overwriting the other's work. Every write also bumps the version it
 * returns, whatever else it did.
 *
 * `$actor` throughout is free text — "who asked" — recorded alongside the
 * bound audit actor, the same reason `ServiceClients::register()`'s own
 * `$actor` is one: it answers a question a pseudonymous ventSSO subject does
 * not.
 */
interface IntegrationSetups
{
    /**
     * Step 1: name and prefix (ADR 0003 §2). Creates the row — `draft`, then
     * immediately `named` in the same call, so nothing outside this module
     * ever observes the `draft` instant.
     *
     * Fails fast (owner decision, 2026-10-01) when a LIVE `service_clients`
     * row already holds `$customerRefPrefix` (`ServiceClients::
     * prefixIsLive()`) — before a single row of THIS setup is written, not
     * only once step 4 tries to register a client on it.
     *
     * @throws InvalidArgumentException when the name or the prefix is not
     *                                  well formed
     * @throws SetupPrefixTaken when another in-flight setup of this tenant
     *                          already claims `$customerRefPrefix`
     * @throws PrefixHeldByLiveClient when a live (not revoked) service
     *                                client already holds `$customerRefPrefix`
     */
    public function start(string $appName, string $customerRefPrefix, string $actor): IntegrationSetup;

    /**
     * Step 2: scopes and the plan allow-list. An admin may grant every scope
     * except `ServiceScope::ownerOnly()`'s two — those need an owner, the
     * same rule `ServiceClients::register()` enforces at step 4.
     *
     * @param  list<string>  $scopes
     * @param  list<string>|null  $planAllowList  plan ids, never keys — see
     *                                            `PlanAllowList`; validated
     *                                            again, against the real
     *                                            catalogue, when step 4
     *                                            actually registers the
     *                                            client
     *
     * @throws SetupNotFound
     * @throws VersionConflict
     * @throws InvalidTransition when the setup is not `named`
     * @throws InvalidArgumentException when a scope or the allow-list is
     *                                  malformed
     */
    public function chooseScopes(
        string $setupId,
        int $expectedVersion,
        array $scopes,
        ?array $planAllowList,
        string $actor,
    ): IntegrationSetup;

    /**
     * Step 4: the `service_clients` row, `pending_ventsso`
     * (`ServiceClients::register()`), with this setup's own prefix, scopes
     * and plan allow-list — none of them re-entered here.
     *
     * `$clientId` is a BASE, not a guarantee (owner decision, 2026-10-01): a
     * tenant that abandoned a setup after this step and restarted it on the
     * same prefix would otherwise collide here forever — the prefix itself
     * is released by a revocation (`service_clients_tenant_customer_ref_
     * prefix_unique` is now partial on `revoked_at is null`), but the
     * revoked row's OWN `client_id` still occupies `(tenant_id, client_id)`,
     * which nothing releases. On a `ServiceClientAlreadyRegistered` collision
     * this tries `{$clientId}-2`, `{$clientId}-3`, … until one succeeds; the
     * id actually used is the one returned on `IntegrationSetup::
     * $serviceClientId`, which may differ from what was asked for.
     *
     * @throws SetupNotFound
     * @throws VersionConflict
     * @throws InvalidTransition when the setup is not `scoped`
     * @throws InvalidArgumentException when `$clientId` or the allow-list
     *                                  (checked again, against the real
     *                                  catalogue) is refused
     */
    public function registerClient(
        string $setupId,
        int $expectedVersion,
        string $clientId,
        string $actor,
    ): IntegrationSetup;

    /**
     * Step 5: the webhook endpoint, filtered to this setup's own prefix
     * (`WebhookEndpoints::register()`).
     *
     * @param  list<string>  $eventNames
     *
     * @throws SetupNotFound
     * @throws VersionConflict
     * @throws InvalidTransition when the setup is not `client_registered`
     * @throws InvalidArgumentException when the URL or the event list is
     *                                  refused
     */
    public function registerEndpoint(
        string $setupId,
        int $expectedVersion,
        string $url,
        array $eventNames,
        ?string $description,
        string $actor,
    ): IntegrationSetup;

    /**
     * Step 6: the ONE reveal (ADR 0003 §2) — this setup's own endpoint's
     * original (v1) key, through `WebhookEndpoints::revealFirstSigningKey()`
     * (`admin`, never only `owner`'s `revealSigningKey()`), and never again
     * through this door.
     *
     * @throws SetupNotFound
     * @throws VersionConflict
     * @throws InvalidTransition when the setup is not `endpoint_registered`
     * @throws AlreadyRevealed when this setup's key was already read
     */
    public function revealKey(string $setupId, int $expectedVersion, string $actor): RevealedSigningKey;

    /**
     * Step 7: the synchronous try-it-now (`WebhookProbe::probe()`), recorded
     * in `integration_probes` whatever it found.
     *
     * BLOCKS PROGRESSION on anything but `ProbeResult::Passed` (owner
     * decision, ADR 0003 §2 step 7): the setup stays `key_revealed` and the
     * caller may run the probe again — a failed or unverified attempt is not
     * itself an error, it is the wizard doing its job.
     *
     * @throws SetupNotFound
     * @throws VersionConflict
     * @throws InvalidTransition when the setup is not `key_revealed` — which
     *                           a non-passing probe leaves it as, so a retry
     *                           is simply this same call again
     */
    public function runProbe(string $setupId, int $expectedVersion, string $actor): IntegrationSetup;

    /**
     * Step 8, first half: the owner's attestation is still outstanding.
     *
     * @throws SetupNotFound
     * @throws VersionConflict
     * @throws InvalidTransition when the setup is not `tested`
     */
    public function markAwaitingVentsso(string $setupId, int $expectedVersion, string $actor): IntegrationSetup;

    /**
     * Step 8, second half: the owner attests the ventSSO client now exists
     * (`ServiceClients::attestCredential()` — `owner`, not `admin`).
     *
     * @throws SetupNotFound
     * @throws VersionConflict
     * @throws InvalidTransition when the setup is not `awaiting_ventsso`
     */
    public function complete(string $setupId, int $expectedVersion, string $actor): IntegrationSetup;

    /**
     * Gives up, from wherever the setup stood — never from `completed` or a
     * second time from `abandoned`. Compensates what was already done:
     * `WebhookEndpoints::deactivate()` and `ServiceClients::revoke()`, for
     * whichever of the two this setup had already created. No delete,
     * anywhere.
     *
     * `$reason` is kept on this row (HUMAN-QUEUE #72), never copied into the
     * audit trail — the audit records only a reference to this setup's id.
     *
     * @throws SetupNotFound
     * @throws VersionConflict
     * @throws InvalidTransition when the setup is already `completed` or
     *                           `abandoned`
     * @throws InvalidArgumentException when `$reason` is blank
     */
    public function abandon(string $setupId, int $expectedVersion, string $reason, string $actor): IntegrationSetup;

    /**
     * @throws SetupNotFound
     */
    public function find(string $setupId): IntegrationSetup;

    /**
     * This tenant's setups, most recently created first — the wizard's own
     * list screen.
     *
     * @return list<IntegrationSetup>
     */
    public function forTenant(): array;
}
