<?php

declare(strict_types=1);

namespace App\Modules\Platform\Application\Secrets;

use App\Modules\Platform\Domain\Contracts\SecretSealer;

/** What an operator is told when the sealer is the Null one — the reason, in words, and never a key. */
final class SealerUnavailable
{
    public static function message(SecretSealer $sealer): string
    {
        return $sealer->unavailableReason() === SecretSealer::UNAVAILABLE_LIBRARY
            ? 'The crypto-core library is not loaded (CRYPTO_CORE_LIBRARY, PHP FFI): nothing can be sealed or opened here.'
            : 'The key ring is not usable: check VENTPAY_KMS_KEYS and VENTPAY_KMS_ACTIVE_KID.';
    }
}
