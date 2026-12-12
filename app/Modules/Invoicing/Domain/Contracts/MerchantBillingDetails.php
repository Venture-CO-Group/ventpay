<?php

declare(strict_types=1);

namespace App\Modules\Invoicing\Domain\Contracts;

use App\Modules\Invoicing\Domain\MerchantFiscal\MerchantBuyer;

/**
 * The guest's invoice details, as the consumer app gives them (HUMAN-QUEUE #152
 * (e)): per merchant, the latest. Validation of presence is the request's; the
 * provider requires a name and a complete address.
 */
interface MerchantBillingDetails
{
    public function remember(string $merchantId, string $customerId, MerchantBuyer $buyer): void;
}
