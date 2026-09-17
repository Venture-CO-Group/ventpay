<?php

declare(strict_types=1);

namespace App\Modules\Metering\Domain;

use Illuminate\Support\Facades\Config;
use RuntimeException;

/**
 * The stable identity of a usage report.
 *
 * The reference does two jobs that pull apart. It is the IDEMPOTENCY KEY — the
 * same batch costs money once, for ever — and it is a THIRD PARTY'S STRING,
 * which reporters fill with usernames and addresses and which therefore has to
 * end. Redacting it for the second promise broke the first: the original value
 * became free again and the batch could be billed twice. So the digest carries
 * the identity and never changes, and the plaintext is ordinary data that can
 * be redacted.
 *
 * KEYED, not a bare hash. A plain digest of a low-entropy string — an address,
 * a username — is reversible by anybody with a word list, so an unkeyed one
 * would leave behind exactly the identifier the redaction removed. HMAC is the
 * construction for "prove this is the same value without keeping the value",
 * and it is the same one the outbound webhooks already sign with.
 *
 * The meter is inside the digest because the uniqueness is per meter: the same
 * batch name for `api_calls` and for `storage` are two different reports, and
 * a digest that ignored the meter would collide them into one.
 */
final readonly class ReferenceDigest
{
    /**
     * 32 characters. The message is low entropy by nature — a batch name — so
     * the secret is the whole of the protection.
     */
    private const MINIMUM_LENGTH = 32;

    public function of(string $meterKey, string $reference): string
    {
        $secret = (string) Config::get('ventpay.metering.reference_secret');

        if ($secret === '') {
            // Not a silent empty key. An HMAC under an empty secret is a
            // deterministic function of the message, which anybody can
            // compute — and here that means anybody can work out which batch
            // names a tenant has reported from a redacted table.
            throw new RuntimeException(
                'No usage reference secret is configured; usage cannot be recorded.'
            );
        }

        if (strlen($secret) < self::MINIMUM_LENGTH) {
            throw new RuntimeException(
                'The usage reference secret is shorter than '.self::MINIMUM_LENGTH
                .' characters; the digests it makes would be guessable.'
            );
        }

        return hash_hmac('sha256', $meterKey.':'.$reference, $secret);
    }
}
