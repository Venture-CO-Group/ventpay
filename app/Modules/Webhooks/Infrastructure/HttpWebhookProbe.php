<?php

declare(strict_types=1);

namespace App\Modules\Webhooks\Infrastructure;

use App\Modules\Webhooks\Domain\Contracts\OutboundAddresses;
use App\Modules\Webhooks\Domain\Contracts\WebhookEndpoints;
use App\Modules\Webhooks\Domain\Contracts\WebhookProbe;
use App\Modules\Webhooks\Domain\EndpointSecret;
use App\Modules\Webhooks\Domain\ProbeResult;
use App\Modules\Webhooks\Domain\PublishedPayload;
use App\Modules\Webhooks\Domain\WebhookEndpoint;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\Date;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use InvalidArgumentException;
use Throwable;

/**
 * The wizard's "send a test event" button (ADR 0003 §2 step 7).
 *
 * Two requests, both synchronous, neither retried and neither stored in
 * `webhook_deliveries`: a correctly signed `webhook.test` and a deliberately
 * mis-signed one, built from the SAME construction `HttpWebhookSender` signs
 * real deliveries with — `t=<unix>,v1=<hex sha256>` over `timestamp.document`,
 * the endpoint's CURRENT key version.
 */
final readonly class HttpWebhookProbe implements WebhookProbe
{
    public function __construct(
        private WebhookEndpoints $endpoints,
        private EndpointSecret $secrets,
        private OutboundAddresses $addresses,
        private PublishedPayload $published,
    ) {}

    public function probe(string $endpointId, ?string $setupId = null): ProbeResult
    {
        $endpoint = $this->endpoints->find($endpointId);

        try {
            // The same guard the real delivery path re-checks at send time
            // (`HttpWebhookSender::attempt()`) — a probe under a looser rule
            // would prove nothing about what actually ships, and an endpoint
            // whose DNS now resolves inward must fail the same way a real
            // delivery would.
            $this->addresses->assertDeliverable($endpoint->url);
        } catch (InvalidArgumentException) {
            return ProbeResult::Failed;
        }

        $timestamp = Date::now()->getTimestamp();
        $secret = $this->secrets->for($endpoint->id, $endpoint->secretVersion);

        $validDocument = $this->document(true, $setupId);
        $tamperedDocument = $this->document(false, $setupId);

        $validSignature = $this->signature($timestamp, $validDocument, $secret);

        // Deliberately mis-signed: a signature that WOULD verify the valid
        // document, sent alongside the tampered one instead. A consumer
        // recomputing the HMAC over the bytes it actually received sees a
        // mismatch — exactly the shape a captured-and-replayed or
        // hand-edited payload takes, which is what this is testing for.
        $tamperedSignature = $validSignature;

        $validSent = $this->send($endpoint, $timestamp, $validDocument, $validSignature, attempt: 'valid');

        if ($validSent === null || ! $validSent) {
            return ProbeResult::Failed;
        }

        $tamperedSent = $this->send($endpoint, $timestamp, $tamperedDocument, $tamperedSignature, attempt: 'tampered');

        if ($tamperedSent === null) {
            // The valid leg already succeeded; an unreachable tampered leg
            // (a timeout between the two requests) is still the delivery
            // path failing, not a signature question.
            return ProbeResult::Failed;
        }

        return $tamperedSent ? ProbeResult::SignatureUnverified : ProbeResult::Passed;
    }

    /**
     * @return bool|null null when the request could not even be attempted
     *                   (timeout, connection failure) — distinct from a
     *                   non-2xx answer
     */
    private function send(WebhookEndpoint $endpoint, int $timestamp, string $document, string $signature, string $attempt): ?bool
    {
        try {
            $response = Http::withHeaders([
                'Content-Type' => 'application/json',
                'X-VentPay-Event' => 'webhook.test',
                'X-VentPay-Event-Id' => (string) Str::uuid(),
                'X-VentPay-Delivery' => (string) Str::uuid(),
                'X-VentPay-Attempt' => $attempt,
                'X-VentPay-Key-Version' => (string) $endpoint->secretVersion,
                'X-VentPay-Signature' => 't='.$timestamp.',v1='.$signature,
            ])
                ->timeout((int) Config::get('ventpay.webhooks.timeout_seconds', 10))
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

        return $response->successful();
    }

    private function document(bool $valid, ?string $setupId): string
    {
        $raw = ['test' => true, 'probe' => $valid ? 'valid' : 'tampered', 'setup_id' => $setupId];

        // Through the same allow-list the real deliveries go through
        // (`PublishedPayload::of()`), so `webhook.test`'s shape is held to
        // the same promise `published_fields` makes for every other event.
        return (string) json_encode($this->published->of('webhook.test', $raw));
    }

    private function signature(int $timestamp, string $document, string $secret): string
    {
        return hash_hmac('sha256', $timestamp.'.'.$document, $secret);
    }
}
