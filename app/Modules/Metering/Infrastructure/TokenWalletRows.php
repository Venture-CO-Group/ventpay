<?php

declare(strict_types=1);

namespace App\Modules\Metering\Infrastructure;

use App\Modules\Metering\Domain\TokenWallet;

/** A `token_wallets` row as a `TokenWallet` — once, for both readers. */
final class TokenWalletRows
{
    public static function wallet(object $row): TokenWallet
    {
        return new TokenWallet(
            id: (string) $row->id,
            customerId: (string) $row->customer_id,
            productKey: (string) $row->product_key,
            balance: (int) $row->balance,
            overdraftLimit: (int) $row->overdraft_limit,
            lowBalanceThreshold: $row->low_balance_threshold === null ? null : (int) $row->low_balance_threshold,
        );
    }
}
