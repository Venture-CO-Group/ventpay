<?php

declare(strict_types=1);

namespace App\Modules\Invoicing\Infrastructure;

use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Encryption\Encrypter;
use Illuminate\Support\Facades\Config;
use InvalidArgumentException;
use JsonException;
use SensitiveParameter;

/**
 * The merchants' invoicer keys at rest — HUMAN-QUEUE #155 (a), path (2), an
 * owner decision of 2026-12-11, until `@venture/kms` exists.
 *
 * No primitive of our own: the framework's `Encrypter` with AES-256-GCM (the
 * explicit cipher choice of ADR 0012 14. (f)), under a key of its own
 * (`VENTPAY_MERCHANT_SECRETS_KEY`, never the APP_KEY). What this class adds is
 * only the envelope around it:
 *
 * - the plaintext is a JSON envelope naming the purpose, tenant, world and
 *   merchant; opening demands all four match, so a ciphertext copied to
 *   another row is refused;
 * - the stored form is `vpms1.<key id>.<payload>`: a version and the id of the
 *   key that sealed it, so rotation knows what to re-seal and which of the
 *   previous keys opens it.
 *
 * When the kms arrives, `ventpay:rotate-merchant-secrets` is the path over,
 * and this class goes.
 */
final class MerchantSecretBox
{
    private const VERSION = 'vpms1';

    private const ENVELOPE_VERSION = 1;

    private const CIPHER = 'aes-256-gcm';

    private string $keyId;

    /** @var array<string, string> raw key by key id; the current one first */
    private array $keys = [];

    /**
     * @param  list<string>  $previousKeys  `base64:` keys that may still open, never seal
     */
    public function __construct(#[SensitiveParameter] string $currentKey, #[SensitiveParameter] array $previousKeys = [])
    {
        $current = self::raw($currentKey);
        $this->keyId = self::idOf($current);
        $this->keys[$this->keyId] = $current;

        foreach ($previousKeys as $previous) {
            $raw = self::raw($previous);
            $this->keys[self::idOf($raw)] ??= $raw;
        }
    }

    /**
     * Null when no key is configured: the caller refuses to take a secret
     * (409 invoicer-key-storage-unavailable) rather than keep it unsealed.
     *
     * @throws InvalidArgumentException when a configured key is malformed or is the APP_KEY
     */
    public static function fromConfig(): ?self
    {
        $current = trim((string) Config::get('ventpay.invoicing.merchant.secrets_key', ''));

        if ($current === '') {
            return null;
        }

        if (hash_equals(trim((string) Config::get('app.key', '')), $current)) {
            throw new InvalidArgumentException('VENTPAY_MERCHANT_SECRETS_KEY must not be the APP_KEY.');
        }

        $previous = array_values(array_filter(
            array_map('trim', explode(',', (string) Config::get('ventpay.invoicing.merchant.previous_secrets_keys', ''))),
            static fn (string $k): bool => $k !== '',
        ));

        return new self($current, $previous);
    }

    public function keyId(): string
    {
        return $this->keyId;
    }

    /**
     * The ids of the previous keys — those that may still open, never seal.
     *
     * @return list<string>
     */
    public function previousKeyIds(): array
    {
        return array_values(array_filter(array_keys($this->keys), fn (string $id): bool => $id !== $this->keyId));
    }

    /** The key id a stored secret names, or null when it is not one of ours. */
    public static function keyIdOf(string $stored): ?string
    {
        $parts = explode('.', $stored, 3);

        return count($parts) === 3 && $parts[0] === self::VERSION && preg_match('/^[0-9a-f]{16}$/', $parts[1]) === 1
            ? $parts[1]
            : null;
    }

    /** Whether the stored secret is sealed under the current key. */
    public function isCurrent(string $stored): bool
    {
        return self::keyIdOf($stored) === $this->keyId;
    }

    public function seal(MerchantSecretBinding $binding, #[SensitiveParameter] string $secret): string
    {
        $envelope = json_encode([
            'v' => self::ENVELOPE_VERSION,
            'p' => $binding->purpose,
            't' => $binding->tenantId,
            'l' => $binding->livemode,
            'm' => $binding->merchantId,
            's' => $secret,
        ], JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);

        $payload = (new Encrypter($this->keys[$this->keyId], self::CIPHER))->encryptString($envelope);

        return self::VERSION.'.'.$this->keyId.'.'.$payload;
    }

    /**
     * @throws MerchantSecretUnreadable
     */
    public function open(MerchantSecretBinding $binding, string $stored): string
    {
        $keyId = self::keyIdOf($stored);

        if ($keyId === null || ! isset($this->keys[$keyId])) {
            throw MerchantSecretUnreadable::make();
        }

        $payload = explode('.', $stored, 3)[2];

        try {
            $envelope = (new Encrypter($this->keys[$keyId], self::CIPHER))->decryptString($payload);
            $data = json_decode($envelope, true, 4, JSON_THROW_ON_ERROR);
        } catch (DecryptException|JsonException) {
            // Deliberately without the previous exception: nothing of the
            // payload travels onward.
            throw MerchantSecretUnreadable::make();
        }

        if (! is_array($data)
            || ($data['v'] ?? null) !== self::ENVELOPE_VERSION
            || ($data['p'] ?? null) !== $binding->purpose
            || ($data['t'] ?? null) !== $binding->tenantId
            || ($data['l'] ?? null) !== $binding->livemode
            || ($data['m'] ?? null) !== $binding->merchantId
            || ! is_string($data['s'] ?? null)) {
            throw MerchantSecretUnreadable::make();
        }

        return $data['s'];
    }

    /**
     * Whether a configured value is a usable key: `base64:` and 32 bytes.
     * For `verify-deployment`; says nothing about the value.
     */
    public static function isUsableKey(string $key): bool
    {
        try {
            self::raw($key);

            return true;
        } catch (InvalidArgumentException) {
            return false;
        }
    }

    private static function raw(#[SensitiveParameter] string $key): string
    {
        $key = trim($key);

        if (! str_starts_with($key, 'base64:')) {
            throw new InvalidArgumentException('A merchant secrets key is "base64:" followed by 32 bytes.');
        }

        $raw = base64_decode(substr($key, 7), true);

        if ($raw === false || strlen($raw) !== 32) {
            throw new InvalidArgumentException('A merchant secrets key is "base64:" followed by 32 bytes.');
        }

        return $raw;
    }

    private static function idOf(#[SensitiveParameter] string $raw): string
    {
        return substr(hash('sha256', 'ventpay-merchant-secrets-key-id|'.$raw), 0, 16);
    }
}
