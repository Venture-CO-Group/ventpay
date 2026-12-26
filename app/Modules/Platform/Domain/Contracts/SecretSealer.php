<?php

declare(strict_types=1);

namespace App\Modules\Platform\Domain\Contracts;

use App\Modules\Platform\Domain\Secrets\SealRefused;
use App\Modules\Platform\Domain\Secrets\Secret;
use App\Modules\Platform\Domain\Secrets\SecretBinding;

/**
 * Envelope encryption of a stored connector secret (ADR 0014): a fresh data
 * key per secret, wrapped under the tenant's key-encryption key for that
 * world, the secret sealed under the data key and bound to its row.
 *
 * The family's format and primitives (venture/kms on venture/crypto-core) do
 * all of it; ventPay owns only the binding scheme and the key ring's place in
 * the environment. Without the native library or a usable ring the Null
 * sealer is bound: `available()` is false, with a reason, and nothing is
 * sealed or opened — there is no "temporary" crypto of our own.
 *
 * The keys form a ring by kid, one of them active; the sealed text names its
 * kid, so a rotation moves the data keys (`rewrap`) without touching a secret.
 */
interface SecretSealer
{
    public const UNAVAILABLE_LIBRARY = 'crypto_library';

    public const UNAVAILABLE_KEY_RING = 'key_ring';

    public function available(): bool;

    /** Why available() is false — the crypto-core library or the key ring — or null when it is available. */
    public function unavailableReason(): ?string;

    /** @throws SealRefused */
    public function seal(Secret $secret, SecretBinding $binding): string;

    /** @throws SealRefused */
    public function open(string $sealed, SecretBinding $binding): Secret;

    /** True unless the sealed text is under the active kid (an unreadable one is true as well). */
    public function needsRewrap(string $sealed): bool;

    /**
     * The same secret with its data key under the active kid: the ciphertext and so the binding are unchanged,
     * and the result is returned only after it has fully opened for `$binding`.
     *
     * @throws SealRefused
     */
    public function rewrap(string $sealed, SecretBinding $binding): string;

    /** The kid the sealed text names, or null when it is not a well-formed envelope. Opens nothing. */
    public function keyIdOf(string $sealed): ?string;

    /** The kid new secrets are sealed with, or null when the ring is not usable. */
    public function activeKeyId(): ?string;

    /** @return list<string> the kids in the ring */
    public function keyIds(): array;
}
