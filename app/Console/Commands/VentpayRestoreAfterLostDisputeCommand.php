<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Console\Commands\Concerns\ChoosesMode;
use App\Modules\Dunning\Domain\Contracts\DisputeHolds;
use App\Modules\Platform\Domain\Contracts\TenantContext;
use App\Modules\Platform\Domain\Contracts\TenantDirectory;
use Illuminate\Console\Command;
use InvalidArgumentException;
use RuntimeException;

/**
 * Back to active, after a lost dispute — a person's act, with a reason
 * (HUMAN-QUEUE #105 (b), owner decision 2026-10-15: never automatic). For when
 * the customer settled the disputed amount some other way. The admin screen's
 * button is a UI v2 packet; this is the same act from the console.
 */
final class VentpayRestoreAfterLostDisputeCommand extends Command
{
    use ChoosesMode;

    /** @var string */
    protected $signature = 'ventpay:restore-after-lost-dispute
        {tenant : The tenant slug}
        {subscription : The subscription id}
        {--reason= : Why (required; stored by reference, never in the audit)}
        {--mode= : test or live (required once live payments are on)}';

    /** @var string */
    protected $description = 'Restore a subscription a lost dispute made unpaid (owner/finance, with a reason)';

    public function handle(TenantDirectory $directory, TenantContext $tenants, DisputeHolds $holds): int
    {
        $mode = $this->chosenMode();
        $slug = (string) $this->argument('tenant');
        $tenant = collect($directory->all())->first(fn ($candidate): bool => $candidate->slug === $slug);
        $reason = trim((string) $this->option('reason'));

        if ($tenant === null) {
            $this->components->error("No tenant '{$slug}'.");

            return self::FAILURE;
        }

        if ($reason === '') {
            $this->components->error('A reason is required (--reason).');

            return self::FAILURE;
        }

        $subscriptionId = (string) $this->argument('subscription');

        try {
            $tenants->runFor($tenant->id, fn () => $holds->restore($subscriptionId, $reason), $mode);
        } catch (InvalidArgumentException|RuntimeException $e) {
            // No hold to end, an empty reason, a subscription that cannot go
            // back to active (cancelled meanwhile), or not allowed — said, not
            // thrown at whoever typed the command.
            $this->components->error($e->getMessage());

            return self::FAILURE;
        }

        $this->components->info("{$this->inMode($slug, $mode)}: subscription {$subscriptionId} restored after a lost dispute.");

        return self::SUCCESS;
    }
}
