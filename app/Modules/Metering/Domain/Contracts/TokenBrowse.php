<?php

declare(strict_types=1);

namespace App\Modules\Metering\Domain\Contracts;

use App\Modules\Metering\Domain\TokenLot;
use App\Modules\Metering\Domain\TokenTransactionPage;
use App\Modules\Metering\Domain\TokenWallet;
use App\Modules\Metering\Domain\TokenWalletPage;
use App\Modules\Platform\Domain\Listing\ListFilter;

/**
 * Token wallets for the admin screen. Read only.
 *
 * There is no token PACKAGE entity: a purchase is a transaction, and
 * `token_package.purchased` is a ledger event. The specification's "packages"
 * part of the screen has nothing to read until the packages exist (M6.4b).
 */
interface TokenBrowse
{
    public function page(?string $cursor = null, int $limit = 25, ListFilter $filter = new ListFilter): TokenWalletPage;

    /** Null for anything that is not this tenant's wallet, a non-id included. */
    public function detail(string $walletId): ?TokenWallet;

    /**
     * Newest first, a page at a time by the wallet's `sequence`. A wallet can
     * hold hundreds of thousands of movements — one per signature — and a
     * screen shows the latest.
     */
    public function transactions(string $walletId, ?string $cursor = null, int $limit = 25): TokenTransactionPage;

    /**
     * Purchases with tokens left, oldest first — the order consumption and
     * expiry take them in.
     *
     * @return list<TokenLot>
     */
    public function openLots(string $walletId): array;
}
