<?php

declare(strict_types=1);

namespace App\Modules\Metering\Domain\Contracts;

use App\Modules\Metering\Domain\InsufficientTokens;
use App\Modules\Metering\Domain\TokenMovement;
use App\Modules\Metering\Domain\TokenWallet;
use Illuminate\Support\Carbon;

/**
 * Tokens: buying them, spending them, and knowing how many are left
 * (specifikáció 16).
 */
interface TokenWallets
{
    /** Idempotent: one wallet per customer and product. */
    public function open(string $customerId, string $productKey): TokenWallet;

    public function find(string $walletId): TokenWallet;

    /**
     * The wallet, if one has ever been opened for this customer and product.
     *
     * Separate from open() because a READ must not create: a balance endpoint
     * that opens wallets grows a row for every mistyped product, and answers a
     * typo with zero instead of "no such wallet".
     */
    public function walletFor(string $customerId, string $productKey): ?TokenWallet;

    public function balance(string $walletId): int;

    public function purchase(
        string $walletId,
        int $tokens,
        string $reference,
        ?Carbon $expiresAt = null,
    ): TokenMovement;

    /**
     * Spend tokens, once per key.
     *
     * The key is the caller's own name for what was paid for —
     * `ventsign:envelope_9f3a`. Called again with the same key it returns the
     * movement that already exists rather than raising: a duplicate report is
     * the normal working of an at-least-once world, and forcing every caller
     * to tell it apart from a real error is how one of them gets it wrong.
     *
     * @throws InsufficientTokens when the balance would go past the overdraft
     */
    public function consume(string $walletId, int $tokens, string $consumptionKey): TokenMovement;

    /**
     * Expire the lots whose day has passed, oldest first.
     *
     * Only what is LEFT on a lot expires: the part already spent became
     * revenue when it was spent, and writing it off again would count the same
     * tokens twice.
     *
     * @return int how many tokens expired
     */
    public function expire(Carbon $asOf): int;

    /** How deep this wallet may go below zero (specifikáció 16.4). */
    public function allowOverdraft(string $walletId, int $limit): void;
}
