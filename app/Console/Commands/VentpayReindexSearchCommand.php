<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Modules\Customers\Application\ReindexCustomerSearch;
use App\Modules\Customers\Domain\Contracts\CustomerSearchIndex;
use App\Modules\Customers\Domain\Search\SearchIndexUnavailable;
use App\Modules\Platform\Domain\Alerts\OperatorAlert;
use App\Modules\Platform\Domain\Contracts\OperatorAlerts;
use App\Modules\Platform\Domain\Contracts\TenantDirectory;
use App\Modules\Platform\Domain\Tenancy\Mode;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Log;

/**
 * Rebuilds the Meilisearch customer index from Postgres (M7.1, ADR 0013).
 *
 * For the first fill after `SEARCH_DRIVER=meilisearch`, and for the day the
 * index was lost or restored from a backup: the index is derived data, and
 * this is how it is derived again. Idempotent, never empties an index first,
 * and runs on the application connection tenant by tenant and world by world —
 * row level security binds it like any other reader. Scheduled daily
 * (03:40, routes/console.php) and only with the Meilisearch driver; a reindex that
 * fails logs, alarms and exits non-zero.
 */
final class VentpayReindexSearchCommand extends Command
{
    /** @var string */
    protected $signature = 'ventpay:reindex-search
        {--tenant= : Only this tenant id}
        {--mode= : Only this world (test or live)}';

    /** @var string */
    protected $description = 'Rebuild the Meilisearch customer index from Postgres (idempotent)';

    public function handle(CustomerSearchIndex $index, TenantDirectory $directory, ReindexCustomerSearch $reindex): int
    {
        if (! $index->enabled()) {
            $this->components->info('Meilisearch is not configured (SEARCH_DRIVER, MEILISEARCH_HOST, MEILISEARCH_KEY); the Postgres search is in use and there is nothing to index.');

            return self::SUCCESS;
        }

        $only = $this->option('tenant');
        $mode = $this->option('mode');
        $modes = $mode === null ? Mode::cases() : array_filter(Mode::cases(), fn (Mode $m): bool => $m->value === $mode);

        if ($modes === []) {
            $this->components->error('--mode is test or live.');

            return self::INVALID;
        }

        $failed = false;

        foreach ($directory->all() as $tenant) {
            if (is_string($only) && $only !== '' && $tenant->id !== $only) {
                continue;
            }

            foreach ($modes as $world) {
                try {
                    $result = $reindex->handle($tenant->id, $world);
                } catch (SearchIndexUnavailable $e) {
                    // Ids and the class, never a document or a task's error text. The other
                    // tenants and worlds are still done; the exit code carries the failure.
                    Log::error('The search reindex failed; nothing was swept for this tenant and world.', [
                        'tenant_id' => $tenant->id,
                        'mode' => $world->value,
                        'exception' => $e::class,
                    ]);
                    app(OperatorAlerts::class)->raise(new OperatorAlert(OperatorAlert::OUTBOX_ALARM, 'search.reindex_failed', null, $tenant->id, $world->value));
                    $this->components->error("{$tenant->slug} ({$world->value}): the reindex failed.");
                    $failed = true;

                    continue;
                }

                $this->components->twoColumnDetail("{$tenant->slug} ({$world->value})", "{$result['indexed']} indexed, {$result['removed']} removed");
            }
        }

        return $failed ? self::FAILURE : self::SUCCESS;
    }
}
