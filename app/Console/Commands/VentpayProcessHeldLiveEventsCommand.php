<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Modules\Webhooks\Application\ProcessGatewayEvent;
use App\Modules\Webhooks\Domain\Contracts\GatewayEvents;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Config;

/**
 * The live events held while live payments were off, queued once they are on
 * again (owner decision 2026-10-15, HUMAN-QUEUE #136 (b)).
 *
 * With the switch off a live-signed event is stored and answered, not refused —
 * refusing it lost a refund or a dispute after the provider's three days of
 * retries — and nothing acts on it. This runs on the schedule and does nothing
 * until the switch is on; then it queues them oldest first, and the processor
 * asks the provider for each object's state now, as any replay does.
 */
final class VentpayProcessHeldLiveEventsCommand extends Command
{
    /** @var string */
    protected $signature = 'ventpay:process-held-live-events';

    /** @var string */
    protected $description = 'Queue the live gateway events held while live payments were off (only once they are on; Connect events also wait for CONNECT_LIVE).';

    public function handle(GatewayEvents $events): int
    {
        if (Config::get('ventpay.live.payments') !== true) {
            $this->components->info('Live payments are off; held live events stay held.');

            return self::SUCCESS;
        }

        $ids = $events->heldLive();

        foreach ($ids as $id) {
            ProcessGatewayEvent::dispatch($id);
        }

        $this->components->info(count($ids).' held live gateway event(s) queued.');

        return self::SUCCESS;
    }
}
