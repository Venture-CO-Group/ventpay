<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Console\Commands\Concerns\ChoosesMode;
use App\Modules\Platform\Domain\Contracts\TenantContext;
use App\Modules\Webhooks\Domain\Contracts\WebhookDeadLetter;
use Illuminate\Console\Command;

/**
 * Put a dead-lettered delivery back in the queue (specifikáció 19.2).
 *
 * The specification says the admin interface offers this. The admin interface
 * is blocked on packages that do not exist yet (HUMAN-QUEUE #56), and a dead
 * letter with no way back is a customer's missing event with no way back —
 * so the capability lives here until there is a screen for it. The command and
 * the screen will call the same contract.
 */
final class VentpayResendWebhookCommand extends Command
{
    use ChoosesMode;

    protected $signature = 'ventpay:resend-webhook {tenant : The tenant id} {delivery : The delivery id} {--mode= : test or live (required once live payments are on)}';

    protected $description = 'Return a dead-lettered webhook delivery to the queue.';

    public function handle(TenantContext $context, WebhookDeadLetter $deadLetter): int
    {
        $mode = $this->chosenMode();

        $delivery = (string) $this->argument('delivery');

        $context->runFor((string) $this->argument('tenant'), function () use ($deadLetter, $delivery): void {
            $deadLetter->resend($delivery);
        }, $mode);

        $this->line("Delivery {$delivery} is queued again.");

        return self::SUCCESS;
    }
}
