<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Console\Commands\Concerns\ChoosesMode;
use App\Modules\Platform\Domain\Contracts\TenantContext;
use App\Modules\Platform\Domain\Contracts\TenantDirectory;
use App\Modules\Webhooks\Domain\Contracts\WebhookSender;
use Illuminate\Console\Command;
use Throwable;

/**
 * Attempt every webhook delivery that is due (specifikáció 19.2).
 *
 * A sweep rather than a job per delivery, for the same reason the outbox has a
 * relay: a delivery that fails has to come back, and the thing that brings it
 * back cannot be the job that already died. The row is the queue; this drains
 * it.
 */
final class VentpayDeliverWebhooksCommand extends Command
{
    use ChoosesMode;

    protected $signature = 'ventpay:deliver-webhooks {--tenant= : Only this tenant} {--mode= : test or live (default: both worlds)}';

    protected $description = 'Attempt the outbound webhook deliveries that are due.';

    public function handle(TenantDirectory $tenants, TenantContext $context, WebhookSender $sender): int
    {
        $only = $this->option('tenant');
        $failed = 0;

        foreach ($tenants->all() as $tenant) {
            foreach ($this->modesToDrain() as $mode) {
                if (is_string($only) && $only !== '' && $tenant->id !== $only) {
                    continue;
                }

                try {
                    $delivered = $context->runFor($tenant->id, fn (): int => $sender->deliverDue(), $mode);

                    if ($delivered > 0) {
                        $this->line($this->inMode($tenant->slug, $mode).': '.$delivered.' webhook(s) delivered.');
                    }
                } catch (Throwable $e) {
                    // One tenant's trouble is not every tenant's. Without this the
                    // first endpoint with a broken certificate stops the sweep for
                    // everybody behind it, every minute, in silence.
                    $failed++;

                    $this->error($this->inMode($tenant->slug, $mode).': webhook delivery failed ('.$e::class.').');
                }
            }
        }

        return $failed === 0 ? self::SUCCESS : self::FAILURE;
    }
}
