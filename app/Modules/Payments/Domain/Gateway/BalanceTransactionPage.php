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
     * @param  list<string>  $unreadable  provider ids of rows we could not parse
     */
    public function __construct(
        public array $transactions,
        public ?string $nextCursor = null,
        /**
         * Rows the adapter could not read, by the provider's own id.
         *
         * Reported rather than thrown, and the difference matters because one
         * provider account serves every tenant: a single row in a new shape
         * would otherwise stop the reconciliation of the whole platform, for
         * every tenant and every currency, until somebody shipped an adapter
         * fix — with no month closable in the meantime. A named row an
         * operator can look at is a smaller problem than a month that will not
         * close.
         */
        public array $unreadable = [],
    ) {}

    public function hasMore(): bool
    {
        return $this->nextCursor !== null;
    }
}
