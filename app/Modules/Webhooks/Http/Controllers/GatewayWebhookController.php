<?php

declare(strict_types=1);

namespace App\Modules\Webhooks\Http\Controllers;

use App\Modules\Payments\Domain\Gateway\GatewayEvent;
use App\Modules\Payments\Domain\Gateway\WebhookVerification;
use App\Modules\Webhooks\Application\ProcessGatewayEvent;
use App\Modules\Webhooks\Domain\Contracts\GatewayEvents;
use App\Modules\Webhooks\Domain\Contracts\WebhookGateways;
use App\Support\Logging\SafeReason;
use Closure;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\Log;
use InvalidArgumentException;
use RuntimeException;

/**
 * Specifikáció 12.5, in the order the rule states it:
 * signature → raw storage → immediate 200 → asynchronous processing.
 *
 * Every one of those four is load-bearing. Verifying first means an
 * unauthenticated caller cannot make us store anything. Storing raw means the
 * bytes the signature covers survive, so the event can be re-read and replayed
 * after any bug in how we understood it. Answering immediately means a slow
 * handler cannot make the provider retry and eventually disable the endpoint.
 * And processing afterwards is what lets the processor ask the provider what
 * is true, instead of believing what a request body claimed.
 *
 * One controller for every provider, because none of the four steps is
 * provider-shaped. The signature scheme is — and it lives where every other
 * provider-shaped thing lives, inside the adapter. A second gateway is a route
 * entry here, not a second copy of this file with a different header name in
 * it.
 *
 * There is no tenant and no `Idempotency-Key`: the caller is a provider that
 * knows neither. The event id is the idempotency key, and the unique index on
 * it is where a repeat delivery stops.
 */
final class GatewayWebhookController
{
    public function __construct(
        private readonly WebhookGateways $gateways,
        private readonly GatewayEvents $events,
    ) {}

    /**
     * Generous for a provider's largest event and far below the point where
     * an unauthenticated caller can cost us anything.
     *
     * Checked before the signature, because the HMAC runs over whatever
     * arrives and the point is not to do that work for a stranger. Without an
     * explicit limit the ceiling is PHP's `post_max_size`, which is implicit,
     * untested, and — worse — delivers an empty body rather than an error, so
     * a legitimate oversized event would be logged as a forged signature.
     */
    private const MAX_BODY_BYTES = 1_048_576;

    public function __invoke(Request $request, string $provider): JsonResponse
    {
        try {
            $gateway = $this->gateways->for($provider);
        } catch (RuntimeException $e) {
            // The adapter exists but is not switched on, or does not exist at
            // all. 503 rather than 400: the request is not wrong, we are not
            // ready — and a provider that retries will get through once a
            // human has flipped the switch.
            Log::error('A webhook arrived for a gateway that is not answering.', [
                'provider' => $provider,
                'reason' => SafeReason::of($e),
            ]);

            return response()->json(['error' => 'gateway_unavailable'], 503);
        }

        return $this->intake(
            $request,
            $provider,
            $provider,
            fn (string $payload, array $headers) => $gateway->verifyWebhook($payload, $headers),
            fn (string $payload) => $gateway->parseEvent($payload),
            connect: false,
        );
    }

    /**
     * The Connect endpoint (ADR 0012 11.): the same pipeline — size limits,
     * signature, redacted storage, dedup, asynchronous processing — with its
     * own signing secret, stored as `<provider>-connect` so the processor
     * routes it to the merchant side and never to the platform's payments.
     */
    public function connect(Request $request, string $provider): JsonResponse
    {
        try {
            $source = $this->gateways->connectFor($provider);
        } catch (RuntimeException $e) {
            Log::error('A Connect webhook arrived for a gateway that is not answering.', [
                'provider' => $provider,
                'reason' => SafeReason::of($e),
            ]);

            return response()->json(['error' => 'gateway_unavailable'], 503);
        }

        return $this->intake(
            $request,
            $provider,
            $provider.'-connect',
            fn (string $payload, array $headers) => $source->verifyConnectWebhook($payload, $headers),
            fn (string $payload) => $source->parseConnectEvent($payload),
            connect: true,
        );
    }

    /**
     * @param  Closure(string, array<string, string>): WebhookVerification  $verify
     * @param  Closure(string): GatewayEvent  $parse
     */
    private function intake(Request $request, string $provider, string $storedAs, Closure $verify, Closure $parse, bool $connect): JsonResponse
    {
        // getContent(), not the parsed input: the signature covers these exact
        // bytes, and json_encode(json_decode($body)) is a different string.
        $payload = $request->getContent();

        $declared = (int) $request->headers->get('Content-Length', '0');

        if ($payload === '' && $declared > 0) {
            // PHP discarded it before we ever saw it — `post_max_size` does
            // that silently, and hands the handler an empty body. Read as a
            // payload, an empty string fails the signature check, so a
            // legitimate oversized event would be logged as a forgery and
            // nobody would ever look for the real cause.
            Log::error('A webhook body never reached the application.', [
                'provider' => $provider,
                'declared_bytes' => $declared,
            ]);

            return response()->json(['error' => 'payload_too_large'], 413);
        }

        if (strlen($payload) > self::MAX_BODY_BYTES || $declared > self::MAX_BODY_BYTES) {
            Log::warning('A webhook body was refused for its size.', [
                'provider' => $provider,
                'bytes' => strlen($payload),
            ]);

            return response()->json(['error' => 'payload_too_large'], 413);
        }

        $verification = $verify($payload, $this->headers($request));

        if (! $verification->verified) {
            // The reason goes to the log and nowhere else. A response that
            // explains which half of the check failed helps a forger more than
            // it helps the provider, which cannot act on it either way.
            Log::warning('A webhook was refused.', [
                'provider' => $provider,
                'reason' => $verification->reason,
            ]);

            return response()->json(['error' => 'invalid_signature'], 400);
        }

        try {
            $event = $parse($payload);
        } catch (InvalidArgumentException $e) {
            // Signed by us and still unreadable: that is our problem, not a
            // forgery. Worth an alarm, but still a 400 — a retry of the same
            // bytes would be no more readable.
            Log::error('A verified webhook could not be read.', [
                'provider' => $provider,
                'reason' => SafeReason::of($e),
            ]);

            return response()->json(['error' => 'unreadable_payload'], 400);
        }

        if (! $this->fits($event)) {
            // An identifier or type longer than the column. Stored anyway it
            // is a 22001, which reaches the provider as a 500 — retried, then
            // the endpoint disabled. A 400 with a log entry loses one event;
            // the alternative loses the channel.
            Log::error('A webhook named an identifier longer than we can store.', [
                'provider' => $provider,
                'type_length' => strlen($event->type),
                'event_id_length' => strlen($event->id),
            ]);

            return response()->json(['error' => 'identifier_too_long'], 400);
        }

        // The world is the verifying secret's (ADR 0004 §7). A provider with a
        // single world says nothing, and its events belong to the world the
        // deployment serves money in.
        $livemode = $verification->livemode ?? (Config::get('ventpay.live.payments') === true);

        $stored = $this->events->record($storedAs, $event, $payload, $livemode);

        // Null means we already have it. Answering 200 is the point: a repeat
        // delivery is the provider doing its job, and anything else asks it to
        // keep trying.
        // A live event with live payments off is HELD: stored, answered, and
        // left pending until the switch is on again (HUMAN-QUEUE #136 (b));
        // `ventpay:process-held-live-events` queues it then.
        // A live Connect event is held the same way while CONNECT_LIVE is off
        // (ADR 0012 10.–11.): stored, not processed.
        $held = $livemode && (Config::get('ventpay.live.payments') !== true
            || ($connect && Config::get('ventpay.live.connect') !== true));

        if ($stored !== null && ! $connect && $event->forOtherAccount) {
            // A connected account's event on the PLATFORM endpoint: kept for
            // the record, never acted on here (Connect V3b, defence in depth).
            Log::warning('A platform webhook event names another account; stored and ignored.', [
                'provider' => $provider,
                'event_type' => $event->type,
                'gateway_event_id' => $stored->id,
            ]);
            $this->events->markIgnored($stored->id);
        } elseif ($stored !== null && ! $held) {
            ProcessGatewayEvent::dispatch($stored->id);
        }

        if ($stored !== null && $livemode && Config::get('ventpay.live.payments') !== true && str_contains($event->type, 'dispute')) {
            // A held dispute is the one held event with a clock running against
            // us: the evidence deadline does not wait for the switch (A14
            // security review). Said loudly, as the outbox alarms are.
            Log::error('A live dispute event arrived while live payments are off; it is held, and its response deadline is running.', [
                'provider' => $provider,
                'event_type' => $event->type,
                'gateway_event_id' => $stored->id,
            ]);
        }

        // The acknowledgement each provider counts as delivered: most take
        // any 2xx, one (Elavon) retries — and finally disables the endpoint —
        // unless it gets exactly 201. A setting, not a provider name here.
        $ack = Config::get("ventpay.webhooks.acknowledge_with.{$provider}");

        return response()->json(['received' => true], is_int($ack) ? $ack : 200);
    }

    /**
     * Whether the identifiers fit the columns that hold them.
     */
    private function fits(GatewayEvent $event): bool
    {
        return strlen($event->id) <= 255
            && strlen($event->type) <= 255
            && strlen($event->objectReference) <= 255
            && strlen((string) $event->relatedReference) <= 255;
    }

    /**
     * @return array<string, string>
     */
    private function headers(Request $request): array
    {
        $headers = [];

        foreach ($request->headers->all() as $name => $values) {
            // Symfony gives a list per header; the first value is the one a
            // signature scheme reads. An absent one stays an empty string
            // rather than a null that the adapter would have to re-check.
            $headers[$name] = (string) ($values[0] ?? '');
        }

        return $headers;
    }
}
