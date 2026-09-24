<?php

declare(strict_types=1);

namespace App\Modules\Metering\Domain;

/**
 * A customer's balance for one product (specifikáció 16.1).
 */
final readonly class TokenWallet
{
    public function __construct(
        public string $id,
        public string $customerId,
        public string $productKey,
        public int $balance,
        public int $overdraftLimit = 0,
        public ?int $lowBalanceThreshold = null,
    ) {}

    /**
     * At or under the low-balance threshold — the same `<=` the low-balance
     * announcement uses, said in one place instead of in each screen.
     */
    public function isLow(): bool
    {
        return $this->lowBalanceThreshold !== null && $this->balance <= $this->lowBalanceThreshold;
    }
}
