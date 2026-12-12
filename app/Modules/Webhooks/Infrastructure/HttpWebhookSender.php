<?php

declare(strict_types=1);

namespace App\Modules\Webhooks\Infrastructure;

use App\Modules\Platform\Domain\Contracts\TenantContext;
use App\Modules\Webhooks\Application\DeliverWebhook;
use App\Modules\Webhooks\Domain\Contracts\OutboundAddresses;
use App\Modules\Webhooks\Domain\Contracts\WebhookEndpoints;
use App\Modules\Webhooks\Domain\Contracts\WebhookSender;
use App\Modules\Webhooks\Domain\EndpointSecret;
use App\Modules\Webhooks\Domain\PublishedPayload;
use App\Modules\Webhooks\Domain\WebhookEndpoint;
use App\Modules\Webhooks\Domain\WebhookSignature;
use App\Support\Logging\SafeReason;
use Illuminate\Database\DatabaseManager;
use Illuminate\Database\Query\Builder;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\Date;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Throwable;

/**
 * Delivery, signed and retried (specifikáció 19.2).
 *
 * Two steps on purpose. `fanOut` only WRITES — one row per endpoint that wants
 * the event — and the sending happens later, on its own queue. A send inside
 * whatever raised the event would put a stranger's response time inside our
 * transaction, and a consumer that hangs for thirty seconds would hold a
 * subscription change open for thirty seconds.
 *
 * The signature covers the timestamp AND the body, in that order, separated by
 * a dot — the same construction the inbound Stripe verifier checks, so the
 * family applications implement one thing and not two. Signing the body alone
 * would make a captured request replayable for ever.
 *
 * Nothing here promises ORDER. Two events for the same subscription can arrive
 * the other way round, because a failed first attempt waits a minute while the
 * second succeeds immediately. The consumer is told to be idempotent and to
 * key on the event id, which is a promise we can keep; ordering across a
 * retrying network is not.
 */
final readonly class HttpWebhookSender implements WebhookSender
{
    private const SNIPPET = 500;

    /**
     * The placeholder `ventpay:forget-customer` leaves inside an
     * already-stored delivery's payload (`VentpayForgetCustomerCommand`) —
     * same literal, kept here rather than imported, because a console
     * command is not a Domain contract and this class does not cross a
     * module boundary to read one.
     */
    private const FORGOTTEN_CUSTOMER_REF = '[forgotten]';

    public function __construct(
        private DatabaseManager $database,
        private TenantContext $tenants,
        private WebhookEndpoints $endpoints,
        private EndpointSecret $secrets,
        private OutboundAddresses $addresses,
        private PublishedPayload $published,
    ) {}

    public function fanOut(string $eventName, array $payload, string $eventId): int
    {
        // Computed ONCE, before the loop, and the only payload anything below
        // this line ever looks at again (PR #96 review). The filter has to
        // judge exactly what `record()` stores and a consumer receives — a
        // `customer_ref` an event's `published_fields` never listed (3.0.0,
        // HUMAN-QUEUE #64) does not leave the building either way, and a
        // filter reading the RAW payload would refuse a delivery over a field
        // nobody was ever going to see.
        $published = $this->published->of($eventName, $payload);
        $recorded = 0;

        foreach ($this->endpoints->listeningFor($eventName) as $endpoint) {
            if (! $this->wantsCustomerRef($endpoint, $published)) {
                continue;
            }

            if ($this->record($endpoint, $eventName, $published, $eventId)) {
                $recorded++;
            }
        }

        if ($recorded > 0) {
            // Straight away, on its own queue. The sweep runs once a minute
            // and the latency budget is ten seconds at p95 — a sweep alone
            // cannot meet that however fast the HTTP call is. The sweep stays
            // as the net under the retries and under anything this dispatch
            // loses.
            // After the commit. `fanOut` runs inside whatever transaction
            // raised the event, and a job that starts before that commits
            // finds no row — the ten-second budget, which is the ONLY reason
            // for dispatching at all, would silently fall back to the
            // once-a-minute sweep.
            DeliverWebhook::dispatch($this->tenants->id(), $this->tenants->mode())->afterCommit();
        }

        return $recorded;
    }

    public function deliverDue(?int $batch = null): int
    {
        $due = $this->deliveries()
            ->where('status', 'pending')
            ->where(fn (Builder $q) => $q->whereNull('next_attempt_at')->orWhere('next_attempt_at', '<=', Date::now()))
            ->orderBy('created_at')
            ->orderBy('id')
            ->limit($batch ?? (int) Config::get('ventpay.webhooks.batch', 100))
            ->get();

        $delivered = 0;

        foreach ($due as $row) {
            try {
                if (! $this->claim($row)) {
                    // Somebody else took it. The immediate job and the sweep
                    // see the same due row, and without a claim both would
                    // POST it and both would write "attempt 1" — the consumer
                    // gets two copies, and the ladder counts one outage as
                    // one attempt when it was two.
                    continue;
                }

                if ($this->attempt($row)) {
                    $delivered++;
                }
            } catch (Throwable $e) {
                // One endpoint's trouble is not every endpoint's. Without this
                // the first consumer with a broken TLS chain stops the sweep,
                // and every tenant behind it waits for somebody to notice.
                Log::error('A webhook delivery could not be attempted.', [
                    'delivery_id' => (string) $row->id,
                    'exception' => $e::class,
                ]);
            }
        }

        return $delivered;
    }

    /**
     * Take this delivery, if nobody else has.
     *
     * A conditional update on the attempt count, the same shape the outbox
     * relay claims with: whoever moves the counter first owns the attempt, and
     * the loser skips rather than sending a second copy. The counter is bumped
     * here rather than after the HTTP call for the same reason a lease is
     * taken before the work and not after — a worker killed mid-call must not
     * leave the row looking untouched.
     */
    private function claim(object $row): bool
    {
        // A LEASE, not just a counter bump. Moving the attempt count alone
        // left the row `pending` with a past due time for the whole length of
        // the HTTP call — so a sweep starting a second later read it, claimed
        // it at the new count, and sent a second copy. That is the ordinary
        // overlap of the immediate job and the once-a-minute sweep, not an
        // exotic race. Pushing the due time past the call's own timeout means
        // whoever holds it holds it alone, and a worker killed mid-call gets
        // its row back after the lease rather than immediately.
        $lease = (int) Config::get('ventpay.webhooks.timeout_seconds', 10)
            + (int) Config::get('ventpay.webhooks.lease_margin_seconds', 20);

        return $this->deliveries()
            ->where('id', $row->id)
            ->where('status', 'pending')
            ->where('attempts', (int) $row->attempts)
            ->update([
                'attempts' => (int) $row->attempts + 1,
                'next_attempt_at' => Date::now()->addSeconds($lease),
                'updated_at' => Date::now(),
            ]) === 1;
    }

    /**
     * Whether this endpoint may see THIS event's `customer_ref`
     * (HUMAN-QUEUE #101) — a filter on top of `listeningFor()`'s event-name
     * subscription, not a replacement for it.
     *
     * `$payload` is always the PUBLISHED payload — `fanOut()`'s `$published`
     * at enqueue time, or `attempt()`'s re-decoded `webhook_deliveries.payload`
     * at send time (PR #96 review) — never the outbox's raw one. A
     * `customer_ref` an event's `published_fields` (3.0.0) never listed does
     * not leave the building either way, so there is nothing for this filter
     * to judge it on; deciding from the raw payload would refuse a delivery
     * over a field no consumer was ever going to receive.
     *
     * An endpoint with no `customerRefPrefix` is unconfigured, and keeps the
     * behaviour every endpoint had before this filter existed: it sees
     * everything it is subscribed to, `customer_ref` included.
     *
     * An endpoint WITH a prefix narrows that, and only for events that carry
     * a `customer_ref` key at all:
     *
     * - the key is ABSENT — another event type, or a `subscription.*`/
     *   `entitlement.changed` payload from before M6 family-integration —
     *   and the filter cannot decide, so it does not: delivered, same as to
     *   an unconfigured endpoint (docs/webhook-consumers.md 3.0.4).
     * - the value is `null` (the customer carries no reference) or
     *   `'[forgotten]'` (the customer did, and was forgotten): withheld. A
     *   prefixed endpoint claims ownership of references shaped
     *   `<its-prefix>:…`; neither value is one, and an app cannot own a
     *   reference it was never given.
     * - anything else: delivered only if it reads `<prefix>:`, the exact
     *   prefix and the separator — `ventcookie` must not match
     *   `ventcookie2:…`, another app's own reference. An empty string reads
     *   the same way: it starts with no prefix's `:`, so it falls out here
     *   with no special case of its own.
     *
     * @param  array<string, mixed>  $payload
     */
    private function wantsCustomerRef(WebhookEndpoint $endpoint, array $payload): bool
    {
        if ($endpoint->customerRefPrefix === null) {
            return true;
        }

        // A merchant's own reference is held to the same prefix (ADR 0012
        // 13.): an app sees only its own merchants, `merchant.updated`
        // included, which carries no `customer_ref` at all.
        if (array_key_exists('merchant_ref', $payload)
            && ! (is_string($payload['merchant_ref']) && str_starts_with($payload['merchant_ref'], $endpoint->customerRefPrefix.':'))) {
            return false;
        }

        if (! array_key_exists('customer_ref', $payload)) {
            return true;
        }

        $customerRef = $payload['customer_ref'];

        if ($customerRef === null || $customerRef === self::FORGOTTEN_CUSTOMER_REF) {
            return false;
        }

        return is_string($customerRef) && str_starts_with($customerRef, $endpoint->customerRefPrefix.':');
    }

    /**
     * `$published` is already `PublishedPayload::of($eventName, …)` — the
     * event's recorded field list applied once in `fanOut()` (HUMAN-QUEUE
     * #64), not the outbox's raw payload — and stored exactly as given.
     *
     * @param  array<string, mixed>  $published
     */
    private function record(WebhookEndpoint $endpoint, string $eventName, array $published, string $eventId): bool
    {
        $now = Date::now();

        try {
            // On a savepoint: a failed INSERT aborts the whole PostgreSQL
            // transaction, and the caller of `fanOut` is usually inside one.
            // Without it the duplicate — which is the normal working of an
            // at-least-once relay — would take the caller's transaction down
            // with it.
            $this->database->connection()->transaction(fn () => $this->deliveries()->insert([
                'id' => (string) Str::uuid(),
                'tenant_id' => $this->tenants->id(),
                'endpoint_id' => $endpoint->id,
                'event_id' => $eventId,
                'event_name' => $eventName,
                'payload' => json_encode($published),
                'status' => 'pending',
                'attempts' => 0,
                'next_attempt_at' => $now,
                'created_at' => $now,
                'updated_at' => $now,
            ]));
        } catch (UniqueConstraintViolationException) {
            // Already queued for this endpoint. The relay is at-least-once, so
            // this is expected traffic rather than a fault.
            return false;
        }

        return true;
    }

    private function attempt(object $row): bool
    {
        // The claim already moved the counter to this value; the writes below
        // restate it rather than incrementing again, so a lost update cannot
        // turn two attempts into three.
        $attempts = (int) $row->attempts + 1;

        try {
            $endpoint = $this->endpoints->find((string) $row->endpoint_id);
        } catch (Throwable $e) {
            // Inside the guard, not before it. Outside, a throw here left the
            // row claimed with no status and no new time — the same "never
            // moves, retries for ever" shape the connection error had, just
            // slower. Unreachable today, because the composite foreign key
            // makes an orphaned delivery impossible; the shape is what gets
            // removed.
            $this->fail($row, $attempts, null, $e::class, 'unattemptable');

            return false;
        }

        if (! $endpoint->active) {
            // Switched off between the queueing and now. The switch is the
            // only kill this has: an endpoint whose consumer was compromised,
            // or whose URL was a typo, would otherwise keep receiving signed,
            // real payloads for the length of the ladder — some thirty-six
            // hours after somebody pressed stop. Rotating the key does not
            // help either; a signature is not encryption, and the payload
            // still arrives.
            $this->stop($row, $attempts, 'endpoint_inactive');

            return false;
        }

        $document = (string) $row->payload;
        $decoded = (array) json_decode($document, true);

        if ($endpoint->customerRefPrefix !== null && ($decoded['customer_ref'] ?? null) === self::FORGOTTEN_CUSTOMER_REF) {
            // Distinguished from the generic mismatch below (PR #96 review,
            // round 2): `ventpay:forget-customer` rewrote this ALREADY-QUEUED
            // delivery's `customer_ref` while it sat waiting, the same way it
            // rewrites `outbox_events`. The row still must not be sent — a
            // forgotten customer's reference is nobody's to receive — but the
            // cause is not that another app's reference slipped in here; it
            // is that this one no longer exists. `customer_ref_prefix_mismatch`
            // would tell whoever reads the dead letter the wrong story.
            $this->stop($row, $attempts, 'customer_forgotten');

            return false;
        }

        if (! $this->wantsCustomerRef($endpoint, $decoded)) {
            // The prefix was set — or changed — AFTER this delivery was
            // queued (`setCustomerRefPrefix`, PR #96 review): `fanOut()`
            // decided under the OLD configuration, and the row has been
            // sitting there since. Sending it now would hand another app's
            // `customer_ref` to an endpoint that no longer claims it, which
            // is exactly what the filter exists to prevent — so this stops
            // the row the same way `endpoint_inactive` does, rather than
            // sending it or retrying.
            $this->stop($row, $attempts, 'customer_ref_prefix_mismatch');

            return false;
        }

        $timestamp = Date::now()->getTimestamp();

        try {
            // Again, at delivery. Registration checked what DNS said then; a
            // name can be repointed at 127.0.0.1 afterwards, and the endpoint
            // row would not change at all.
            // And pinned (#102): the connection goes to the address just
            // checked, not to whatever a second lookup answers.
            $pin = $this->addresses->pinFor($endpoint->url);

            $response = Http::withOptions($pin === null ? [] : ['curl' => [CURLOPT_RESOLVE => [$pin]]])->withHeaders([
                'Content-Type' => 'application/json',
                'X-VentPay-Event' => (string) $row->event_name,
                // The id the consumer deduplicates on. It is the same across
                // every attempt and every redelivery, which is what makes "be
                // idempotent" advice somebody can actually follow.
                'X-VentPay-Event-Id' => (string) $row->event_id,
                // Which attempt this is, so support can answer "which one did
                // you see" without guessing.
                'X-VentPay-Delivery' => (string) $row->id,
                'X-VentPay-Attempt' => (string) $attempts,
                // Which key SHOULD verify. During a rotation window two
                // signatures go out, and without this the consumer cannot log
                // which one worked — precisely when that is the question.
                'X-VentPay-Key-Version' => (string) $endpoint->secretVersion,
                'X-VentPay-Signature' => $this->signature($endpoint, $timestamp, $document),
                // The same timestamp and keys, with the event id and type
                // signed in (webhook-consumers.md 1.1, Vemoa M3.4): beside
                // v1, never instead of it — every consumer verifying v1 today
                // keeps working unchanged.
                'X-VentPay-Signature-V2' => $this->signatureV2(
                    $endpoint,
                    $timestamp,
                    (string) $row->event_id,
                    (string) $row->event_name,
                    $document,
                ),
            ])
                ->timeout((int) Config::get('ventpay.webhooks.timeout_seconds', 10))
                // Never follow one. The https rule holds for the FIRST hop
                // only; a redirect to http:// — or to a link-local address —
                // would walk straight past both the schema check and the
                // address guard, carrying a signed payload with it.
                ->withoutRedirecting()
                ->withBody($document, 'application/json')
                ->post($endpoint->url);
        } catch (ConnectionException $e) {
            // A timeout, a dead name, an expired certificate — the ordinary
            // shapes of a consumer outage, and every one of them THROWS rather
            // than returning a response. Uncaught, this skipped the ladder
            // entirely: attempts never grew, the next attempt never moved, and
            // the delivery stayed due for ever. Measured: ten sweeps over
            // twenty simulated hours left attempts at zero and nothing dead
            // lettered. Worse, those rows sort first, so a hundred of them
            // starve the tenant's whole outbound channel in silence.
            //
            // The message, not the exception: a connection failure says which
            // host and why, and that is what somebody reads at three in the
            // morning. It names our own outbound target, nothing of anybody's
            // data.
            $this->fail($row, $attempts, null, SafeReason::of($e), 'connection_error');

            return false;
        } catch (Throwable $e) {
            // Anything else — an unsignable endpoint, a malformed URL that got
            // past registration. Same reason: a delivery that cannot even be
            // attempted has to move down the ladder, or it is attempted for
            // ever.
            $this->fail($row, $attempts, null, $e::class, 'unattemptable');

            return false;
        }

        if ($response->successful()) {
            $this->deliveries()->where('id', $row->id)->update([
                'status' => 'delivered',
                'attempts' => $attempts,
                'delivered_at' => Date::now(),
                'next_attempt_at' => null,
                'response_status' => $response->status(),
                // Nothing kept on success. A snippet is only ever read to see
                // WHY a delivery failed, and a consumer's response body is
                // their payload, not ours — holding it when it answers no
                // question is exposure for nothing.
                'response_snippet' => null,
                'updated_at' => Date::now(),
            ]);

            return true;
        }

        $this->fail($row, $attempts, $response->status(), $response->body(), 'http_'.$response->status());

        return false;
    }

    /**
     * End a delivery that must not be attempted again, whatever the ladder says.
     */
    private function stop(object $row, int $attempts, string $failure): void
    {
        $this->deliveries()->where('id', $row->id)->update([
            'status' => 'dead_lettered',
            'attempts' => $attempts,
            'next_attempt_at' => null,
            'dead_lettered_at' => Date::now(),
            'failure' => $failure,
            'updated_at' => Date::now(),
        ]);
    }

    private function fail(object $row, int $attempts, ?int $status, string $text, string $failure): void
    {
        /** @var list<int> $ladder */
        $ladder = Config::get('ventpay.webhooks.retry_minutes', []);

        // The ladder has as many rungs as it has; past the last one there is
        // nowhere to step. A delivery that retried for ever would keep a dead
        // consumer's queue growing and would never be looked at, because
        // nothing would ever say it had stopped.
        $next = $ladder[$attempts - 1] ?? null;

        $this->deliveries()->where('id', $row->id)->update($next === null
            ? [
                'status' => 'dead_lettered',
                'attempts' => $attempts,
                'next_attempt_at' => null,
                'dead_lettered_at' => Date::now(),
                'response_status' => $status,
                'response_snippet' => $this->snippet($text),
                'failure' => $failure,
                'updated_at' => Date::now(),
            ]
            : [
                'attempts' => $attempts,
                'next_attempt_at' => Date::now()->addMinutes($next),
                'response_status' => $status,
                'response_snippet' => $this->snippet($text),
                'failure' => $failure,
                'updated_at' => Date::now(),
            ]);
    }

    /**
     * `t=<unix>,v1=<current>[,v1=<previous>]`.
     *
     * Two signatures during a rotation, the way the inbound verifier already
     * accepts several — and for the same reason. With one, rotation is a hard
     * cut: the consumer has to swap keys in the same instant we do, and
     * anything in flight fails all the way to the dead letter. The consumer
     * accepts a delivery if ANY `v1` matches, which is what makes the changeover
     * a window rather than a moment.
     *
     * The previous key is offered only while the endpoint is inside the
     * overlap. A key that is accepted for ever is not rotated, it is
     * duplicated.
     */
    private function signature(WebhookEndpoint $endpoint, int $timestamp, string $document): string
    {
        $signatures = [];

        foreach ($this->versionsFor($endpoint) as $version) {
            $secret = $this->secrets->for($endpoint->id, $version);
            $signatures[] = 'v1='.WebhookSignature::sign($timestamp, $document, $secret);
        }

        return 't='.$timestamp.','.implode(',', $signatures);
    }

    /**
     * `t=<unix>,v2=<current>[,v2=<previous>]` — the v1 header's twin over
     * `"{t}\n{event_id}\n{event_type}\n{body}"`, under the same keys and
     * the same rotation window.
     */
    private function signatureV2(WebhookEndpoint $endpoint, int $timestamp, string $eventId, string $eventType, string $document): string
    {
        $signatures = [];

        foreach ($this->versionsFor($endpoint) as $version) {
            $secret = $this->secrets->for($endpoint->id, $version);
            $signatures[] = 'v2='.WebhookSignature::signV2($timestamp, $eventId, $eventType, $document, $secret);
        }

        return 't='.$timestamp.','.implode(',', $signatures);
    }

    /**
     * The key versions a consumer may verify with right now.
     *
     * @return list<int>
     */
    private function versionsFor(WebhookEndpoint $endpoint): array
    {
        if ($endpoint->secretVersion <= 1 || $endpoint->rotatedAt === null) {
            return [$endpoint->secretVersion];
        }

        $hours = (int) Config::get('ventpay.webhooks.rotation_overlap_hours', 24);

        return $endpoint->rotatedAt->addHours($hours)->isFuture()
            ? [$endpoint->secretVersion, $endpoint->secretVersion - 1]
            : [$endpoint->secretVersion];
    }

    /**
     * A response body is SOMEBODY ELSE'S payload.
     *
     * Kept whole it would put another system's personal data in our tables,
     * with no retention rule and no deletion path — and it is only ever read
     * to see why a delivery failed, which the first few hundred characters
     * answer.
     */
    private function snippet(string $text): ?string
    {
        $text = trim($text);

        return $text === '' ? null : Str::limit($text, self::SNIPPET - 3, '...');
    }

    private function deliveries(): Builder
    {
        return $this->database->connection()->table('webhook_deliveries');
    }
}
