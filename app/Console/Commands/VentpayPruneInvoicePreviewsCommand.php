<?php

declare(strict_types=1);

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Database\DatabaseManager;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\Date;
use Illuminate\Support\Facades\Log;

/**
 * The Null invoicer's previews have an end (deploy-test-mode, security review).
 *
 * A preview carries no name or address, but its reference, amounts and dates
 * lead back to a customer through `fiscal_documents` — pseudonymous data. It is
 * a test-mode check, not an accounting record, so it goes after
 * `ventpay.retention.invoice_preview_days`. On the owner connection: the
 * application role may only select and insert (append-only grant). Per tenant,
 * because row level security binds the owner too.
 */
final class VentpayPruneInvoicePreviewsCommand extends Command
{
    /** @var string */
    protected $signature = 'ventpay:prune-invoice-previews
        {--connection=pgsql_owner : The owner connection to run as}
        {--dry-run : Report what would be deleted and delete nothing}';

    /** @var string */
    protected $description = 'Delete Null-invoicer previews past their retention window';

    public function handle(DatabaseManager $database): int
    {
        /** @var string $connectionName */
        $connectionName = $this->option('connection');
        $owner = $database->connection($connectionName);
        $days = (int) Config::get('ventpay.retention.invoice_preview_days', 90);
        $cutoff = Date::now()->subDays($days);
        $variable = (string) Config::get('ventpay.tenancy.session_variable');
        $total = 0;

        try {
            foreach ($owner->table('tenants')->orderBy('id')->pluck('id') as $tenantId) {
                $owner->statement('select set_config(?, ?, false)', [$variable, (string) $tenantId]);
                $old = $owner->table('invoice_previews')->where('tenant_id', (string) $tenantId)->where('created_at', '<', $cutoff);
                $total += $this->option('dry-run') ? $old->count() : $old->delete();
            }
        } finally {
            $owner->statement('select set_config(?, ?, false)', [$variable, '']);
        }

        $verb = $this->option('dry-run') ? 'would delete' : 'deleted';
        Log::info("ventpay:prune-invoice-previews {$verb} {$total} preview(s) older than {$days} days");
        $this->components->info("{$total} preview(s) {$verb} (older than {$days} days).");

        return self::SUCCESS;
    }
}
