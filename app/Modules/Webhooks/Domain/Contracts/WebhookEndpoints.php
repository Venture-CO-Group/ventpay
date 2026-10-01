<?php

declare(strict_types=1);

namespace App\Modules\Webhooks\Domain\Contracts;

use App\Modules\Webhooks\Domain\WebhookEndpoint;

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
}
