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

    /**
     * Merchant documents of this guest that are not final yet (pending or failed): they
     * need the very details forgetting would erase. Issued and abandoned ones do not
     * count: the issued keeps its own snapshot, an abandoned one is a person's matter.
     */
    public function unfinishedDocumentsFor(string $customerId): int;

    /**
     * Forgetting the guest (GDPR art. 17): the details kept for FUTURE documents go. The
     * `buyer` snapshot of an issued document stays — ten years of accounting retention.
     */
    public function forget(string $customerId): void;
}
