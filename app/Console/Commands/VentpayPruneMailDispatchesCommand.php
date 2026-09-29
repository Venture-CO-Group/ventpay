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

/**
 * Ends `mail_dispatches` rows past `ventpay.retention.mail_dispatches_days`
 * (M6 ventMail activation review).
 *
 * The row holds what none of this command's siblings do: the recipient
 * address and the template's own variables, in full, because that is what
 * `SendVentMailMessage` needs to rebuild the request on a retry. A finished
 * send has no more reason to keep either once the retention window says so
 * — `sent`/`failed` only, the same restraint `ventpay:prune-gateway-events`
 * uses: a `pending` row is a question nobody has answered yet, and deleting
 * it would destroy the one lead a stuck send has.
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

    /** @var string */
    protected $signature = 'ventpay:prune-mail-dispatches
        {--connection=pgsql_owner : The owner connection to run as}
        {--dry-run : Report what would be deleted and delete nothing}';

    /** @var string */
    protected $description = 'Delete sent or failed mail_dispatches rows past their retention window.';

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
        $variable = (string) Config::get('ventpay.tenancy.session_variable');
        $dryRun = (bool) $this->option('dry-run');

        $total = 0;

        try {
            foreach ($owner->table('tenants')->orderBy('id')->pluck('id') as $tenantId) {
                $tenantId = (string) $tenantId;

                $owner->statement('select set_config(?, ?, false)', [$variable, $tenantId]);

                $total += $dryRun
                    ? $this->count($owner, $tenantId, $cutoff)
                    : $this->prune($owner, $connectionName, $tenantId, $cutoff, $days);
            }
        } finally {
            // Whatever happened: a reused owner connection must not run its
            // next job inside the last tenant.
            $owner->statement('select set_config(?, ?, false)', [$variable, '']);
        }

        $verb = $dryRun ? 'would be deleted' : 'deleted';
        $this->components->info("{$total} mail dispatch row(s) older than {$days} days {$verb}.");

        return self::SUCCESS;
    }

    private function count(ConnectionInterface $owner, string $tenantId, Carbon $cutoff): int
    {
        return (int) $owner->table('mail_dispatches')
            ->where('tenant_id', $tenantId)
            ->whereIn('status', ['sent', 'failed'])
            ->where('updated_at', '<', $cutoff)
            ->count();
    }

    private function prune(
        ConnectionInterface $owner,
        string $connectionName,
        string $tenantId,
        Carbon $cutoff,
        int $days,
    ): int {
        $ids = $owner->table('mail_dispatches')
            ->where('tenant_id', $tenantId)
            ->whereIn('status', ['sent', 'failed'])
            ->where('updated_at', '<', $cutoff)
            ->pluck('id')
            ->all();

        if ($ids === []) {
            return 0;
        }

        $removed = 0;

        // In batches, and one transaction per batch — a long backlog through
        // one IN-list is one transaction holding locks for as long as it
        // takes, and the work is resumable either way: the next run picks up
        // whatever this one did not reach.
        foreach (array_chunk($ids, self::BATCH) as $batch) {
            $owner->transaction(function () use ($owner, $connectionName, $tenantId, $batch, $days, $cutoff, &$removed): void {
                $count = $owner->table('mail_dispatches')
                    ->where('tenant_id', $tenantId)
                    ->whereIn('id', $batch)
                    ->delete();

                $this->maintenance->record(
                    connection: $connectionName,
                    command: 'ventpay:prune-mail-dispatches',
                    target: 'mail_dispatches',
                    affected: $count,
                    actor: $this->actors->actor(),
                    options: ['tenant_id' => $tenantId, 'retention_days' => $days],
                    cutoff: $cutoff,
                );

                $removed += $count;
            });
        }

        return $removed;
    }
}
