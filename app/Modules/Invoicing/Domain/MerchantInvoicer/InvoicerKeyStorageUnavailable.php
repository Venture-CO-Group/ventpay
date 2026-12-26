<?php

declare(strict_types=1);

namespace App\Modules\Invoicing\Domain\MerchantInvoicer;

use App\Modules\Platform\Domain\Problem\Conflict;
use RuntimeException;

final class InvoicerKeyStorageUnavailable extends RuntimeException implements Conflict
{
    public static function make(): self
    {
        return new self('No usable key ring is configured on this deployment, so no agent key can be accepted (VENTPAY_KMS_KEYS, ADR 0014).');
    }

    public function problemType(): string
    {
        return 'invoicer-key-storage-unavailable';
    }
}
