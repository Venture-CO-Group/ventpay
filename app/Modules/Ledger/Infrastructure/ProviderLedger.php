<?php

declare(strict_types=1);

namespace App\Modules\Ledger\Infrastructure;

use App\Modules\Payments\Domain\Contracts\GatewayProviders;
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

    /** @var array<string, list<string>> */
    private array $unreadableRows = [];

    /** A page count no honest window reaches, and a runaway loop does. */
    private const MAX_PAGES = 1_000;

    /**
     * And a movement count, because the page ceiling is not a memory ceiling.
     *
     * A hundred thousand transactions, each with three Money objects and a
     * Carbon, is a couple of hundred megabytes against a CLI default of a
     * hundred and twenty-eight. Failing with a sentence beats failing with an
     * out-of-memory on the monthly re-run.
     */
    private const MAX_TRANSACTIONS = 50_000;

    public function __construct(private readonly PaymentGateway $gateway) {}

    /**
     * @return list<BalanceTransaction>
     */
    public function between(Carbon $from, Carbon $until): array
    {
        // Before the memo, every time. What is saved by reusing the fetch is
        // the network call; the check that this tenant has a provider account
        // written down is not part of the saving. Behind the memo, the second
        // tenant onwards would never reach it — and a tenant that never
        // configured the provider, or configured a live account against a test
        // key, would reconcile cleanly and close its months.
        $this->gateway->assertUsable();

        // And that this provider can answer the question at all. The
        // capability list says so (specifikáció 12.1), and until now nothing
        // in the application ever read it — `capabilities()` was declared by
        // every adapter and required by nobody.
        //
        // The cost of not asking is a LYING REPORT, not a missing feature. A
        // provider with no ledger API returns an empty window, the run reads
        // that as "the provider says nothing happened", and every settled
        // payment of ours becomes an `unknown_transaction` — a month that can
        // never close, and an operator explaining discrepancies one by one
        // that are an artefact of the provider having no such endpoint.
        // "I cannot tell you" and "nothing happened" are different answers in
        // accounting, and this is where they were being conflated.
        $this->gateway->capabilities()->require('payout_reporting');

        $key = $this->key($from, $until);

        if (! isset($this->windows[$key])) {
            [$this->windows[$key], $this->unreadableRows[$key]] = $this->fetch($from, $until);
        }

        return $this->windows[$key];
    }

    /**
     * Rows in this window the adapter could not read, by the provider's own id.
     *
     * Reported rather than thrown: the ledger is the whole platform's, so one
     * row in a shape the adapter has not been taught would otherwise stop
     * every tenant's reconciliation until somebody shipped a fix — and no
     * month would close in the meantime.
     *
     * @return list<string>
     */
    public function unreadableIn(Carbon $from, Carbon $until): array
    {
        return $this->unreadableRows[$this->key($from, $until)] ?? [];
    }

    private function key(Carbon $from, Carbon $until): string
    {
        return $this->provider().'|'.$from->toIso8601String().'/'.$until->toIso8601String();
    }

    /**
     * In the key because the memo outlives no more than one command, but the
     * key should still say what it is keyed on.
     */
    private function provider(): string
    {
        // The deployment's configured gateway: the provider ledger is the
        // deployment's, read once for the whole platform.
        return app(GatewayProviders::class)->configured();
    }

    /**
     * @return array{0: list<BalanceTransaction>, 1: list<string>}
     */
    private function fetch(Carbon $from, Carbon $until): array
    {
        $transactions = [];
        $unreadable = [];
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

            foreach ($page->unreadable as $reference) {
                $unreadable[] = $reference;
            }

            $cursor = $page->nextCursor;

            if (count($transactions) > self::MAX_TRANSACTIONS) {
                throw new \RuntimeException(sprintf(
                    'The window holds more than %d provider movements. Split it: '
                    .'ventpay:reconcile --from=… --until=… takes any window, not only a whole day.',
                    self::MAX_TRANSACTIONS,
                ));
            }

            if (++$pages > self::MAX_PAGES) {
                // A provider that never stops paging would otherwise hold this
                // process for ever, and a reconciliation that never finishes
                // is a month that never closes.
                throw new \RuntimeException(
                    'The provider returned more balance transaction pages than any real window has.'
                );
            }
        } while ($cursor !== null);

        return [$transactions, $unreadable];
    }
}
