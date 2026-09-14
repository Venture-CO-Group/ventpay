<?php

declare(strict_types=1);

namespace App\Modules\Ledger\Infrastructure;

use App\Modules\Payments\Domain\Contracts\PaymentGateway;
use App\Modules\Payments\Domain\Gateway\BalanceTransaction;
use Illuminate\Support\Carbon;

/**
 * The provider's ledger for a window, fetched once.
 *
 * One provider account serves every tenant, so the answer is the same for all
 * of them — and the nightly run asks once per tenant *and* per currency. Left
 * to itself that is two hundred tenants times two currencies times fifty pages
 * of the same list: twenty thousand requests a night against a read limit of a
 * hundred a second, where the job rate-limits itself, the 429 comes back as an
 * unreadable answer, the window is recorded as failed and the month cannot
 * close until somebody re-runs it by hand.
 *
 * The partitioning — whose a movement is, which currency's run it belongs to —
 * already happens in memory. Only the fetching needed to stop repeating.
 *
 * Held for the life of the process, which is one command. Not a cache with an
 * expiry: a run asks about a closed window in the past, and the answer to that
 * does not change while the command is running.
 */
final class ProviderLedger
{
    /** @var array<string, list<BalanceTransaction>> */
    private array $windows = [];

    /** A page count no honest window reaches, and a runaway loop does. */
    private const MAX_PAGES = 1_000;

    public function __construct(private readonly PaymentGateway $gateway) {}

    /**
     * @return list<BalanceTransaction>
     */
    public function between(Carbon $from, Carbon $until): array
    {
        $key = $from->toIso8601String().'/'.$until->toIso8601String();

        return $this->windows[$key] ??= $this->fetch($from, $until);
    }

    /**
     * @return list<BalanceTransaction>
     */
    private function fetch(Carbon $from, Carbon $until): array
    {
        $transactions = [];
        $cursor = null;
        $pages = 0;

        do {
            // Not filtered by currency: the provider's filter is on the
            // settlement balance, and the movements a run looks for are the
            // ones the customer was charged in. A EUR payment settled into a
            // HUF balance is invisible to `currency=eur` and lands in the HUF
            // list, where nothing of ours matches it.
            $page = $this->gateway->balanceTransactions($from, $until, null, $cursor);

            // Appended, not spread into a new array each time: spreading
            // copies everything already collected on every page, which on a
            // busy month is quadratic in the number of movements.
            foreach ($page->transactions as $transaction) {
                $transactions[] = $transaction;
            }

            $cursor = $page->nextCursor;

            if (++$pages > self::MAX_PAGES) {
                // A provider that never stops paging would otherwise hold this
                // process for ever, and a reconciliation that never finishes
                // is a month that never closes.
                throw new \RuntimeException(
                    'The provider returned more balance transaction pages than any real window has.'
                );
            }
        } while ($cursor !== null);

        return $transactions;
    }
}
