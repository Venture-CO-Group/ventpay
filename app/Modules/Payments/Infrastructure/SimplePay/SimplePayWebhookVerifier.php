<?php

declare(strict_types=1);

namespace App\Modules\Payments\Infrastructure\SimplePay;

use App\Modules\Payments\Domain\Gateway\WebhookVerification;
use App\Modules\Platform\Domain\ReadsPayloadDepth;
use Illuminate\Support\Facades\Config;
use JsonException;

/**
 * SimplePay's IPN signature, checked before anything else happens.
 *
 * The provider signs the raw body with HMAC-SHA384 under the merchant secret
 * and sends it base64-encoded in the `Signature` header. Without the check
 * anybody who knows the URL can post a settled payment, and the fourth
 * prohibition's "ask the provider back" would be asked about an event that
 * never happened.
 *
 * WHAT THIS PROVIDER DOES NOT GIVE, and why it matters here. Stripe's header
 * carries a TIMESTAMP, and the adapter rejects anything older than the
 * specification's five minutes; SimplePay's does not. A captured request is
 * therefore replayable for as long as the secret lives, and the signature
 * alone cannot say otherwise. That is not something an adapter can invent —
 * so the replay defence moves to where it can exist: the event id, which the
 * Webhooks module already stores with a unique constraint per provider, so the
 * second arrival of the same notification is recorded once and processed once.
 * This class states the limitation rather than papering over it, because the
 * next reader will otherwise assume both adapters defend the same things.
 *
 * The signature covers the RAW BODY, before any decoding. Verifying a
 * re-encoded payload would check our own serialiser's output instead of what
 * the provider sent — and two JSON encoders agreeing is not a signature check.
 */
final class SimplePayWebhookVerifier
{
    use ReadsPayloadDepth;

    /**
     * The header the provider signs with. Matched case-insensitively, because
     * a proxy is free to change the case of a header name and none of them
     * agree.
     */
    private const HEADER = 'signature';

    private const ALGORITHM = 'sha384';

    /**
     * @param  array<string, string>  $headers
     */
    public function verify(string $payload, array $headers): WebhookVerification
    {
        $secret = (string) Config::get('ventpay.payments.simplepay.secret');

        if ($secret === '') {
            // Fail closed, and say which of the two it is: an unconfigured
            // secret and a wrong signature are different problems, and a
            // deployment that silently accepted everything while the secret
            // was empty is the worst of the three outcomes.
            return WebhookVerification::rejected(
                'No SimplePay secret is configured, so no signature can be checked.'
            );
        }

        $offered = $this->header($headers);

        if ($offered === null) {
            return WebhookVerification::rejected('The request carries no SimplePay signature header.');
        }

        $expected = base64_encode(hash_hmac(self::ALGORITHM, $payload, $secret, true));

        if (! hash_equals($expected, $offered)) {
            // Timing-safe, and the comparison is on the base64 text rather
            // than the decoded bytes: a header that is not valid base64 would
            // decode to something, and comparing decoded garbage hides the
            // difference between "wrong key" and "malformed header".
            return WebhookVerification::rejected('The SimplePay signature does not match the body.');
        }

        return $this->eventId($payload);
    }

    /**
     * What names this notification, once the signature holds.
     *
     * The transaction id, not the order reference: the provider sends several
     * notifications about one order — authorised, then settled — and keying on
     * the order would make the second one a duplicate of the first and drop
     * it.
     */
    private function eventId(string $payload): WebhookVerification
    {
        try {
            // The shared ceiling, not a local one: the parser, this verifier
            // and the redactor have to agree, or a payload one of them reads
            // is thrown away by another.
            /** @var mixed $decoded */
            $decoded = json_decode($payload, true, self::maxPayloadDepth(), JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            return WebhookVerification::rejected('The SimplePay payload is not readable JSON.');
        }

        // A bare `"x"` or `5` is valid JSON and signs as happily as an object
        // does; the signature says who sent it, not what it is.
        $transactionId = is_array($decoded) ? ($decoded['transactionId'] ?? null) : null;

        if (! is_string($transactionId) && ! is_int($transactionId)) {
            return WebhookVerification::rejected('The SimplePay payload names no transaction.');
        }

        $transactionId = (string) $transactionId;

        if ($transactionId === '') {
            return WebhookVerification::rejected('The SimplePay payload names no transaction.');
        }

        return WebhookVerification::verified($transactionId);
    }

    /**
     * @param  array<string, string>  $headers
     */
    private function header(array $headers): ?string
    {
        foreach ($headers as $name => $value) {
            if (strtolower($name) === self::HEADER && $value !== '') {
                return trim($value);
            }
        }

        return null;
    }
}
