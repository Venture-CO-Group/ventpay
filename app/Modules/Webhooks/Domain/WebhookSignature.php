<?php

declare(strict_types=1);

namespace App\Modules\Webhooks\Domain;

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
}
