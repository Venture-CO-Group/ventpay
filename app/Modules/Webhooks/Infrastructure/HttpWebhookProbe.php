<?php

declare(strict_types=1);

namespace App\Modules\Webhooks\Infrastructure;

use App\Modules\Platform\Domain\Contracts\AuditLog;
use App\Modules\Platform\Domain\Contracts\Authorization;
use App\Modules\Platform\Domain\Contracts\CurrentActor;
use App\Modules\Platform\Domain\Contracts\TenantContext;
use App\Modules\Webhooks\Domain\Contracts\OutboundAddresses;
use App\Modules\Webhooks\Domain\Contracts\WebhookEndpoints;
use App\Modules\Webhooks\Domain\Contracts\WebhookProbe;
use App\Modules\Webhooks\Domain\EndpointSecret;
use App\Modules\Webhooks\Domain\ProbeResult;
use App\Modules\Webhooks\Domain\PublishedPayload;
use App\Modules\Webhooks\Domain\WebhookEndpoint;
use App\Modules\Webhooks\Domain\WebhookSignature;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\Date;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Str;
use InvalidArgumentException;
use Throwable;

/**
 * The wizard's "send a test event" button (ADR 0003 §2 step 7).
 *
 * Two requests, both synchronous, neither retried and neither stored in
 * `webhook_deliveries`: a correctly signed `webhook.test` and a deliberately
 * mis-signed one, built from the SAME construction `HttpWebhookSender` signs
 * real deliveries with (`WebhookSignature::sign()`) — `t=<unix>,v1=<hex
 * sha256>` over `timestamp.document`, the endpoint's CURRENT key version.
 *
 * Gated behind `admin` (B3, wizard packet 1 review): a probe is two live
 * HTTP requests to an address the caller names, and an endpoint registration
 * sits behind the same role. Every call is audited with the endpoint id and
 * the result, whatever the outcome — including a refusal that never sent a
 * request.
 *
 * The two legs are built so the probe cannot be gamed by a consumer that
 * special-cases the shape of a probe rather than actually verifying a
 * signature (SHOULD #1): neither leg's body names which one it is, and each
 * carries its OWN random `nonce` (owner review, PR #97) rather than a single
 * value shared between them — a consumer deduplicating on a body hash or on
 * the nonce itself must not be able to treat the two legs as one request,
 * answer it once, and have that one answer counted for both. Both legs carry
 * `X-VentPay-Attempt: 1`, and the tampered leg's signature covers bytes that
 * are never actually sent (a fresh random 32 bytes, hex-encoded) under its
 * own timestamp, rather than reusing the valid leg's signature over the
 * valid body. A consumer that recomputes the HMAC over what it received
 * rejects it (4xx → `Passed`); one that does not verify at all accepts it
 * regardless (2xx → `SignatureUnverified`, the blocking outcome). A 3xx or
 * 5xx answer, or a timeout, is `Failed` on either leg — it proves nothing
 * about signature verification either way.
 */
final readonly class HttpWebhookProbe implements WebhookProbe
{
    public function __construct(
        private WebhookEndpoints $endpoints,
        private EndpointSecret $secrets,
        private OutboundAddresses $addresses,
        private PublishedPayload $published,
        private Authorization $authorization,
        private AuditLog $audit,
        private CurrentActor $actors,
        private TenantContext $tenants,
    ) {}

    public function probe(string $endpointId, ?string $setupId = null): ProbeResult
    {
        // The same gate `WebhookEndpoints::register()` sits behind: where
        // events go, and now whether a live request is sent to try it, is
        // the same decision class.
        $this->authorization->require('admin', 'webhook_endpoint.probe');

        $endpoint = $this->endpoints->find($endpointId);

        $result = $this->run($endpoint, $setupId);

        $this->audit->record(
            action: 'webhook_endpoint.probed',
            resourceType: 'webhook_endpoint',
            resourceId: $endpoint->id,
            actor: $this->actors->actor(),
            changes: ['result' => $result->value],
        );

        return $result;
    }

    private function run(WebhookEndpoint $endpoint, ?string $setupId): ProbeResult
    {
        if (! $endpoint->active) {
            // No request sent: an inactive endpoint proves nothing about
            // what a live consumer would do, and the switch is the same
            // kill `HttpWebhookSender::attempt()` already honours for real
            // deliveries.
            return $this->failed($endpoint->id, 'endpoint_inactive');
        }

        if ($this->throttled()) {
            return $this->failed($endpoint->id, 'rate_limited');
        }

        try {
            // The same guard the real delivery path re-checks at send time
            // (`HttpWebhookSender::attempt()`) — a probe under a looser rule
            // would prove nothing about what actually ships, and an endpoint
            // whose DNS now resolves inward must fail the same way a real
            // delivery would.
            $pin = $this->addresses->pinFor($endpoint->url);
        } catch (InvalidArgumentException) {
            return $this->failed($endpoint->id, 'address_refused');
        }

        $secret = $this->secrets->for($endpoint->id, $endpoint->secretVersion);

        $validDocument = $this->document($setupId);
        $validTimestamp = Date::now()->getTimestamp();
        $validStatus = $this->send($endpoint, $validTimestamp, $validDocument, $validDocument, $secret, $pin);

        if ($validStatus === null) {
            return $this->failed($endpoint->id, 'valid_leg_unreachable');
        }

        if ($validStatus < 200 || $validStatus >= 300) {
            // The valid leg already failed; the tampered leg is not even
            // attempted — it cannot tell us anything about signature
            // verification on an endpoint that is not answering correctly in
            // the first place.
            return $this->failed($endpoint->id, 'valid_leg_failed');
        }

        // The SAME SHAPE as the valid leg — nothing in the body says which
        // leg this is — but its OWN nonce (owner review, PR #97): a
        // consumer that deduplicates on a body hash, or on the nonce itself,
        // must not be able to treat the two legs as one request and fake a
        // `passed` outcome by answering the first and reusing that answer
        // for the second. Signed over bytes that are never actually sent (a
        // fresh random value), under its own timestamp, rather than reusing
        // the valid leg's signature over the valid body.
        $tamperedDocument = $this->document($setupId);
        $tamperedTimestamp = Date::now()->getTimestamp();
        $neverSent = bin2hex(random_bytes(32));
        $tamperedStatus = $this->send($endpoint, $tamperedTimestamp, $tamperedDocument, $neverSent, $secret, $pin);

        return match (true) {
            $tamperedStatus === null => $this->failed($endpoint->id, 'tampered_leg_unreachable'),
            $tamperedStatus >= 200 && $tamperedStatus < 300 => ProbeResult::SignatureUnverified,
            $tamperedStatus >= 400 && $tamperedStatus < 500 => ProbeResult::Passed,
            // 3xx or 5xx: inconclusive either way, not a pass.
            default => $this->failed($endpoint->id, 'tampered_leg_unexpected_status'),
        };
    }

    private function failed(string $endpointId, string $reason): ProbeResult
    {
        $this->logFailure($endpointId, $reason);

        return ProbeResult::Failed;
    }

    /**
     * A per-tenant ceiling. A probe is two live, SSRF-guarded but otherwise
     * unlimited HTTP requests to an address the caller names — without one,
     * `admin` is the ability to run an outbound request generator against
     * any https address the guard allows.
     */
    private function throttled(): bool
    {
        $key = 'ventpay:webhook-probe:'.$this->tenants->id();
        $limit = (int) Config::get('ventpay.webhooks.probe_rate_limit_per_minute', 5);

        if (RateLimiter::tooManyAttempts($key, $limit)) {
            return true;
        }

        RateLimiter::hit($key, 60);

        return false;
    }

    /**
     * @param  string  $signedOver  the bytes both signatures cover: the
     *                              document itself on the valid leg, bytes
     *                              never sent on the tampered one — so the
     *                              v1 AND the v2 signature are wrong there
     *                              (Vemoa M3.4: a consumer that checks only
     *                              v2 is probed as honestly as one on v1)
     * @return int|null the HTTP status, or null when the request could not
     *                  even be attempted (timeout, connection failure)
     */
    private function send(WebhookEndpoint $endpoint, int $timestamp, string $document, string $signedOver, string $secret, ?string $pin): ?int
    {
        $eventId = (string) Str::uuid();
        $signature = WebhookSignature::sign($timestamp, $signedOver, $secret);
        $signatureV2 = WebhookSignature::signV2($timestamp, $eventId, 'webhook.test', $signedOver, $secret);

        try {
            // Pinned to the address the guard just passed (#102), both legs.
            $response = Http::withOptions($pin === null ? [] : ['curl' => [CURLOPT_RESOLVE => [$pin]]])->withHeaders([
                'Content-Type' => 'application/json',
                'X-VentPay-Event' => 'webhook.test',
                'X-VentPay-Event-Id' => $eventId,
                'X-VentPay-Delivery' => (string) Str::uuid(),
                // Always "1" on both legs: neither is a retry, and a header
                // that said otherwise would just move the "which leg is
                // this" label from the body to a header instead of removing
                // it.
                'X-VentPay-Attempt' => '1',
                'X-VentPay-Key-Version' => (string) $endpoint->secretVersion,
                'X-VentPay-Signature' => 't='.$timestamp.',v1='.$signature,
                'X-VentPay-Signature-V2' => 't='.$timestamp.',v2='.$signatureV2,
            ])
                // Shorter than a real delivery's: the wizard screen is a
                // person waiting for an answer, not a retry ladder.
                ->timeout((int) Config::get('ventpay.webhooks.probe_timeout_seconds', 5))
                ->connectTimeout((int) Config::get('ventpay.webhooks.probe_connect_timeout_seconds', 3))
                // The https rule, and no redirect followed — the same reason
                // `HttpWebhookSender::attempt()` refuses one: a 302 to an
                // internal address would carry a signed payload straight
                // past the address guard this probe just ran.
                ->withoutRedirecting()
                ->withBody($document, 'application/json')
                ->post($endpoint->url);
        } catch (ConnectionException) {
            return null;
        } catch (Throwable) {
            return null;
        }

        return $response->status();
    }

    private function document(?string $setupId): string
    {
        $raw = [
            'event' => 'webhook.test',
            'test' => true,
            // Freshly generated on EVERY call — one per leg, never shared
            // between the two (owner review, PR #97): a value common to both
            // legs would let a consumer that deduplicates on it, or on a
            // body hash, treat them as one request and answer only once,
            // faking a `passed` result. Never says which leg it is either
            // (SHOULD #1): the body is identical in shape for both, so a
            // consumer cannot special-case the "valid" one instead of
            // verifying the signature.
            'nonce' => (string) Str::uuid(),
            'setup_id' => $setupId,
        ];

        // Through the same allow-list the real deliveries go through
        // (`PublishedPayload::of()`), so `webhook.test`'s shape is held to
        // the same promise `published_fields` makes for every other event.
        return (string) json_encode($this->published->of('webhook.test', $raw));
    }

    /**
     * A closed reason code and the endpoint id — never a URL, a response
     * body or an exception message, all of which belong to the consumer the
     * caller named, not to us.
     */
    private function logFailure(string $endpointId, string $reason): void
    {
        Log::warning('A webhook probe failed.', ['endpoint_id' => $endpointId, 'reason' => $reason]);
    }
}
