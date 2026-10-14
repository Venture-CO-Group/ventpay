<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Modules\Fx\Domain\Contracts\FxRates;
use App\Modules\Fx\Domain\FxSourceUnreadable;
use App\Modules\Platform\Domain\Contracts\TenantContext;
use App\Modules\Platform\Domain\Contracts\TenantDirectory;
use App\Modules\Platform\Domain\Tenancy\Mode;
use App\Support\Logging\SafeReason;
use Illuminate\Console\Command;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Sleep;
use InvalidArgumentException;
use RuntimeException;
use Throwable;

/**
 * The daily pull of the central bank's quotations (specifikáció 7.3).
 *
 * Idempotent because the loader compares each quotation against the latest one
 * already held for that day and skips it when nothing changed — which matters
 * because the retry below is a real retry and not an "if it looks like it
 * failed" retry. Not by a database key: keyed on the published value, a
 * publisher that corrected a day and then withdrew the correction could never
 * get back to its original figure.
 *
 * It binds a tenant only because the rates table is read through the
 * application connection like everything else; the rows themselves belong to
 * nobody. One tenant is enough, and the first is as good as any: loading the
 * same public quotations once per tenant would be the same request repeated
 * two hundred times for one answer.
 */
final class VentpayLoadFxRatesCommand extends Command
{
    /** @var string */
    protected $signature = 'ventpay:load-fx-rates
        {--date= : The quotation day, YYYY-MM-DD. Defaults to today.}
        {--attempts=3 : How many times to ask before giving up.}';

    /** @var string */
    protected $description = 'Load the day\'s exchange rates from the configured source.';

    private const BACKOFF_SECONDS = 2;

    private const PUBLISHER_TIMEZONE = 'Europe/Budapest';

    public function handle(FxRates $rates, TenantDirectory $tenants): int
    {
        try {
            $date = $this->day();
        } catch (InvalidArgumentException $e) {
            $this->error($e->getMessage());

            return self::FAILURE;
        }

        if ((string) Config::get('ventpay.fx.provider') === 'null') {
            // Said out loud rather than reported as "0 quotations stored":
            // those two lines look the same in a log and mean opposite things.
            // One is a day the source published nothing; this one is a
            // deployment with no source at all, and a conversion here will
            // refuse rather than quietly use an invented figure.
            $this->info('No exchange rate source is configured; no rates loaded.');

            return self::SUCCESS;
        }

        $tenant = $tenants->all()[0] ?? null;

        if ($tenant === null) {
            // Nothing to load against, and nothing wrong: a deployment with no
            // tenants has no invoices to convert for either.
            $this->info('No tenants yet; no rates loaded.');

            return self::SUCCESS;
        }

        $attempts = max(1, (int) $this->option('attempts'));
        $last = new RuntimeException('no attempt was made');

        for ($attempt = 1; $attempt <= $attempts; $attempt++) {
            try {
                // The rates are no world's: test, the one that always exists,
                // for whatever the load records under the tenant it borrows.
                $stored = app(TenantContext::class)
                    ->runFor($tenant->id, fn (): int => $rates->load($date), Mode::Test);

                $this->info("{$stored} quotation(s) stored for {$date}.");

                return self::SUCCESS;
            } catch (Throwable $e) {
                // Retried, because a central bank's service being briefly
                // unavailable is ordinary and yesterday's quotation is what
                // stands in the meantime. Never widened into "store something
                // anyway": the staleness rule above decides how long the old
                // one may be used, and that decision is not this command's.
                $last = $e;

                Log::warning('Loading exchange rates failed; will try again.', [
                    'date' => $date,
                    'attempt' => $attempt,
                    'reason' => SafeReason::of($e),
                ]);

                if ($attempt < $attempts) {
                    // Backed off, because an immediate retry against a service
                    // that is briefly down is three requests in one second and
                    // no more likely to succeed than one.
                    Sleep::for($attempt * self::BACKOFF_SECONDS)->seconds();
                }
            }
        }

        Log::error('Exchange rates could not be loaded.', [
            'date' => $date,
            'attempts' => $attempts,
            'reason' => SafeReason::of($last),
            // Which quotations, when the source was readable but some of its
            // rows were not: "the load failed" is not actionable, "JPY could
            // not be read" is.
            'currencies' => $last instanceof FxSourceUnreadable ? implode(', ', $last->currencies) : '',
        ]);

        // Non-zero, so the scheduler's own alerting sees it. A day with no
        // quotation is a day the staleness threshold starts counting from.
        $this->error("Could not load rates for {$date}; see the log.");

        return self::FAILURE;
    }

    private function day(): string
    {
        $given = $this->option('date');

        if (! is_string($given) || $given === '') {
            // The publisher's calendar, not a tenant's: a quotation is a fact
            // of the central bank's day, and a tenant in Lisbon does not ask
            // the same source for a different one.
            return Carbon::now(self::PUBLISHER_TIMEZONE)->toDateString();
        }

        if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $given) !== 1) {
            throw new InvalidArgumentException("'{$given}' is not a YYYY-MM-DD date.");
        }

        return $given;
    }
}
