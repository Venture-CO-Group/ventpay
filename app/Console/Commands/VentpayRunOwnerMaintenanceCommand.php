<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Modules\Platform\Domain\Alerts\OperatorAlert;
use App\Modules\Platform\Domain\Contracts\OperatorAlerts;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Date;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * The routine maintenance that needs the schema owner, in one run
 * (HUMAN-QUEUE #174).
 *
 * The owner's password (`owner.env`) reaches only the `ops` container, never
 * the scheduler, so none of these can be in `routes/console.php` — a scheduled
 * owner command fails with a connection error every time. The host's cron runs
 * this instead (`deploy/owner-maintenance.sh`, daily), inside `ops`.
 *
 * Every step is isolated: a failure is logged and alarmed (class name only —
 * a message may carry anything) and the next step still runs. The exit code
 * is non-zero when any step failed, so the cron's own mail says so too.
 * `ventpay:prune-fiscal` and `ventpay:prune-merchant-fiscal` are NOT here:
 * their eight- and ten-year horizons are run by hand (#174 (a)).
 */
final class VentpayRunOwnerMaintenanceCommand extends Command
{
    /** Every run. Idempotent, each with its own retention window. */
    public const DAILY = [
        'ventpay:prune-kernel',
        'ventpay:prune-gateway-events',
        'ventpay:prune-failed-jobs',
        'ventpay:prune-mail-dispatches',
        'ventpay:prune-onboarding-return-urls',
        'ventpay:prune-invoice-previews',
        'ventpay:prune-document-links',
    ];

    /** Folding token movements keeps its monthly rhythm: the 3rd of the month. */
    private const COMPACT_TOKENS_DAY = 3;

    /** @var string */
    protected $signature = 'ventpay:run-owner-maintenance
        {--dry-run : Pass --dry-run to every step: report, change nothing}';

    /** @var string */
    protected $description = 'Run the routine owner-connection prunes in sequence, each step isolated (run from ops)';

    public function handle(OperatorAlerts $alerts): int
    {
        $steps = self::DAILY;

        if ((int) Date::now()->day === self::COMPACT_TOKENS_DAY) {
            $steps[] = 'ventpay:compact-tokens';
        }

        $arguments = $this->option('dry-run') ? ['--dry-run' => true] : [];
        $failed = 0;

        foreach ($steps as $step) {
            $this->components->info("Running {$step}");

            try {
                $code = $this->call($step, $arguments);
                $class = null;
            } catch (Throwable $e) {
                $code = self::FAILURE;
                $class = $e::class;
            }

            if ($code === self::SUCCESS) {
                continue;
            }

            $failed++;
            Log::error('An owner maintenance step failed.', ['step' => $step, 'exit_code' => $code, 'exception' => $class]);
            $alerts->raise(new OperatorAlert(OperatorAlert::SCHEDULED_TASK_FAILED, $step, $class ?? 'exit_code_'.$code));
            $this->components->error("{$step} failed".($class === null ? " (exit {$code})" : " ({$class})"));
        }

        $this->components->info(count($steps) - $failed.' of '.count($steps).' step(s) succeeded.');

        return $failed === 0 ? self::SUCCESS : self::FAILURE;
    }
}
