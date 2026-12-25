<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Modules\Customers\Application\ReindexCustomerSearch;
use App\Modules\Customers\Domain\Contracts\CustomerSearchIndex;
use App\Modules\Platform\Domain\Contracts\TenantDirectory;
use App\Modules\Platform\Domain\Tenancy\Mode;
use Illuminate\Console\Command;

/**
 * Rebuilds the Meilisearch customer index from Postgres (M7.1, ADR 0013).
 *
 * For the first fill after `SEARCH_DRIVER=meilisearch`, and for the day the
 * index was lost or restored from a backup: the index is derived data, and
 * this is how it is derived again. Idempotent, never empties an index first,
 * and runs on the application connection tenant by tenant and world by world —
 * row level security binds it like any other reader. Not scheduled: a
 * deployment that keeps up through the outbox does not need it.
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

        foreach ($directory->all() as $tenant) {
            if (is_string($only) && $only !== '' && $tenant->id !== $only) {
                continue;
            }

            foreach ($modes as $world) {
                $result = $reindex->handle($tenant->id, $world);

                $this->components->twoColumnDetail("{$tenant->slug} ({$world->value})", "{$result['indexed']} indexed, {$result['removed']} removed");
            }
        }

        return self::SUCCESS;
    }
}
