<?php

declare(strict_types=1);

namespace App\Modules\Identity\Domain\Contracts;

use App\Modules\Identity\Domain\CustomerRefPrefixTaken;
use App\Modules\Identity\Domain\PrefixRole;
use App\Modules\Identity\Domain\ServiceClientAlreadyRegistered;
use App\Modules\Identity\Domain\ServiceClientRef;
use InvalidArgumentException;

/**
 * A tenant's family applications, and what each is allowed to do
 * (ADR 0003 §2) — the wizard's one seam into Identity.
 *
 * No method here issues a credential. `register()` writes the permission row
 * a ventSSO `client_credentials` grant will be checked against once that
 * exists (HUMAN-QUEUE #58's "no client_credentials grant lives yet"); the
 * credential itself is ventSSO's, out of band, and `attestCredential()` is
 * the owner saying it has been done — never this module doing it (8th
 * prohibition).
 *
 * Writing here is guarded behind `Authorization` (HUMAN-QUEUE #58), the same
 * shape `WebhookEndpoints` uses: `register`/`revoke` — `admin`; the two
 * reserved scopes (`ServiceScope::ownerOnly()`) and `attestCredential` —
 * `owner`.
 */
interface ServiceClients
{
    /**
     * @param  string  $customerRefPrefix  REQUIRED, never optional (SHOULD #4,
     *                                     PR #97 review: the parameter itself
     *                                     is `string`, not `?string` — a
     *                                     caller cannot even compile a call
     *                                     that passes `null`, let alone reach
     *                                     a runtime check). `null` survives
     *                                     only on rows this method never
     *                                     wrote: a client registered before
     *                                     this requirement existed, migrated
     *                                     or seeded directly.
     * @param  list<string>  $scopes  must all be known `ServiceScope` values
     * @param  list<string>|null  $planAllowList  plan IDS (uuid, the plan
     *                                            itself, never a version or
     *                                            a key — B1, wizard packet 1
     *                                            review); null means every
     *                                            published plan
     *                                            (`PlanAllowList`)
     * @param  string  $actor  free text — "who asked", recorded alongside
     *                         the bound audit actor, the same reason
     *                         `WebhookEndpoints::setCustomerRefPrefix()`'s
     *                         `$actor` is one
     * @param  PrefixRole  $prefixRole  `Owner` claims the prefix (one live
     *                                  owner per prefix per tenant); `Reader`
     *                                  is a read-only companion of a LIVE
     *                                  owner of the same prefix, holding read
     *                                  scopes only (2026-12-26); `Consumer`
     *                                  one that uses the tokens of one
     *                                  product (M6.15)
     * @param  string|null  $tokenProduct  that product's key; required for a
     *                                     consumer, refused for any other role
     *
     * @throws InvalidArgumentException when a scope, the name, the prefix or
     *                                  the allow-list is not well formed, or
     *                                  when the allow-list names a plan this
     *                                  tenant does not have
     * @throws ServiceClientAlreadyRegistered when `$clientId` is already
     *                                        taken in this tenant
     * @throws CustomerRefPrefixTaken when `$customerRefPrefix` is already
     *                                claimed by another OWNER in this tenant
     * @throws InvalidArgumentException when a companion names a scope its role may not hold,
     *                                  or a prefix with no live owner
     */
    public function register(
        string $clientId,
        string $name,
        array $scopes,
        string $customerRefPrefix,
        ?array $planAllowList,
        string $actor,
        PrefixRole $prefixRole = PrefixRole::Owner,
        ?string $tokenProduct = null,
    ): ServiceClientRef;

    /**
     * `$reasonRef` is a reference to where the justification actually lives
     * (HUMAN-QUEUE #72) — the audit trail keeps the reference, never the
     * free text, so the text stays deletable without breaking the trail.
     *
     * @throws InvalidArgumentException when no such client exists in this
     *                                  tenant
     */
    public function revoke(string $clientId, string $reasonRef, string $actor): void;

    /**
     * `pending_ventsso` → `active` (ADR 0003 §2 step 8) — the owner saying
     * the ventSSO client now exists. Idempotent: attesting an already active
     * client changes nothing and writes no second audit row.
     *
     * @throws InvalidArgumentException when no such client exists in this
     *                                  tenant
     */
    public function attestCredential(string $clientId, string $actor): void;

    /**
     * @throws InvalidArgumentException when no such client exists in this
     *                                  tenant
     */
    public function find(string $clientId): ServiceClientRef;

    /**
     * Whether `$customerRefPrefix` is currently held by a LIVE (not revoked)
     * OWNER client of this tenant — a reader holds no prefix of its own (owner decision, 2026-10-01): a revoked client
     * releases its prefix — `service_clients_tenant_customer_ref_prefix_unique`
     * is now partial on `revoked_at is null` — but a caller deciding whether
     * a NEW registration may use a prefix should not have to wait for the
     * unique constraint to say no. The wizard's `start()` calls this to fail
     * fast, before a single row of the setup is even written.
     *
     * No method needed the opposite question — "is this prefix free" — on
     * its own before this: `register()` already answers it by trying and
     * catching `CustomerRefPrefixTaken`.
     */
    public function prefixIsLive(string $customerRefPrefix): bool;
}
