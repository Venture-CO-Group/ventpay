<?php

declare(strict_types=1);

namespace App\Modules\Fx\Infrastructure;

use App\Modules\Fx\Domain\Contracts\FxProvider;
use App\Modules\Fx\Domain\Contracts\FxRates;
use App\Modules\Fx\Domain\Contracts\FxRateWatch;
use App\Modules\Fx\Domain\FxQuote;
use App\Modules\Fx\Domain\FxSourceUnreadable;
use App\Modules\Fx\Domain\FxWatch;
use App\Modules\Fx\Domain\StoredRate;
use App\Modules\Fx\Domain\UnknownFxCurrency;
use App\Modules\Platform\Domain\Contracts\Currencies;
use Illuminate\Database\DatabaseManager;
use Illuminate\Database\Query\Builder;
use Illuminate\Database\QueryException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\Date;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use LogicException;

/**
 * The stored quotations (specifikáció 7.3).
 *
 * Nothing here converts and nothing here estimates: it fetches, it records what
 * changed, and it answers which quotation applies. The separation is deliberate
 * — a converter that could fetch would fetch on the request path the first time
 * a rate was missing, and a customer would wait on a central bank for a figure
 * that should already be on disk.
 *
 * A day and a currency may hold several rows. Loading the same figure twice
 * writes nothing, but a publisher that corrects a day — or withdraws the
 * correction — writes a further observation, and the one that stands is the one
 * whose *reading* is newest, not the one whose row arrived last.
 *
 * Both ends of this class are keyed to the configured source, and that is the
 * load-bearing part. A row written under a different adapter — or under the
 * null driver, whose numbers are invented — is not a quotation this deployment
 * may cite, and on a shared day the two would otherwise compete with nothing
 * to separate them.
 */
final readonly class DatabaseFxRates implements FxRates, FxRateWatch
{
    /**
     * The driver name that means "no publisher". Its quotations are invented,
     * and neither the writer nor the reader below touches the table under it.
     */
    private const NO_SOURCE = 'null';

    public function __construct(
        private DatabaseManager $database,
        private FxProviderFactory $providers,
        private Currencies $currencies,
    ) {}

    public function load(string $quoteDate): int
    {
        $source = $this->source();

        if ($source === self::NO_SOURCE) {
            // The null driver publishes nothing; it invents round numbers so
            // the system builds and the suite runs with no credentials. This
            // table is exactly where an invented number turns into a figure on
            // a document, so it is not written here — not even behind FX_LIVE,
            // which the null driver is deliberately allowed past.
            //
            // A deployment with no source configured therefore has no rates,
            // and a conversion refuses. That is the correct failure: a refusal
            // somebody has to answer beats an invoice issued at 400,00.
            return 0;
        }

        $provider = $this->provider();
        $stored = 0;
        $asked = 0;
        $unknown = 0;

        /** @var list<string> $unreadable */
        $unreadable = [];

        foreach ($this->currencies->all() as $currency) {
            if ($currency->code === $this->ledgerCurrency()) {
                // The book currency does not need a quotation against itself,
                // and storing 1.0 would make "we have a rate" true for a
                // conversion that never consults one.
                continue;
            }

            $asked++;

            try {
                $quote = $provider->quote($currency->code, $quoteDate);
            } catch (UnknownFxCurrency) {
                $unknown++;

                // The source does not publish this one. Not an error — the
                // registry holds what we can price in, the source holds what
                // it quotes, and the two are allowed to differ.
                continue;
            } catch (FxSourceUnreadable) {
                // This quotation, not the day. One currency the adapter cannot
                // parse must not take the others with it: the staleness
                // threshold counts on all of them at once, so a single bad
                // field on the source's side would stop foreign currency
                // billing entirely within a few days. The run still fails —
                // loudly, at the end, naming what it had to skip.
                //
                // FxSourceUnavailable is deliberately not caught here: a
                // service that is down is not a per-currency problem, and
                // asking it once per currency is work done for nothing.
                $unreadable[] = $currency->code;

                continue;
            }

            // Every field of the row's identity, checked against what was
            // asked for. The source name matters because it is what the reader
            // filters on — an adapter registered under one name and answering
            // as another writes quotations nothing ever reads. The currency and
            // the day matter more: a quotation filed under the wrong currency
            // is a rate that multiplies the wrong invoice, and the reader would
            // happily use it.
            foreach ([
                'source' => [$source, $quote->source],
                'currency' => [$currency->code, $quote->currency],
                'quotation day' => [$quoteDate, $quote->quoteDate],
            ] as $field => [$expected, $answered]) {
                if ($expected !== $answered) {
                    throw new LogicException(
                        "Asked the '{$source}' source for {$currency->code} on {$quoteDate} and the "
                        ."{$field} came back as '{$answered}' rather than '{$expected}'."
                    );
                }
            }

            if ($this->alreadyObserved($source, $quote)) {
                // The same figure we already hold for that day. The daily job
                // run twice is the ordinary case, not an error.
                //
                // Compared against the *latest* observation rather than keyed
                // in the database, because the comparison has to be one-sided:
                // a publisher that corrects a day and then withdraws the
                // correction re-publishes a figure this table already holds,
                // and that third observation must go in and win. Keyed on the
                // value it would have collided with its own first row and been
                // swallowed, leaving the withdrawn correction standing.
                continue;
            }

            if ($this->jumped($source, $quote)) {
                // Not stored, and loud (HUMAN-QUEUE #5): a quotation that moved
                // further in one step than the guard allows is more likely a
                // corrupted or tampered answer than a market — the MNB is
                // reachable only over plain HTTP, and a rate multiplies every
                // foreign invoice and its VAT. A real move of that size is
                // rare and gets a person, who raises the guard for the day.
                Log::error('A quotation moved beyond the daily guard; it was not stored.', [
                    'currency' => $currency->code,
                    'quote_date' => $quoteDate,
                    'guard_percent' => (int) Config::get('ventpay.fx.max_step_percent', 10),
                ]);

                $unreadable[] = $currency->code;

                continue;
            }

            try {
                // Through a transaction so a constraint violation rolls back to
                // a savepoint rather than poisoning the caller's.
                $this->database->connection()->transaction(fn () => $this->table()->insert([
                    'id' => (string) Str::uuid(),
                    'currency' => $quote->currency,
                    'unit' => $quote->unit,
                    'rate' => $quote->rate,
                    'quote_date' => $quote->quoteDate,
                    'source' => $source,
                    // With the microseconds, written as a string: bound as a
                    // Carbon it would go through the connection's date format,
                    // which stops at the second — and two readings a fraction
                    // apart would then tie.
                    'fetched_at' => $quote->observedAt->format('Y-m-d H:i:s.uP'),
                    'created_at' => Date::now(),
                    'updated_at' => Date::now(),
                ]));

                $stored++;
            } catch (QueryException $e) {
                $state = (string) $e->getCode();

                // No 23505 branch, deliberately. The only unique constraints on
                // this table are a random UUID and the sequence, so two
                // concurrent loads do not collide — they both insert, and the
                // ordering decides. A branch here would describe a protection
                // that does not exist, and the last three rounds of review all
                // turned up a comment doing exactly that.
                if (! str_starts_with($state, '23') && $state !== '22001') {
                    // Classes 23 and 22001 are the schema refusing *this
                    // quotation* — a CHECK, most likely, because the adapter's
                    // shape rules are looser than the column's. Everything else
                    // is the database itself: a lost connection, a deadlock, a
                    // missing grant. Swallowing those would report the source's
                    // quotations as unreadable when the source answered
                    // perfectly, and send whoever is on call the wrong way.
                    throw $e;
                }

                // Caught per currency for the same reason the unreadable
                // quotations are: uncaught, this leaves the loop, and every
                // currency *after* it in the registry goes unloaded too. The
                // staleness threshold counts on all of them at once, so within
                // a few days that is foreign currency billing stopped.
                //
                // Logged with the SQLSTATE, because "EUR could not be read"
                // without a reason is not something anybody can act on.
                Log::warning('A quotation was refused by the schema.', [
                    'currency' => $currency->code,
                    'quote_date' => $quoteDate,
                    'sqlstate' => $state,
                ]);

                $unreadable[] = $currency->code;
            }
        }

        if ($unreadable !== []) {
            throw FxSourceUnreadable::forCurrencies($unreadable, $quoteDate);
        }

        if ($asked > 0 && $unknown === $asked && ! Carbon::parse($quoteDate)->isWeekend()) {
            // Every currency came back unquoted. On a holiday that is the
            // truth and nothing is wrong — but it is also what a changed date
            // format on the source's side looks like, and that version ends in
            // every conversion refusing three days later with nothing in any
            // log to explain it.
            //
            // Weekends are excluded because they are not news: left in, this
            // line would fire a hundred and four times a year, and the one
            // firing that means something would be invisible among them.
            Log::warning('The exchange rate source quoted nothing at all.', [
                'quote_date' => $quoteDate,
                'currencies_asked' => $asked,
            ]);
        }

        return $stored;
    }

    public function watch(string $currency, string $onDate): ?FxWatch
    {
        $latest = $this->applicableOn($currency, $onDate);

        if ($latest === null) {
            return null;
        }

        $previous = $this->table()
            ->where('currency', $latest->currency)
            ->where('source', $latest->source)
            ->where('quote_date', '<', $latest->quoteDate)
            ->orderByDesc('quote_date')
            ->orderByDesc('fetched_at')
            ->orderByDesc('sequence')
            ->first(['rate', 'unit']);

        return new FxWatch(
            currency: $latest->currency,
            quoteDate: $latest->quoteDate,
            rate: $latest->rate,
            unit: $latest->unit,
            previousRate: $previous === null ? null : (string) $previous->rate,
            previousUnit: $previous === null ? null : (int) $previous->unit,
        );
    }

    public function find(string $rateId): ?StoredRate
    {
        if (! Str::isUuid($rateId)) {
            return null;
        }

        $row = $this->table()->where('id', $rateId)->first();

        if ($row === null) {
            return null;
        }

        return new StoredRate(
            id: (string) $row->id,
            currency: (string) $row->currency,
            unit: (int) $row->unit,
            rate: (string) $row->rate,
            quoteDate: Str::before((string) $row->quote_date, ' '),
            source: (string) $row->source,
        );
    }

    public function applicableOn(string $currency, string $onDate): ?StoredRate
    {
        $source = $this->source();

        if ($source === self::NO_SOURCE) {
            // Nothing was loaded, so nothing may be read. Without this, rows
            // left behind by an earlier configuration would answer for a
            // deployment that has no source at all.
            return null;
        }

        $row = $this->table()
            ->where('currency', strtoupper($currency))
            ->where('source', $source)
            // Never a later one. A quotation published tomorrow is as invented
            // for today's performance as one we made up — interpolation in the
            // other direction.
            ->where('quote_date', '<=', $onDate)
            ->orderByDesc('quote_date')
            // The latest *reading* of that day, not the latest row. Two loads
            // can overlap — a manual backfill beside the scheduled run — and
            // the one that asked earlier can insert later; ordered by the row's
            // own arrival, the stale reading would then beat the correction,
            // permanently, on a table with no UPDATE grant.
            ->orderByDesc('fetched_at')
            // And the counter underneath, so the order is total even when two
            // readings share a microsecond.
            ->orderByDesc('sequence')
            ->first();

        if ($row === null) {
            return null;
        }

        return new StoredRate(
            id: (string) $row->id,
            currency: (string) $row->currency,
            unit: (int) $row->unit,
            // As a string. Read as a float, a rate carries a binary rounding
            // error into an amount somebody pays.
            rate: (string) $row->rate,
            quoteDate: Str::before((string) $row->quote_date, ' '),
            source: (string) $row->source,
        );
    }

    /**
     * Whether the latest observation of that day already says exactly this.
     */
    private function alreadyObserved(string $source, FxQuote $quote): bool
    {
        $latest = $this->table()
            ->where('source', $source)
            ->where('currency', $quote->currency)
            ->where('quote_date', $quote->quoteDate)
            ->orderByDesc('fetched_at')
            ->orderByDesc('sequence')
            ->first();

        return $latest !== null
            && (string) $latest->rate === $quote->rate
            && (int) $latest->unit === $quote->unit;
    }

    /**
     * Whether the quotation moved more than the guard allows from the latest
     * stored one of an EARLIER day (#5). Per unit, in exact decimal
     * arithmetic — a rate is a multiplier, never a float. A first quotation
     * has nothing to move from.
     */
    private function jumped(string $source, FxQuote $quote): bool
    {
        $previous = $this->table()
            ->where('source', $source)
            ->where('currency', $quote->currency)
            ->where('quote_date', '<', $quote->quoteDate)
            ->orderByDesc('quote_date')
            ->orderByDesc('fetched_at')
            ->orderByDesc('sequence')
            ->first(['rate', 'unit']);

        if ($previous === null) {
            return false;
        }

        $before = bcdiv((string) $previous->rate, (string) (int) $previous->unit, 12);
        $now = bcdiv($quote->rate, (string) $quote->unit, 12);

        if (bccomp($before, '0', 12) <= 0) {
            return false;
        }

        $change = bcdiv(bcmul(bcsub($now, $before, 12), '100', 12), $before, 12);
        $limit = (string) max(1, (int) Config::get('ventpay.fx.max_step_percent', 10));

        return bccomp(ltrim($change, '-'), $limit, 12) > 0;
    }

    private function provider(): FxProvider
    {
        return $this->providers->make();
    }

    private function source(): string
    {
        return (string) Config::get('ventpay.fx.provider');
    }

    private function ledgerCurrency(): string
    {
        return (string) Config::get('ventpay.money.ledger_currency');
    }

    private function table(): Builder
    {
        return $this->database->connection()->table('fx_rates');
    }
}
