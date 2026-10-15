<?php

declare(strict_types=1);

namespace App\Modules\Billing\Domain\Contracts;

use App\Modules\Platform\Domain\Money\Money;

/**
 * What a tenant owes back to a customer, held to settle their next document
 * (HUMAN-QUEUE #93 (b), owner decision 2026-10-15): a refund that came back —
 * the card it went to is gone — is paid out as credit on the next invoice, not
 * by a transfer nobody models.
 */
interface CustomerCredits
{
    /** Opened once per returned refund; a replay is a no-op. */
    public function open(string $customerId, Money $amount, string $sourceRefundId): void;

    /** What is left to apply, in one currency. */
    public function available(string $customerId, string $currency): Money;
}
