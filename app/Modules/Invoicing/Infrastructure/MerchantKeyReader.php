<?php

declare(strict_types=1);

namespace App\Modules\Invoicing\Infrastructure;

use App\Modules\Platform\Domain\Contracts\SecretSealer;
use App\Modules\Platform\Domain\Contracts\TenantContext;
use App\Modules\Platform\Domain\Secrets\SealRefused;
use App\Modules\Platform\Domain\Secrets\SecretBinding;
use InvalidArgumentException;

/**
 * The one place a merchant's agent key is opened (ADR 0014; HUMAN-QUEUE #155 (a) withdrawn): the KMS form
 * (`key_sealed`) when the row has it, the old Encrypter form (`key_ciphertext`) otherwise — for one release.
 * Null means "cannot be opened": no ring, no secrets key, a row's ciphertext moved to another row, a key rotated
 * away. The merchant must give the key again; nothing of the stored text travels in the answer.
 */
final class MerchantKeyReader
{
    public const SLOT = 'merchant_agent_key';

    public function __construct(
        private readonly SecretSealer $sealer,
        private readonly TenantContext $tenants,
    ) {}

    public function open(object $account, string $merchantId): ?string
    {
        if ($account->key_sealed !== null) {
            try {
                return $this->sealer->open((string) $account->key_sealed, $this->binding((string) $account->id))->reveal();
            } catch (SealRefused) {
                return null;
            }
        }

        if ($account->key_ciphertext === null) {
            return null;
        }

        try {
            return MerchantSecretBox::fromConfig()?->open(
                MerchantSecretBinding::agentKey($this->tenants->id(), $this->tenants->mode()->isLive(), $merchantId),
                (string) $account->key_ciphertext,
            );
        } catch (MerchantSecretUnreadable|InvalidArgumentException) {
            return null;
        }
    }

    /** The binding of a row's KMS form: its own id, in the world it lives in. */
    public function binding(string $accountRowId): SecretBinding
    {
        return new SecretBinding($this->tenants->id(), $this->tenants->mode(), SecretBinding::INVOICER, $accountRowId, self::SLOT);
    }

    /** The text the row's key is stored as, whichever form: the "key that was read" of an optimistic write. */
    public static function storedText(object $account): string
    {
        return (string) ($account->key_sealed ?? $account->key_ciphertext);
    }
}
