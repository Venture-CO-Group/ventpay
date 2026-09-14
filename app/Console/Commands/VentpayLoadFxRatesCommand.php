<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Modules\Fx\Domain\Contracts\FxRates;
use App\Modules\Platform\Domain\Contracts\TenantContext;
use App\Modules\Platform\Domain\Contracts\TenantDirectory;
use Illuminate\Console\Command;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Log;
use InvalidArgumentException;
use RuntimeException;
use Throwable;

/**
 * The daily pull of the central bank's quotations (specifikáció 7.3).
 *
 * Idempotent by the table's own key, so running it twice in a day writes one
 * row per currency — which matters because the retry below is a real retry and
 * not an "if it looks like it failed" retry.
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

    public function handle(FxRates $rates, TenantDirectory $tenants): int
    {
        try {
            $date = $this->day();
        } catch (InvalidArgumentException $e) {
            $this->error($e->getMessage());

            return self::FAILURE;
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
                $stored = app(TenantContext::class)
                    ->runFor($tenant->id, fn (): int => $rates->load($date));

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
                    'reason' => $e->getMessage(),
                ]);
            }
        }

        Log::error('Exchange rates could not be loaded.', [
            'date' => $date,
            'attempts' => $attempts,
            'reason' => $last->getMessage(),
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
            return Carbon::now('Europe/Budapest')->toDateString();
        }

        if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $given) !== 1) {
            throw new InvalidArgumentException("'{$given}' is not a YYYY-MM-DD date.");
        }

        return $given;
    }
}
