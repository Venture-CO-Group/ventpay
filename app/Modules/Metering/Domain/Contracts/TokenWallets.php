<?php

declare(strict_types=1);

namespace App\Modules\Metering\Domain\Contracts;

use App\Modules\Metering\Domain\InsufficientTokens;
use App\Modules\Metering\Domain\PaidWalletOverdraftRefused;
use App\Modules\Metering\Domain\RevokedTokens;
use App\Modules\Metering\Domain\TokenMovement;
use App\Modules\Metering\Domain\TokenWallet;
use App\Modules\Platform\Domain\Money\Money;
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
     * A lot that was PAID for (M6.4b): a token package's sale, its net value
     * N as the lot's value, and the billing document it was paid through.
     *
     * Every token that leaves it — consumed or expired — releases its share
     * of N, and the ledger books that release from the liability to revenue.
     * Idempotent on the document: a replayed payment credits the wallet once.
     */
    public function creditPaidLot(
        string $walletId,
        int $tokens,
        string $reference,
        ?Carbon $expiresAt,
        Money $value,
        string $billingDocumentId,
    ): TokenMovement;

    /**
     * Take back what is still unspent on the lot paid through this document
     * — its tokens and the value they carried — for a credit note (M6.4b PR
     * 6). Released to no one: the credit note reverses the liability itself,
     * so no `tokens.*` event is written. Idempotent on the reference.
     */
    public function revokeUnspent(string $billingDocumentId, string $reference): RevokedTokens;

    /** Whether a paid lot exists for this billing document. */
    public function creditedFor(string $billingDocumentId): bool;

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

    /**
     * How deep this wallet may go below zero (specifikáció 16.4).
     *
     * @throws PaidWalletOverdraftRefused for a non-zero limit on a wallet that holds a paid lot (#82 a)
     */
    public function allowOverdraft(string $walletId, int $limit): void;
}
