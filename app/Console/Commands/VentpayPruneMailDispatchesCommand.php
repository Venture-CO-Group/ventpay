<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Modules\Platform\Domain\Contracts\CurrentActor;
use App\Modules\Platform\Domain\Contracts\MaintenanceLog;
use Illuminate\Console\Command;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Database\DatabaseManager;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\Date;
use Illuminate\Support\Facades\Log;

/**
 * Ends `mail_dispatches` rows past `ventpay.retention.mail_dispatches_days`
 * (M6 ventMail activation review).
 *
 * The row holds what none of this command's siblings do: the recipient
 * address and the template's own variables, in full, because that is what
 * `SendVentMailMessage` needs to rebuild the request on a retry. A finished
 * send has no more reason to keep either once the retention window says so
 * — `sent`/`failed` at the ordinary window, the same restraint
 * `ventpay:prune-gateway-events` uses for its own finished rows.
 *
 * A `pending` row is different: ordinarily a question nobody has answered
 * yet, and deleting it on the same schedule would destroy the one lead a
 * stuck send has. But "ordinarily" has an end too — a row stuck `pending`
 * past twice the retention window is not mid-flight, it is abandoned (a
 * dead-lettered job, a row the queue never picked up at all), and by then it
 * has sat on a customer's address for twice as long as a finished row ever
 * does. Those are alarmed loudly (`Log::error`, ids only) and removed here as
 * well, rather than left to accumulate for ever with no second net under
 * them.
 *
 * On the owner connection, per tenant, the same reasoning as
 * `ventpay:prune-fiscal`: the table is RLS-forced (`TenantPolicy::apply`
 * grants the application role no DELETE at all), and a production owner
 * without BYPASSRLS reaches nothing through a blanket delete with no tenant
 * bound. The explicit `tenant_id` filter on top of the session variable is
 * the same belt-and-suspenders that command wears — a development or CI
 * owner that happens to be a superuser bypasses row level security outright,
 * and the filter is what keeps its first pass from reaching every tenant at
 * once.
 */
final class VentpayPruneMailDispatchesCommand extends Command
{
    private const BATCH = 500;

    /**
     * How much longer than the ordinary window a `pending` row is left
     * alone before it counts as stuck rather than mid-flight.
     */
    private const STUCK_MULTIPLIER = 2;

    /** @var string */
    protected $signature = 'ventpay:prune-mail-dispatches
        {--connection=pgsql_owner : The owner connection to run as}
        {--dry-run : Report what would be deleted and delete nothing}';

    /** @var string */
    protected $description = 'Delete finished mail_dispatches rows past their retention window, and stuck pending ones past twice it.';

    public function __construct(
        private readonly CurrentActor $actors,
        private readonly MaintenanceLog $maintenance,
    ) {
        parent::__construct();
    }

    public function handle(DatabaseManager $database): int
    {
        /** @var string $connectionName */
        $connectionName = $this->option('connection');
        $owner = $database->connection($connectionName);

        $days = (int) Config::get('ventpay.retention.mail_dispatches_days');
        $cutoff = Date::now()->subDays($days);
        $stuckDays = $days * self::STUCK_MULTIPLIER;
        $stuckCutoff = Date::now()->subDays($stuckDays);
        $variable = (string) Config::get('ventpay.tenancy.session_variable');
        $dryRun = (bool) $this->option('dry-run');

        $total = 0;
        $stuckTotal = 0;

        try {
            foreach ($owner->table('tenants')->orderBy('id')->pluck('id') as $tenantId) {
                $tenantId = (string) $tenantId;

                $owner->statement('select set_config(?, ?, false)', [$variable, $tenantId]);

                if ($dryRun) {
                    $total += $this->count($owner, $tenantId, ['sent', 'failed', 'suppressed'], $cutoff);
                    $stuckTotal += $this->count($owner, $tenantId, ['pending'], $stuckCutoff);

                    continue;
                }

                $total += $this->prune($owner, $connectionName, $tenantId, ['sent', 'failed', 'suppressed'], $cutoff, $days, stuck: false);
                $stuckTotal += $this->prune($owner, $connectionName, $tenantId, ['pending'], $stuckCutoff, $stuckDays, stuck: true);
            }
        } finally {
            // Whatever happened: a reused owner connection must not run its
            // next job inside the last tenant.
            $owner->statement('select set_config(?, ?, false)', [$variable, '']);
        }

        $verb = $dryRun ? 'would be deleted' : 'deleted';
        $this->components->info("{$total} mail dispatch row(s) older than {$days} days {$verb}.");

        if ($stuckTotal > 0) {
            $this->components->warn("{$stuckTotal} mail dispatch row(s) were stuck pending past {$stuckDays} days and {$verb}.");
        }

        return self::SUCCESS;
    }

    /**
     * @param  list<string>  $statuses
     */
    private function count(ConnectionInterface $owner, string $tenantId, array $statuses, Carbon $cutoff): int
    {
        return (int) $owner->table('mail_dispatches')
            ->where('tenant_id', $tenantId)
            ->whereIn('status', $statuses)
            ->where('updated_at', '<', $cutoff)
            ->count();
    }

    /**
     * @param  list<string>  $statuses
     */
    private function prune(
        ConnectionInterface $owner,
        string $connectionName,
        string $tenantId,
        array $statuses,
        Carbon $cutoff,
        int $windowDays,
        bool $stuck,
    ): int {
        $ids = $owner->table('mail_dispatches')
            ->where('tenant_id', $tenantId)
            ->whereIn('status', $statuses)
            ->where('updated_at', '<', $cutoff)
            ->pluck('id')
            ->all();

        if ($ids === []) {
            return 0;
        }

        if ($stuck) {
            // One line per row, ids only — the alarm a `pending` row that
            // never moved otherwise never raises, because nothing else in
            // the system is watching for "the queue quietly never got to
            // this one".
            foreach ($ids as $id) {
                Log::error('A mail dispatch has been stuck pending past the alarm ceiling; deleting it.', [
                    'mail_dispatch_id' => $id,
                    'tenant_id' => $tenantId,
                ]);
            }
        }

        $target = $stuck ? 'mail_dispatches_stuck' : 'mail_dispatches';
        $removed = 0;

        // In batches, and one transaction per batch — a long backlog through
        // one IN-list is one transaction holding locks for as long as it
        // takes, and the work is resumable either way: the next run picks up
        // whatever this one did not reach.
        foreach (array_chunk($ids, self::BATCH) as $batch) {
            $owner->transaction(function () use ($owner, $connectionName, $tenantId, $batch, $windowDays, $cutoff, $target, $stuck, &$removed): void {
                $count = $owner->table('mail_dispatches')
                    ->where('tenant_id', $tenantId)
                    ->whereIn('id', $batch)
                    ->delete();

                $this->maintenance->record(
                    connection: $connectionName,
                    command: 'ventpay:prune-mail-dispatches',
                    target: $target,
                    affected: $count,
                    actor: $this->actors->actor(),
                    options: ['tenant_id' => $tenantId, 'retention_days' => $windowDays, 'stuck' => $stuck],
                    cutoff: $cutoff,
                );

                $removed += $count;
            });
        }

        return $removed;
    }
}
