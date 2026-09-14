<?php

declare(strict_types=1);

namespace App\Modules\Payments\Domain\Gateway;

/**
 * One page of the provider's ledger, with the handle for the next.
 *
 * Paged rather than "give me the month": a busy month is tens of thousands of
 * movements, and a call that asks for all of them is a call that times out
 * half way and leaves the reconciliation with a partial answer it cannot tell
 * from a complete one.
 */
final readonly class BalanceTransactionPage
{
    /**
     * @param  list<BalanceTransaction>  $transactions
     */
    public function __construct(
        public array $transactions,
        public ?string $nextCursor = null,
    ) {}

    public function hasMore(): bool
    {
        return $this->nextCursor !== null;
    }
}
