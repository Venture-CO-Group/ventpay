<?php

declare(strict_types=1);

namespace App\Modules\Metering\Domain\Contracts;

use App\Modules\Metering\Domain\TokenLot;
use App\Modules\Metering\Domain\TokenTransaction;
use App\Modules\Metering\Domain\TokenWallet;
use App\Modules\Metering\Domain\TokenWalletPage;

/**
 * Token wallets for the admin screen. Read only.
 *
 * There is no token PACKAGE entity: a purchase is a transaction, and
 * `token_package.purchased` is a ledger event. The specification's "packages"
 * part of the screen has nothing to read until the packages exist (M6.4b).
 */
interface TokenBrowse
{
    public function page(?string $cursor = null, int $limit = 25): TokenWalletPage;

    /** Null for anything that is not this tenant's wallet, a non-id included. */
    public function detail(string $walletId): ?TokenWallet;

    /**
     * Oldest first.
     *
     * @return list<TokenTransaction>
     */
    public function transactions(string $walletId): array;

    /**
     * Purchases with tokens left, oldest first — the order consumption and
     * expiry take them in.
     *
     * @return list<TokenLot>
     */
    public function openLots(string $walletId): array;
}
