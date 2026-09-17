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
 * Two properties are load-bearing, and both were arrived at by being wrong
 * first.
 *
 * FRAMING. The message was `meter . ':' . reference`, and a meter key may
 * contain a colon, so meter `ventstudio` with reference `api:batch-1` and
 * meter `ventstudio:api` with reference `batch-1` produced the same message
 * and the same digest. Measured: the second batch was swallowed as a duplicate
 * of the first, and a hundred units were never billed. Every part is now
 * length-prefixed, which is unambiguous for every input rather than for the
 * inputs somebody happened to think of. The tenant is in the message too: two
 * tenants reporting the same batch name are two reports, and nothing about a
 * digest should be comparable across a tenant boundary.
 *
 * KEY ID. A digest under a rotated-away secret cannot be recomputed — and once
 * retention has redacted the plaintext it cannot be recomputed at all, because
 * the message is gone. A secret rotated in place would therefore free every
 * past reference at once, and those batches could be billed a second time.
 * Measured. So each row records WHICH key made its digest, and a lookup asks
 * every configured key. Rotation is then additive: add a key, make it current,
 * and the old rows stay findable under the old one. Retiring a key is the
 * deliberate act — it frees exactly the references it made, and nothing else.
 */
final readonly class ReferenceDigest
{
    /**
     * 32 characters. The message is low entropy by nature — a batch name — so
     * the secret is the whole of the protection.
     */
    private const MINIMUM_LENGTH = 32;

    /**
     * The identifier goes in a column and into error messages, so it is a
     * label, not free text.
     *
     * A LETTER first, which is not decoration: PHP turns a decimal array key
     * back into an int, so a slot named `2026` would be an int wherever the
     * config is read, and a label that cannot be an integer is the cheapest way
     * to keep the key id a string end to end.
     */
    private const KEY_ID_PATTERN = '/^[a-z][a-z0-9_-]{0,15}$/';

    /**
     * Which key new digests are made with.
     */
    public function currentKeyId(): string
    {
        $keyId = (string) Config::get('ventpay.metering.reference_key_id');

        $this->refuseUnusableLabel($keyId);

        if (! array_key_exists($keyId, $this->keys())) {
            throw new RuntimeException(
                "The current usage reference key '{$keyId}' has no secret configured; usage cannot be recorded."
            );
        }

        return $keyId;
    }

    /**
     * The digest under the current key — what a new row gets.
     */
    public function of(string $tenantId, string $meterKey, string $reference): string
    {
        $keyId = $this->currentKeyId();

        return $this->under($keyId, $tenantId, $meterKey, $reference);
    }

    /**
     * The digest under every configured key, so a report made before a
     * rotation is still recognised as the same report afterwards.
     *
     * @return array<string, string> key id => digest
     */
    public function underEveryKey(string $tenantId, string $meterKey, string $reference): array
    {
        // Asserts the current key is configured before anything else, so a
        // misconfiguration fails the same way on the lookup path as on the
        // write path rather than quietly matching nothing.
        $this->currentKeyId();

        $digests = [];

        /** @var int|string $keyId */
        foreach (array_keys($this->keys()) as $keyId) {
            // EVERY slot, not just the current one — the same reasoning the
            // deployment check applies to the secrets. A slot name goes into a
            // `varchar(16)` column, so a long or uppercase one does not fail
            // here, it fails at the INSERT, with a driver exception carrying
            // the connection's host, port and database into the request path.
            $this->refuseUnusableLabel($keyId);

            $digests[(string) $keyId] = $this->under((string) $keyId, $tenantId, $meterKey, $reference);
        }

        return $digests;
    }

    /**
     * `int|string`, because PHP turns a decimal array key back into an int and
     * a `(string)` cast on the way in does NOT stop it — measured: a slot named
     * `2026` passed the pattern, the deployment check printed "ok", and then
     * every report died on a TypeError here, under strict types. The cast has
     * to happen at the parameter, which is the one place it holds.
     */
    private function refuseUnusableLabel(int|string $keyId): void
    {
        $keyId = (string) $keyId;

        if (preg_match(self::KEY_ID_PATTERN, $keyId) !== 1) {
            throw new RuntimeException(
                "The usage reference key id '{$keyId}' is not a label of up to sixteen lowercase characters."
            );
        }
    }

    private function under(string $keyId, string $tenantId, string $meterKey, string $reference): string
    {
        $secret = $this->keys()[$keyId] ?? '';

        if ($secret === '') {
            // Not a silent empty key. An HMAC under an empty secret is a
            // deterministic function of the message, which anybody can
            // compute — and here that means anybody can work out which batch
            // names a tenant has reported from a redacted table.
            throw new RuntimeException(
                "No usage reference secret is configured for key '{$keyId}'; usage cannot be recorded."
            );
        }

        if (strlen($secret) < self::MINIMUM_LENGTH) {
            throw new RuntimeException(
                "The usage reference secret for key '{$keyId}' is shorter than ".self::MINIMUM_LENGTH
                .' characters; the digests it makes would be guessable.'
            );
        }

        return hash_hmac('sha256', $this->message($tenantId, $meterKey, $reference), $secret);
    }

    /**
     * Length-prefixed, so no choice of separator can be part of a value.
     *
     * `3:abc` can only have come from `abc`; a concatenation of such frames can
     * be split back into exactly the parts that went in. A delimiter cannot
     * make that promise unless it is forbidden in every part, and the
     * reference is a third party's string.
     */
    private function message(string $tenantId, string $meterKey, string $reference): string
    {
        return $this->frame($tenantId).$this->frame($meterKey).$this->frame($reference);
    }

    private function frame(string $part): string
    {
        return strlen($part).':'.$part;
    }

    /**
     * @return array<string, string> key id => secret, empty slots dropped
     */
    private function keys(): array
    {
        /** @var array<array-key, string> $configured */
        $configured = Config::get('ventpay.metering.reference_keys', []);

        $keys = [];

        foreach ($configured as $keyId => $secret) {
            // `(string)` because PHP turns a numeric array key into an int, and
            // a slot named `2026` would then reach a `string` parameter under
            // strict types as a TypeError — at the INSERT, not here.
            if ($secret !== '') {
                $keys[(string) $keyId] = $secret;
            }
        }

        return $keys;
    }
}
