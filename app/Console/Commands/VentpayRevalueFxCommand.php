<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Console\Commands\Concerns\ChoosesMode;
use App\Modules\Ledger\Infrastructure\LedgerRevaluation;
use App\Modules\Platform\Domain\Contracts\TenantContext;
use App\Modules\Platform\Domain\Contracts\TenantDirectory;
use Illuminate\Console\Command;
use Illuminate\Support\Carbon;

/**
 * Period-end revaluation of the open foreign-currency positions (ADR 0011,
 * owner decision 2026-10-15). Scheduled for the balance-sheet date; run by hand
 * for any other. Idempotent per day: a second run books nothing.
 */
final class VentpayRevalueFxCommand extends Command
{
    use ChoosesMode;

    /** @var string */
    protected $signature = 'ventpay:revalue-fx
        {--date= : YYYY-MM-DD, the balance-sheet date (defaults to the last day of the previous year)}
        {--mode= : test or live (required once live payments are on)}';

    /** @var string */
    protected $description = 'Revalue open foreign-currency positions at a period-end quotation (4800/5400)';

    public function handle(TenantDirectory $directory, TenantContext $tenants, LedgerRevaluation $revaluation): int
    {
        $date = $this->option('date');

        if ($date !== null && (preg_match('/^\d{4}-\d{2}-\d{2}$/', $date) !== 1)) {
            $this->components->error('--date must be YYYY-MM-DD.');

            return self::FAILURE;
        }

        $zone = 'Europe/Budapest';
        $day = is_string($date) ? $date : Carbon::now($zone)->subYear()->endOfYear()->toDateString();
        $at = Carbon::parse($day.' 23:59:59', $zone)->utc()->toDateTimeImmutable();
        $total = 0;

        foreach ($this->modesToSweep() as $mode) {
            foreach ($directory->all() as $tenant) {
                $booked = $tenants->runFor($tenant->id, fn (): int => $revaluation->revalue($day, $at), $mode);
                $total += $booked;

                if ($booked > 0) {
                    $this->components->info("{$this->inMode($tenant->slug, $mode)}: {$booked} revaluation(s) at {$day}.");
                }
            }
        }

        $this->components->info("{$total} revaluation(s) booked at {$day}.");

        return self::SUCCESS;
    }
}
