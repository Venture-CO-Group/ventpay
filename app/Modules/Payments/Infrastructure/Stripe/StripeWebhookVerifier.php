<?php

declare(strict_types=1);

namespace App\Modules\Payments\Infrastructure\Stripe;

use App\Modules\Payments\Domain\Gateway\WebhookVerification;
use App\Modules\Platform\Domain\ReadsPayloadDepth;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\Date;
use Illuminate\Support\Facades\Log;
use JsonException;

/**
 * Stripe's webhook signature, checked before anything else happens.
 *
 * The header carries a timestamp and one or more signatures over
 * `{timestamp}.{payload}`, keyed by the endpoint secret. Both halves matter:
 * without the timestamp check a captured request can be replayed for ever,
 * and without the signature anybody who knows the URL can post a
 * `payment_intent.succeeded`.
 *
 * Specifikáció 12.5: tolerance is 300 seconds.
 */
final class StripeWebhookVerifier
{
    use ReadsPayloadDepth;

    /** One normally, two during a secret rotation. */
    private const MAX_SIGNATURES = 4;

    /**
     * @param  array<string, string>  $headers
     */
    public function verify(string $payload, array $headers): WebhookVerification
    {
        // One endpoint and one signing secret per world (ADR 0004 §7). The
        // live secret verifies whatever the switch says (owner decision
        // 2026-10-15, HUMAN-QUEUE #136 (b)): with the switch off, a live
        // event is stored and held, not refused — refusing it lost a refund or
        // a dispute after the provider's three days of retries. Holding is
        // the webhook controller's and the processor's job, not this one's.
        return $this->verifyWith($payload, $headers, 'webhook_secret', 'live_webhook_secret', 'Stripe webhook');
    }

    /**
     * The Connect endpoint's own pair of secrets (ADR 0012 11.). A platform
     * event re-posted here fails, and a Connect event re-posted to the
     * platform endpoint fails there: the secret is what tells them apart.
     *
     * @param  array<string, string>  $headers
     */
    public function verifyConnect(string $payload, array $headers): WebhookVerification
    {
        return $this->verifyWith($payload, $headers, 'connect_webhook_secret', 'live_connect_webhook_secret', 'Stripe Connect webhook');
    }

    /**
     * @param  array<string, string>  $headers
     */
    private function verifyWith(string $payload, array $headers, string $testKey, string $liveKey, string $what): WebhookVerification
    {
        $secrets = array_filter([
            'test' => (string) Config::get("ventpay.payments.stripe.{$testKey}"),
            'live' => (string) Config::get("ventpay.payments.stripe.{$liveKey}"),
        ], fn (string $secret): bool => $secret !== '');

        if ($secrets === []) {
            return WebhookVerification::rejected(
                "No {$what} secret is configured, so no signature can be checked."
            );
        }

        $header = $this->header($headers);

        if ($header === null) {
            return WebhookVerification::rejected('The request carries no Stripe signature header.');
        }

        [$timestamp, $signatures] = $this->parse($header);

        if ($timestamp === null || $signatures === []) {
            return WebhookVerification::rejected('The Stripe signature header is malformed.');
        }

        // Specifikáció 12.5's number, not a missing config reading as zero —
        // which would be fail-closed but would reject everything with a
        // message about tolerance rather than about configuration.
        $tolerance = (int) (Config::get('ventpay.payments.stripe.webhook_tolerance_seconds') ?? 300);
        $age = Date::now()->getTimestamp() - (int) $timestamp;

        if ($age > $tolerance || $age < -$tolerance) {
            // Both directions: a timestamp in the future is as much a forgery
            // signal as an old one, and only checking the past lets a captured
            // request be replayed with the clock moved forward.
            return WebhookVerification::rejected(
                "The signature timestamp is {$age} seconds away, outside the {$tolerance} second tolerance."
            );
        }

        foreach ($secrets as $world => $secret) {
            $expected = hash_hmac('sha256', $timestamp.'.'.$payload, $secret);

            foreach ($signatures as $signature) {
                // Constant time: a plain comparison leaks how much of the
                // digest matched, and a signature is guessable a byte at a
                // time from that.
                if (hash_equals($expected, $signature)) {
                    return $this->verifiedIn($payload, $world === 'live');
                }
            }
        }

        return WebhookVerification::rejected('The Stripe signature does not match the payload.');
    }

    /**
     * Signed with one world's secret: that is the event's world. The payload
     * says it too, and is not believed (4. tiltás) — but a payload that
     * CONTRADICTS the secret is a misrouted endpoint or worse, and is refused
     * loudly rather than processed in either world.
     */
    private function verifiedIn(string $payload, bool $live): WebhookVerification
    {
        $decoded = $this->decode($payload);
        $id = is_string($decoded['id'] ?? null) ? $decoded['id'] : null;

        if ($id === null) {
            return WebhookVerification::rejected('The signed payload carries no event id.');
        }

        $claimed = $decoded['livemode'] ?? null;

        // `xor`, not an identity comparison: this file's comparisons are held
        // to hash_equals by a contract test, and this one is no signature.
        if (is_bool($claimed) && ($claimed xor $live)) {
            Log::error('A Stripe event contradicts the world of the secret that signed it; refused.', [
                'signed_for' => $live ? 'live' : 'test',
                'payload_says' => $claimed ? 'live' : 'test',
            ]);

            return WebhookVerification::rejected('The event\'s livemode contradicts the endpoint secret that signed it.');
        }

        return WebhookVerification::verified($id, $live);
    }

    /**
     * @param  array<string, string|list<string>>  $headers
     */
    private function header(array $headers): ?string
    {
        foreach ($headers as $name => $value) {
            if (strtolower($name) !== 'stripe-signature') {
                continue;
            }

            // Symfony's HeaderBag gives a list per header, PSR-7 gives a list,
            // and a hand-built array gives a string. A TypeError here is a 500
            // to Stripe, which retries and then disables the endpoint: a type
            // mismatch would cost the whole webhook channel.
            if (is_array($value)) {
                return $value === [] ? null : (string) $value[array_key_first($value)];
            }

            return $value;
        }

        return null;
    }

    /**
     * @return array{0: ?string, 1: list<string>}
     */
    private function parse(string $header): array
    {
        $timestamp = null;
        $signatures = [];

        foreach (explode(',', $header) as $part) {
            $pair = explode('=', trim($part), 2);

            if (count($pair) !== 2) {
                continue;
            }

            [$key, $value] = $pair;

            if ($key === 't' && ctype_digit($value)) {
                $timestamp = $value;
            }

            // Only v1. A future scheme is one we have not checked, and
            // accepting it because it is present is accepting an unverified
            // payload.
            //
            // Capped: Stripe sends one, or two while a secret is rotating.
            // Anything beyond that is an unauthenticated request asking us to
            // spend CPU on digests.
            if ($key === 'v1' && count($signatures) < self::MAX_SIGNATURES) {
                $signatures[] = $value;
            }
        }

        return [$timestamp, $signatures];
    }

    /**
     * @return array<string, mixed>
     */
    private function decode(string $payload): array
    {
        try {
            /** @var array<string, mixed> $decoded */
            $decoded = json_decode($payload, true, self::maxPayloadDepth(), JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            return [];
        }

        return $decoded;
    }
}
