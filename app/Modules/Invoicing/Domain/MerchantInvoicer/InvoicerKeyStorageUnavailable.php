<?php

declare(strict_types=1);

namespace App\Modules\Invoicing\Domain\MerchantInvoicer;

use App\Modules\Platform\Domain\Problem\Conflict;
use RuntimeException;

final class InvoicerKeyStorageUnavailable extends RuntimeException implements Conflict
{
    public static function make(): self
    {
        return new self('Neither a usable KMS key ring (VENTPAY_KMS_KEYS, ADR 0014) nor the legacy merchant secrets key (VENTPAY_MERCHANT_SECRETS_KEY) is configured on this deployment, so no agent key can be accepted.');
    }

    public function problemType(): string
    {
        return 'invoicer-key-storage-unavailable';
    }
}
