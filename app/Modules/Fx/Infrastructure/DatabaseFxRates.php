<?php

declare(strict_types=1);

namespace App\Modules\Fx\Infrastructure;

use App\Modules\Fx\Domain\Contracts\FxProvider;
use App\Modules\Fx\Domain\Contracts\FxRates;
use App\Modules\Fx\Domain\FxQuote;
use App\Modules\Fx\Domain\FxSourceUnreadable;
use App\Modules\Fx\Domain\StoredRate;
use App\Modules\Fx\Domain\UnknownFxCurrency;
use App\Modules\Platform\Domain\Contracts\Currencies;
use Illuminate\Database\DatabaseManager;
use Illuminate\Database\Query\Builder;
use Illuminate\Database\QueryException;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\Date;
use Illuminate\Support\Str;
use LogicException;

/**
 * The stored quotations (specifikáció 7.3).
 *
 * Nothing here converts and nothing here estimates: it fetches, it writes once
 * per day, currency and published value, and it answers which quotation
 * applies. The separation is deliberate — a converter that could fetch would
 * fetch on the request path the first time a rate was missing, and a customer
 * would wait on a central bank for a figure that should already be on disk.
 *
 * Both ends of this class are keyed to the configured source, and that is the
 * load-bearing part. A row written under a different adapter — or under the
 * null driver, whose numbers are invented — is not a quotation this deployment
 * may cite, and on a shared day the two would otherwise compete with nothing
 * to separate them.
 */
final readonly class DatabaseFxRates implements FxRates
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

        /** @var list<string> $unreadable */
        $unreadable = [];

        foreach ($this->currencies->all() as $currency) {
            if ($currency->code === $this->ledgerCurrency()) {
                // The book currency does not need a quotation against itself,
                // and storing 1.0 would make "we have a rate" true for a
                // conversion that never consults one.
                continue;
            }

            try {
                $quote = $provider->quote($currency->code, $quoteDate);
            } catch (UnknownFxCurrency) {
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

            if ($quote->source !== $source) {
                // The driver's registered name and what the adapter says it is
                // have to agree, because the first is what lands in the column
                // the reader filters on. An adapter registered under one name
                // and answering as another would write quotations nothing ever
                // reads — silently, which is the part that matters.
                throw new LogicException(
                    "The '{$source}' driver answered as '{$quote->source}'; the source a quotation "
                    .'is stored under must be the source it came from.'
                );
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
                    'fetched_at' => Date::now(),
                    'created_at' => Date::now(),
                    'updated_at' => Date::now(),
                ]));

                $stored++;
            } catch (UniqueConstraintViolationException) {
                // Two loads racing on the same new figure. Both would write the
                // same thing, so losing is the same as winning.
            } catch (QueryException) {
                // The schema refused it — a CHECK, most likely: the adapter's
                // shape rules are looser than the column's, so a rate with
                // twenty decimals passes one and not the other.
                //
                // Caught per currency for the same reason the unreadable
                // quotations are: uncaught, this leaves the loop, and every
                // currency *after* it in the registry goes unloaded too. The
                // staleness threshold counts on all of them at once, so within
                // a few days that is foreign currency billing stopped.
                $unreadable[] = $currency->code;
            }
        }

        if ($unreadable !== []) {
            throw FxSourceUnreadable::forCurrencies($unreadable, $quoteDate);
        }

        return $stored;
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
            // The latest observation of that day, by the counter rather than
            // by the clock: `fetched_at` loses its microseconds on the way into
            // the column, so two observations in one second would tie and be
            // separated by a random UUID — a correction and the figure it
            // corrects chosen between by chance.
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
            ->orderByDesc('sequence')
            ->first();

        return $latest !== null
            && (string) $latest->rate === $quote->rate
            && (int) $latest->unit === $quote->unit;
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
