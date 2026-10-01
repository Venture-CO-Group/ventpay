<?php

declare(strict_types=1);

namespace App\Modules\Webhooks\Domain\Contracts;

use App\Modules\Webhooks\Domain\WebhookEndpoint;
use InvalidArgumentException;

/**
 * The endpoints a tenant's applications listen on (specifikáció 19).
 *
 * Writing to it is guarded behind the contract (HUMAN-QUEUE #58): register,
 * deactivate — `admin`; rotate and read a signing key — `owner`. A command
 * or job is the system and passes; a service client passes nothing.
 */
interface WebhookEndpoints
{
    /**
     * `$customerRefPrefix` is the ONE family app this endpoint belongs to —
     * e.g. `ventcookie` — and, once set, the only prefix whose
     * `customer_ref` it is delivered (HUMAN-QUEUE #101; see
     * `HttpWebhookSender::fanOut()` for what that means for `null`,
     * `[forgotten]` and events that carry no `customer_ref` at all). Null,
     * the default, keeps today's behaviour: every subscribed event, every
     * `customer_ref`.
     *
     * @param  list<string>  $eventNames
     */
    public function register(string $url, array $eventNames, ?string $description = null, ?string $customerRefPrefix = null): WebhookEndpoint;

    /**
     * Endpoints that want this event, and are switched on.
     *
     * @return list<WebhookEndpoint>
     */
    public function listeningFor(string $eventName): array;

    public function find(string $endpointId): WebhookEndpoint;

    public function deactivate(string $endpointId): void;

    /**
     * Change which family app's `customer_ref` an EXISTING endpoint owns, or
     * remove the filter entirely (`null`) — `register()`'s
     * `$customerRefPrefix` is a one-time choice otherwise, and a tenant
     * onboarding a second family app onto an endpoint created before this
     * filter existed would have no way to narrow it afterwards. Admin-gated,
     * the same as `register()`, and audited with the old and the new value.
     *
     * `$actor` is a free-text "who asked", recorded alongside the change —
     * the same reason `revealSigningKey()`'s `$readBy` is one: a console
     * caller's ambient actor resolves to `system`, which on its own answers
     * nothing.
     *
     * A delivery already queued under the OLD prefix is re-checked against
     * the new one at send time, not re-filtered here — see
     * `HttpWebhookSender::attempt()`.
     */
    public function setCustomerRefPrefix(string $endpointId, ?string $customerRefPrefix, string $actor): void;

    /**
     * Move to the next signing key.
     *
     * Per endpoint, so one consumer rotating does not break the others — and
     * so a leaked key is a single consumer's incident rather than everyone's.
     *
     * `$overlap` is the difference between a planned change and an incident.
     * Planned, the previous key stays acceptable for a window, so the consumer
     * can deploy without losing what is in flight. After a LEAK that window is
     * the attacker's: the signature is the only thing telling a consumer an
     * event came from us, so a leaked key is the ability to forge events, and
     * extending it by a day is extending the incident. Pass false to cut
     * immediately.
     */
    public function rotateSecret(string $endpointId, bool $overlap = true): int;

    /**
     * The endpoint's current signing key, for handing to its consumer — the
     * owner's to read, and every read audited with who asked (`$readBy`).
     * The delivery path signs with the key directly and never asks this.
     */
    public function revealSigningKey(string $endpointId, string $readBy): string;

    /**
     * The ONE carve-out ADR 0003 §2 step 6 makes to the rule above: an
     * `admin` — not only `owner` — may read an endpoint's key, but ONLY the
     * original one, never a rotated one. Enforced here rather than trusted to
     * the caller: refuses whenever `secretVersion !== 1` or the endpoint has
     * ever been rotated (`rotatedAt !== null`), whatever the caller believes
     * about where the endpoint came from.
     *
     * The "once" and "the endpoint this wizard setup itself created" halves
     * of that rule are NOT this method's to keep — this module has no notion
     * of a wizard setup. They belong to whatever calls this (the wizard's own
     * reveal step, outside this module): it only ever calls this for the
     * endpoint ID its OWN setup row just registered, and records its own
     * "already revealed" flag so a second call is refused before it gets
     * here.
     *
     * No `$readBy` — unlike `revealSigningKey()`'s: the bound audit actor
     * already records who called this, and a free-text echo of the same fact
     * answers nothing a second time (packet 2 review).
     *
     * @throws InvalidArgumentException when no such endpoint exists in this
     *                                  tenant, or its key is no longer the
     *                                  original one
     */
    public function revealFirstSigningKey(string $endpointId): string;
}
