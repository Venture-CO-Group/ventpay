<?php

declare(strict_types=1);

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Database\DatabaseManager;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\Date;
use Illuminate\Support\Facades\Log;

/**
 * A hosted onboarding's `return_url` (Connect V5a) can name the merchant in
 * its path or query — personal data, kept only while the page can still use
 * it: the link's life plus the page nonce's. After that the column is
 * emptied; the session row itself stays (it is the issuance record the audit
 * points at). Both worlds; per tenant on the owner connection, because row
 * level security binds the owner too.
 */
final class VentpayPruneOnboardingReturnUrlsCommand extends Command
{
    /** @var string */
    protected $signature = 'ventpay:prune-onboarding-return-urls
        {--connection=pgsql_owner : The owner connection to run as}
        {--dry-run : Report what would be emptied and change nothing}';

    /** @var string */
    protected $description = 'Empty the return address of hosted onboarding sessions past their use';

    public function handle(DatabaseManager $database): int
    {
        /** @var string $connectionName */
        $connectionName = $this->option('connection');
        $owner = $database->connection($connectionName);
        $minutes = (int) Config::get('ventpay.connect.hosted_onboarding_token_minutes', 30)
            + (int) Config::get('ventpay.connect.hosted_onboarding_nonce_minutes', 60);
        $cutoff = Date::now()->subMinutes($minutes);
        $variable = (string) Config::get('ventpay.tenancy.session_variable');
        $total = 0;

        try {
            foreach ($owner->table('tenants')->orderBy('id')->pluck('id') as $tenantId) {
                $owner->statement('select set_config(?, ?, false)', [$variable, (string) $tenantId]);
                $old = $owner->table('merchant_onboarding_sessions')
                    ->where('tenant_id', (string) $tenantId)
                    ->whereNotNull('return_url')
                    ->where('created_at', '<', $cutoff);
                $total += $this->option('dry-run') ? $old->count() : $old->update(['return_url' => null]);
            }
        } finally {
            $owner->statement('select set_config(?, ?, false)', [$variable, '']);
        }

        $verb = $this->option('dry-run') ? 'would empty' : 'emptied';
        Log::info("ventpay:prune-onboarding-return-urls {$verb} {$total} return address(es) older than {$minutes} minutes");
        $this->components->info("{$total} return address(es) {$verb} (older than {$minutes} minutes).");

        return self::SUCCESS;
    }
}
