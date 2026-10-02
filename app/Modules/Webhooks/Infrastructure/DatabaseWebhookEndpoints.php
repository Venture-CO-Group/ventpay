<?php

declare(strict_types=1);

namespace App\Modules\Webhooks\Infrastructure;

use App\Modules\Platform\Domain\Contracts\AuditLog;
use App\Modules\Platform\Domain\Contracts\Authorization;
use App\Modules\Platform\Domain\Contracts\CurrentActor;
use App\Modules\Platform\Domain\Contracts\Reasons;
use App\Modules\Platform\Domain\Contracts\TenantContext;
use App\Modules\Webhooks\Domain\Contracts\OutboundAddresses;
use App\Modules\Webhooks\Domain\Contracts\WebhookEndpoints;
use App\Modules\Webhooks\Domain\EndpointSecret;
use App\Modules\Webhooks\Domain\WebhookEndpoint;
use Illuminate\Database\DatabaseManager;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Date;
use Illuminate\Support\Str;
use InvalidArgumentException;

/**
 * The endpoints, and the rules about what may become one.
 */
final readonly class DatabaseWebhookEndpoints implements WebhookEndpoints
{
    public function __construct(
        private DatabaseManager $database,
        private TenantContext $tenants,
        private AuditLog $audit,
        private CurrentActor $actors,
        private OutboundAddresses $addresses,
        private Authorization $authorization,
        private EndpointSecret $secrets,
        private Reasons $reasons,
    ) {}

    /**
     * The shape a `customer_ref_prefix` must have — a lowercase slug, the
     * app-prefix half of `Customers\Domain\ExternalRef`'s format, never the
     * `:<opaque-id>` half.
     *
     * `\z`, not `$` (security review, PR #96): PCRE's `$` matches at the end
     * of the subject OR right before a trailing newline, so `$` alone lets
     * `"ventcookie\n"` through — this check would pass it, and the database's
     * own CHECK (`~`, no multiline behaviour to opt out of) would then be
     * what refuses the row, with a `QueryException` whose message carries the
     * raw input. `\z` matches only the true end, with no exception.
     */
    private const CUSTOMER_REF_PREFIX_FORMAT = '/^[a-z][a-z0-9-]*\z/';

    public function register(string $url, array $eventNames, ?string $description = null, ?string $customerRefPrefix = null): WebhookEndpoint
    {
        // Behind the contract (HUMAN-QUEUE #58): where events go is where a
        // tenant's customer data goes.
        $this->authorization->require('admin', 'webhook_endpoint.register');

        $url = trim($url);

        if (! str_starts_with($url, 'https://')) {
            // Over plain HTTP the payload and the signature both travel in the
            // clear, and the signature then proves only that somebody watching
            // the wire can replay it. The database refuses this too; the check
            // is here so the caller gets a sentence instead of a constraint
            // name.
            throw new InvalidArgumentException('A webhook endpoint must be https.');
        }

        if (filter_var($url, FILTER_VALIDATE_URL) === false) {
            throw new InvalidArgumentException("That is not a usable URL: {$url}");
        }

        if (strlen($url) > 500) {
            // The column's width, said as a sentence. Past it the insert fails
            // with a constraint name, which is not something a caller can act
            // on.
            throw new InvalidArgumentException('A webhook endpoint URL is at most 500 characters.');
        }

        // Where it actually points, not what it says. Checked here so the
        // tenant finds out while they are looking at the form, and checked
        // again at delivery because DNS is somebody else's mutable state.
        $this->addresses->assertDeliverable($url);

        $names = array_values(array_unique(array_filter(array_map(trim(...), $eventNames), fn (string $n): bool => $n !== '')));

        if ($names === []) {
            // An endpoint subscribed to nothing is a row that looks configured
            // and delivers nothing — the shape support spends an afternoon on.
            throw new InvalidArgumentException('An endpoint has to be subscribed to at least one event.');
        }

        $this->assertValidCustomerRefPrefix($customerRefPrefix);

        $id = (string) Str::uuid();
        $now = Date::now();

        $this->endpoints()->insert([
            'id' => $id,
            'tenant_id' => $this->tenants->id(),
            'url' => $url,
            'description' => $description,
            'event_names' => json_encode($names),
            'secret_version' => 1,
            'active' => true,
            'customer_ref_prefix' => $customerRefPrefix,
            'created_at' => $now,
            'updated_at' => $now,
        ]);

        $this->audit->record(
            action: 'webhook_endpoint.registered',
            resourceType: 'webhook_endpoint',
            resourceId: $id,
            actor: $this->actors->actor(),
            // The URL, never the key. The key is not stored and not derivable
            // from anything in this row.
            changes: ['url' => $url, 'events' => $names, 'customer_ref_prefix' => $customerRefPrefix],
        );

        return new WebhookEndpoint($id, $url, $names, 1, true, $description, customerRefPrefix: $customerRefPrefix);
    }

    public function setCustomerRefPrefix(string $endpointId, ?string $customerRefPrefix, string $actor): void
    {
        // Admin-gated, the same operation class as `register()`: which
        // family app an endpoint's events go to is the same decision either
        // way, made once at registration or revised later.
        $this->authorization->require('admin', 'webhook_endpoint.set_customer_ref_prefix');

        $this->assertValidCustomerRefPrefix($customerRefPrefix);

        // One transaction, `lockForUpdate`, the audit INSIDE it — the same
        // shape as `rotateSecret()` (PR #96 review, round 2). A plain
        // `find()` before the `UPDATE` reads the row unlocked: a concurrent
        // change between that read and this write would make the audit's
        // `from` a value the row never actually held at the moment of this
        // write, and a failed audit AFTER a committed `UPDATE` would leave
        // the prefix changed with no trail saying so. Inside one
        // transaction, the lock makes `$from` exactly what this write
        // overwrote, and an audit failure takes the `UPDATE` down with it.
        $this->database->connection()->transaction(function () use ($endpointId, $customerRefPrefix, $actor): void {
            $row = $this->endpoints()->where('id', $endpointId)->lockForUpdate()->first();

            if ($row === null) {
                throw new InvalidArgumentException("No webhook endpoint {$endpointId} in this tenant.");
            }

            $from = $row->customer_ref_prefix === null ? null : (string) $row->customer_ref_prefix;

            $this->endpoints()->where('id', $endpointId)->update([
                'customer_ref_prefix' => $customerRefPrefix,
                'updated_at' => Date::now(),
            ]);

            // `record()`, not `recordChange()`: the trail needs `$actor` —
            // alongside the old and new value, and `recordChange()` has no
            // slot for a field that is not itself part of the before/after
            // diff.
            //
            // The reference only (HUMAN-QUEUE #72, #95 c kiterjesztése): `$actor`
            // is free-text "who asked", the same reason `revealSigningKey()`'s
            // `$readBy` is one, and the same risk a dunning override's reason
            // or a gateway account's stop/resume reason carries — a name, in
            // an append-only table with no deletion path. The text lives in
            // `reasons`, pruned on its own retention; the audit keeps only
            // `requested_by_ref`.
            $requestedByRef = $this->reasons->store('webhook_endpoint', $endpointId, 'webhook_endpoint.customer_ref_prefix_set', $actor);

            $this->audit->record(
                action: 'webhook_endpoint.customer_ref_prefix_set',
                resourceType: 'webhook_endpoint',
                resourceId: $endpointId,
                actor: $this->actors->actor(),
                changes: ['from' => $from, 'to' => $customerRefPrefix, 'requested_by_ref' => $requestedByRef],
            );
        });
    }

    public function revealSigningKey(string $endpointId, string $readBy): string
    {
        // The owner's: a live signing key is the ability to forge events to
        // a consumer for as long as the version lives.
        $this->authorization->require('owner', 'webhook_endpoint.key_read');

        $endpoint = $this->find($endpointId);

        // One transaction (koordinátori SHOULD 3): a failed audit write must
        // not leave an ORPHAN `reasons` row behind — one with no audit entry
        // ever pointing at it. The same shape `setCustomerRefPrefix()` already
        // uses, just without an UPDATE to protect: this method's own
        // irreversible act is the key being handed back below, which runs
        // AFTER both writes, so neither one has anything to roll back out of.
        $this->database->connection()->transaction(function () use ($endpointId, $readBy, $endpoint): void {
            // The reference only (HUMAN-QUEUE #72, #95 c kiterjesztése):
            // `$readBy` is the same free-text "who asked"
            // `setCustomerRefPrefix()`'s `$actor` is — a console caller's
            // name, kept in `reasons` with its own retention, never in this
            // append-only trail.
            $readByRef = $this->reasons->store('webhook_endpoint', $endpointId, 'webhook_endpoint.key_read', $readBy);

            // The trail records that somebody read it, never the key itself —
            // a secret in an append-only table is a secret for ever.
            $this->audit->record(
                action: 'webhook_endpoint.key_read',
                resourceType: 'webhook_endpoint',
                resourceId: $endpointId,
                actor: $this->actors->actor(),
                changes: ['secret_version' => $endpoint->secretVersion, 'read_by_ref' => $readByRef],
            );
        });

        return $this->secrets->for($endpointId, $endpoint->secretVersion);
    }

    public function revealFirstSigningKey(string $endpointId): string
    {
        // ADR 0003 §2 step 6's one carve-out: `admin`, not `owner` — but only
        // for the key this check is about to confirm is still the original.
        $this->authorization->require('admin', 'webhook_endpoint.first_key_read');

        // In a transaction, not just a locked SELECT (packet 2 review): a
        // `FOR UPDATE` row lock taken outside one releases the instant the
        // statement completes, which is no lock at all against a concurrent
        // `rotateSecret()` — the same shape that method's own transaction
        // already uses.
        return $this->database->connection()->transaction(function () use ($endpointId): string {
            $row = $this->endpoints()->where('id', $endpointId)->lockForUpdate()->first();

            if ($row === null) {
                throw new InvalidArgumentException("No webhook endpoint {$endpointId} in this tenant.");
            }

            $endpoint = $this->hydrate($row);

            if ($endpoint->secretVersion !== 1 || $endpoint->rotatedAt !== null) {
                // Not the original key any more — an `admin` reads no
                // further than that; only `owner`'s `revealSigningKey()`
                // reaches a rotated one.
                throw new InvalidArgumentException(
                    "Webhook endpoint {$endpointId}'s signing key is no longer the original; only an owner may read it."
                );
            }

            $this->audit->record(
                action: 'webhook_endpoint.first_key_read',
                resourceType: 'webhook_endpoint',
                resourceId: $endpointId,
                actor: $this->actors->actor(),
                // The secret version only — never a free-text echo of who
                // asked; the bound audit actor already records that (packet
                // 2 review).
                changes: ['secret_version' => $endpoint->secretVersion],
            );

            return $this->secrets->for($endpointId, $endpoint->secretVersion);
        });
    }

    public function listeningFor(string $eventName): array
    {
        $rows = $this->endpoints()
            ->where('active', true)
            ->orderBy('created_at')
            ->orderBy('id')
            ->get();

        return $rows->map($this->hydrate(...))
            ->filter(fn (WebhookEndpoint $endpoint): bool => $endpoint->wants($eventName))
            ->values()
            ->all();
    }

    public function find(string $endpointId): WebhookEndpoint
    {
        $row = $this->endpoints()->where('id', $endpointId)->first();

        if ($row === null) {
            throw new InvalidArgumentException("No webhook endpoint {$endpointId} in this tenant.");
        }

        return $this->hydrate($row);
    }

    public function deactivate(string $endpointId): void
    {
        $this->authorization->require('admin', 'webhook_endpoint.deactivate');

        $endpoint = $this->find($endpointId);

        $this->endpoints()->where('id', $endpointId)->update([
            'active' => false,
            'updated_at' => Date::now(),
        ]);

        $this->audit->recordChange(
            action: 'webhook_endpoint.deactivated',
            resourceType: 'webhook_endpoint',
            resourceId: $endpointId,
            actor: $this->actors->actor(),
            before: ['active' => $endpoint->active],
            after: ['active' => false],
        );
    }

    public function rotateSecret(string $endpointId, bool $overlap = true): int
    {
        // The owner's: a rotation without overlap cuts every consumer off at
        // once, and it is the step an incident is answered with.
        $this->authorization->require('owner', 'webhook_endpoint.rotate_secret');

        return $this->database->connection()->transaction(function () use ($endpointId, $overlap): int {
            $row = $this->endpoints()->where('id', $endpointId)->lockForUpdate()->first();

            if ($row === null) {
                throw new InvalidArgumentException("No webhook endpoint {$endpointId} in this tenant.");
            }

            $next = (int) $row->secret_version + 1;

            $this->endpoints()->where('id', $endpointId)->update([
                'secret_version' => $next,
                // Null means no overlap: the previous key stops verifying at
                // once. That is what a leak needs — the window exists for a
                // planned deploy, and after a leak the window is the
                // attacker's.
                'secret_rotated_at' => $overlap ? Date::now() : null,
                'updated_at' => Date::now(),
            ]);

            // Loud in the trail: after this the consumer's old key stops
            // verifying, and the first thing anybody asks when deliveries
            // start failing is when the key last changed.
            $this->audit->recordChange(
                action: 'webhook_endpoint.secret_rotated',
                resourceType: 'webhook_endpoint',
                resourceId: $endpointId,
                actor: $this->actors->actor(),
                before: ['secret_version' => (int) $row->secret_version, 'overlap' => true],
                after: ['secret_version' => $next, 'overlap' => $overlap],
            );

            return $next;
        });
    }

    /**
     * `null` is always valid — unconfigured — and left alone (PR #96 review).
     * The message never echoes `$customerRefPrefix` back: it travels to the
     * log, `failed_jobs` and error reports, the same reason
     * `Customers\Domain\ExternalRef::assertValid()` does not quote its input
     * either, and nothing says a caller's typo in this field is not,
     * occasionally, something that should not have been typed there at all.
     */
    private function assertValidCustomerRefPrefix(?string $customerRefPrefix): void
    {
        if ($customerRefPrefix === null) {
            return;
        }

        if (strlen($customerRefPrefix) > 50) {
            // The column's width, said as a sentence — same reason as the
            // URL length check above.
            throw new InvalidArgumentException('A customer_ref prefix is at most 50 characters.');
        }

        if (preg_match(self::CUSTOMER_REF_PREFIX_FORMAT, $customerRefPrefix) !== 1) {
            throw new InvalidArgumentException(
                "A customer_ref prefix is a lowercase slug — expected to match '^[a-z][a-z0-9-]*$'."
            );
        }
    }

    private function hydrate(object $row): WebhookEndpoint
    {
        /** @var list<string> $names */
        $names = json_decode((string) $row->event_names, true) ?: [];

        return new WebhookEndpoint(
            id: (string) $row->id,
            url: (string) $row->url,
            eventNames: $names,
            secretVersion: (int) $row->secret_version,
            active: (bool) $row->active,
            description: $row->description === null ? null : (string) $row->description,
            rotatedAt: $row->secret_rotated_at === null ? null : Carbon::parse((string) $row->secret_rotated_at),
            customerRefPrefix: $row->customer_ref_prefix === null ? null : (string) $row->customer_ref_prefix,
        );
    }

    private function endpoints(): Builder
    {
        return $this->database->connection()->table('webhook_endpoints');
    }
}
