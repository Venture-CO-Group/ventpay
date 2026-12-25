<?php

declare(strict_types=1);

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Database\DatabaseManager;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\Date;
use Illuminate\Support\Facades\Log;

/**
 * A dead public document link has an end (M7.7 review, GDPR retention).
 *
 * A link that expired or was revoked opens nothing any more; its row only
 * keeps who asked for it and when. It goes `ventpay.retention.document_link_days`
 * after it died, whichever came first. On the owner connection: the
 * application role has no DELETE on the table. Per tenant, because row level
 * security binds the owner too. The `public_link_routes` index keeps a hash and
 * ids only and is append-only by policy; a pruned link's route resolves to
 * nothing, so its page is a 404.
 */
final class VentpayPruneDocumentLinksCommand extends Command
{
    /** @var string */
    protected $signature = 'ventpay:prune-document-links
        {--connection=pgsql_owner : The owner connection to run as}
        {--dry-run : Report what would be deleted and delete nothing}';

    /** @var string */
    protected $description = 'Delete public document links that expired or were revoked long enough ago';

    public function handle(DatabaseManager $database): int
    {
        /** @var string $connectionName */
        $connectionName = $this->option('connection');
        $owner = $database->connection($connectionName);
        $days = (int) Config::get('ventpay.retention.document_link_days', 30);
        $cutoff = Date::now()->subDays($days);
        $variable = (string) Config::get('ventpay.tenancy.session_variable');
        $total = 0;

        try {
            foreach ($owner->table('tenants')->orderBy('id')->pluck('id') as $tenantId) {
                $owner->statement('select set_config(?, ?, false)', [$variable, (string) $tenantId]);
                $dead = $owner->table('document_links')
                    ->where('tenant_id', (string) $tenantId)
                    ->where(fn ($query) => $query->where('expires_at', '<', $cutoff)->orWhere('revoked_at', '<', $cutoff));
                $total += $this->option('dry-run') ? $dead->count() : $dead->delete();
            }
        } finally {
            $owner->statement('select set_config(?, ?, false)', [$variable, '']);
        }

        $verb = $this->option('dry-run') ? 'would delete' : 'deleted';
        Log::info("ventpay:prune-document-links {$verb} {$total} link(s) dead for more than {$days} days");
        $this->components->info("{$total} link(s) {$verb} (dead for more than {$days} days).");

        return self::SUCCESS;
    }
}
