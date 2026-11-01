<?php

declare(strict_types=1);

namespace App\Modules\Payments\Infrastructure\Elavon;

use App\Modules\Payments\Domain\Gateway\WebhookVerification;
use App\Modules\Platform\Domain\ReadsPayloadDepth;
use Illuminate\Support\Facades\Config;
use InvalidArgumentException;
use JsonException;

/**
 * Elavon's push signature: the header `signature-<SignerID>` carries
 * Base64(SHA-512(base64decode(sharedSecret) || rawBody)).
 *
 * NOT an HMAC and NO timestamp — so two things follow. The comparison is
 * constant-time (`hash_equals`), and a replayed body is stopped by the event
 * id's unique index, not by a tolerance window. Neither makes the payload
 * evidence: the processor asks Elavon for the resource it names, every time.
 *
 * Each world has its own signer and secret (Elavon support issues them);
 * the one that verifies says which world the event belongs to. The body's
 * own `href` must also be on that world's host — a sandbox notification
 * signed with the production secret is a configuration mistake to refuse,
 * not an event to file under live.
 *
 * Known-answer vector: Elavon's own documented example
 * (`tests/Golden/vectors/elavon-signature.json`).
 */
final class ElavonWebhookVerifier
{
    use ReadsPayloadDepth;

    /**
     * @param  array<string, string>  $headers  lower-cased names, first value each
     */
    public function verify(string $payload, array $headers): WebhookVerification
    {
        $worlds = array_filter([
            'test' => [
                (string) Config::get('ventpay.payments.elavon.webhook_signer_id', ''),
                (string) Config::get('ventpay.payments.elavon.webhook_secret', ''),
            ],
            'live' => [
                (string) Config::get('ventpay.payments.elavon.live_webhook_signer_id', ''),
                (string) Config::get('ventpay.payments.elavon.live_webhook_secret', ''),
            ],
        ], fn (array $pair): bool => $pair[0] !== '' && $pair[1] !== '');

        if ($worlds === []) {
            return WebhookVerification::rejected('No Elavon push signer is configured, so no signature can be checked.');
        }

        $offeredAny = false;

        // Every world whose signer header is present is tried; only when none
        // matches is the request refused — two worlds may share a signer id.
        foreach ($worlds as $world => [$signerId, $secret]) {
            $offered = $headers['signature-'.strtolower($signerId)] ?? null;

            if (! is_string($offered) || trim($offered) === '') {
                continue;
            }

            $offeredAny = true;

            try {
                $expected = self::sign($payload, $secret);
            } catch (InvalidArgumentException) {
                continue;
            }

            if (hash_equals($expected, trim($offered))) {
                return $this->verifiedIn($payload, $world === 'live');
            }
        }

        return WebhookVerification::rejected($offeredAny
            ? 'The Elavon signature does not match the payload.'
            : 'The request carries no signature header of a configured Elavon signer.');
    }

    /**
     * The documented construction, exactly: the DECODED secret first, then
     * the body's bytes, SHA-512, Base64.
     */
    public static function sign(string $payload, string $sharedSecret): string
    {
        $key = base64_decode($sharedSecret, true);

        // A secret that does not decode is refused, never treated as empty:
        // an empty key makes the "signature" a plain digest anyone can compute.
        if (! is_string($key) || $key === '') {
            throw new InvalidArgumentException('The Elavon shared secret is not base64.');
        }

        return base64_encode(hash('sha512', $key.$payload, true));
    }

    private function verifiedIn(string $payload, bool $live): WebhookVerification
    {
        try {
            $decoded = json_decode($payload, true, self::maxPayloadDepth(), JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            return WebhookVerification::rejected('The signed Elavon payload is not readable JSON.');
        }

        $id = is_array($decoded) && is_string($decoded['id'] ?? null) ? $decoded['id'] : null;

        if ($id === null || preg_match('/^[A-Za-z0-9]{1,64}$/', $id) !== 1) {
            return WebhookVerification::rejected('The signed Elavon payload carries no notification id.');
        }

        $host = is_string($decoded['href'] ?? null) ? parse_url($decoded['href'], PHP_URL_HOST) : null;
        $hosts = $live ? ElavonCredentials::LIVE_HOSTS : ElavonCredentials::SANDBOX_HOSTS;

        if (! is_string($host) || ! in_array($host, $hosts, true)) {
            return WebhookVerification::rejected('The Elavon notification names a host outside the world its signer belongs to.');
        }

        return WebhookVerification::verified($id, $live);
    }
}
