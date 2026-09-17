<?php

declare(strict_types=1);

namespace App\Modules\Webhooks\Domain;

use Illuminate\Support\Facades\Config;
use RuntimeException;

/**
 * An endpoint's signing key, derived rather than stored.
 *
 * The database holds a version number and no secret at all. That is the whole
 * point: a database dump is the realistic way keys leak — a backup on a
 * laptop, a restore into staging, a support export — and a table of signing
 * keys is worth stealing in a way that a table of version numbers is not.
 *
 * Derived with HMAC rather than concatenation and a hash: HMAC is what the
 * construction is for, and it is what the family applications verify with on
 * the other side. One platform secret, read from configuration — which reads
 * the environment — per the platform rule that a secret never lives in the
 * repository or the database.
 *
 * Rotation is per endpoint: bump its version, and only that consumer's old key
 * stops working. A shared key would make rotation an outage for everyone.
 */
final readonly class EndpointSecret
{
    /**
     * 32 characters. Not a round number for its own sake: the derived key is
     * what a consumer verifies with, and the input to the derivation is
     * public, so the platform secret is the entire security of the scheme.
     */
    private const MINIMUM_LENGTH = 32;

    public function for(string $endpointId, int $version): string
    {
        $secret = (string) Config::get('ventpay.webhooks.signing_secret');

        if ($secret === '') {
            // Not a silent empty key. An HMAC under an empty secret is a
            // deterministic function of the payload, which any caller can
            // compute — the signature would look present and mean nothing.
            throw new RuntimeException(
                'No webhook signing secret is configured; outbound webhooks cannot be signed.'
            );
        }

        if (strlen($secret) < self::MINIMUM_LENGTH) {
            // The message this signs is public: the endpoint id belongs to the
            // tenant and the version is a small number. Given one captured
            // signature, a short platform secret is guessable offline, and
            // guessing it yields EVERY endpoint's key at once. The length is
            // the only thing standing in the way.
            throw new RuntimeException(
                'The webhook signing secret is shorter than '.self::MINIMUM_LENGTH
                .' characters; every endpoint key derived from it would be guessable.'
            );
        }

        return hash_hmac('sha256', $endpointId.':'.$version, $secret);
    }
}
