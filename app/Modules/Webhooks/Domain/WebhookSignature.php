<?php

declare(strict_types=1);

namespace App\Modules\Webhooks\Domain;

use InvalidArgumentException;

/**
 * The ONE outbound signing construction — `t=<unix>,v1=hex(hmac_sha256(timestamp
 * + "." + body, secret))`'s own `hmac_sha256(timestamp + "." + body, secret)`
 * half.
 *
 * `HttpWebhookSender::signature()` and `HttpWebhookProbe` both sign through
 * this one function rather than each holding its own `hash_hmac` call
 * (SHOULD #2, wizard packet 1 review): two copies of the same formula is
 * exactly the shape that drifts unnoticed — a probe that passed under a
 * slightly different construction than real deliveries sign with would prove
 * nothing about what consumers actually verify. The KAT vectors
 * (`SignatureVectorsTest`, `OutboundWebhookTest`'s ventCookie mirror) call
 * this function directly, so a drift here is caught at the one place it
 * matters rather than rediscovered independently in two call sites.
 */
final class WebhookSignature
{
    public static function sign(int $t, string $doc, string $secret): string
    {
        return hash_hmac('sha256', $t.'.'.$doc, $secret);
    }

    /**
     * The v2 construction (webhook-consumers.md 1.1, Vemoa M3.4,
     * 2026-10-23): `hex(hmac_sha256("{t}\n{event_id}\n{event_type}\n{body}",
     * secret))`, sent in `X-VentPay-Signature-V2` beside the unchanged v1.
     *
     * The event id and type inside the signed message, so a consumer that
     * deduplicates on the id and dispatches on the type no longer trusts two
     * headers nobody signed: v1 lets a man in the middle replay a body under
     * a fresh id (past a dedupe) or relabel it as another event.
     *
     * Newline-separated, and neither field may contain one: the first three
     * parts can then never absorb part of the next, so one signed message has
     * exactly one reading. An empty id or type would sign an ambiguity too.
     */
    public static function signV2(int $t, string $eventId, string $eventType, string $doc, string $secret): string
    {
        foreach ([$eventId, $eventType] as $part) {
            if ($part === '' || str_contains($part, "\n") || str_contains($part, "\r")) {
                throw new InvalidArgumentException('A v2 signature needs an event id and type without line breaks.');
            }
        }

        return hash_hmac('sha256', $t."\n".$eventId."\n".$eventType."\n".$doc, $secret);
    }
}
