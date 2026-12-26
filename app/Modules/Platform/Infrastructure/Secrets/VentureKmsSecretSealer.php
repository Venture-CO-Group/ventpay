<?php

declare(strict_types=1);

namespace App\Modules\Platform\Infrastructure\Secrets;

use App\Modules\Platform\Domain\Contracts\SecretSealer;
use App\Modules\Platform\Domain\Secrets\SealRefused;
use App\Modules\Platform\Domain\Secrets\Secret;
use App\Modules\Platform\Domain\Secrets\SecretBinding;
use Throwable;
use Venture\Crypto\VentureCrypto;
use Venture\Kms\KeyRing;
use Venture\Kms\SealedSecrets;

/**
 * ADR 0014: the adapter over venture/kms. The family's SealedSecret v2 format,
 * the key ring and the per-tenant key derivation are the package's; the
 * primitives are venture/crypto-core's. This class holds the two things that
 * are ventPay's own: the binding scheme, and which root ring is the box's.
 *
 *  - The KEK that wraps a data key is derived from the root key of the sealed
 *    text's kid, for one tenant and one world:
 *    `ventpay/connector-secret/kek/v1|{tenant}|{test|live}`. Never stored.
 *  - The secret is sealed with the aad
 *    `ventpay:connector-secret:v1|{tenant}|{test|live}|{gateway|invoicer}|{account}|{slot}`.
 *    Changing what the aad means is a new version in the prefix, which refuses
 *    every old row loudly instead of mis-binding it quietly.
 *
 * No primitive is called here (NoRawCryptoTest). Every failure is the one
 * fixed SealRefused, with nothing of a key or a secret in it.
 */
final class VentureKmsSecretSealer implements SecretSealer
{
    public const KEK_NAMESPACE = 'ventpay/connector-secret';

    public const AAD_PREFIX = 'ventpay:connector-secret:v1';

    private readonly SealedSecrets $secrets;

    public function __construct(
        private readonly VentureCrypto $crypto,
        private readonly KeyRing $root,
    ) {
        $this->secrets = new SealedSecrets($crypto);
    }

    public function available(): bool
    {
        return true;
    }

    public function unavailableReason(): ?string
    {
        return null;
    }

    public function seal(Secret $secret, SecretBinding $binding): string
    {
        try {
            return $this->secrets->sealSecret($this->ringFor($binding), $secret->reveal(), self::aad($binding));
        } catch (Throwable) {
            throw new SealRefused; // never a trace with a key or the secret in its arguments
        }
    }

    public function open(string $sealed, SecretBinding $binding): Secret
    {
        try {
            return new Secret($this->secrets->openSecret($this->ringFor($binding), $sealed, self::aad($binding)));
        } catch (Throwable) {
            throw new SealRefused; // tampered, another row's, another key: never a partial secret
        }
    }

    public function needsRewrap(string $sealed): bool
    {
        return SealedSecrets::needsRewrap($this->root, $sealed);
    }

    public function rewrap(string $sealed, SecretBinding $binding): string
    {
        try {
            return $this->secrets->rewrapSecret($this->ringFor($binding), $sealed, self::aad($binding));
        } catch (Throwable) {
            throw new SealRefused;
        }
    }

    public function keyIdOf(string $sealed): ?string
    {
        return SealedSecrets::keyIdOf($sealed);
    }

    public function activeKeyId(): string
    {
        return $this->root->activeKid();
    }

    public function keyIds(): array
    {
        return $this->root->kids();
    }

    /** The root ring, every key replaced by the tenant's KEK for the binding's world. */
    private function ringFor(SecretBinding $binding): KeyRing
    {
        return $this->root->deriveTenant($this->crypto, self::KEK_NAMESPACE, $binding->tenantId, $binding->world->isLive());
    }

    private static function aad(SecretBinding $binding): string
    {
        return SealedSecrets::sealedSecretAad(self::AAD_PREFIX, [
            $binding->tenantId,
            $binding->world->value,
            $binding->owner,
            $binding->accountId,
            $binding->slot,
        ]);
    }
}
