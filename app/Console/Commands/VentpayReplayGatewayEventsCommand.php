<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Modules\Webhooks\Application\ProcessGatewayEvent;
use App\Modules\Webhooks\Domain\Contracts\GatewayEvents;
use Illuminate\Console\Command;

/**
 * The dead letter, replayed (specifikáció 12.5).
 *
 * The point of storing the provider's raw body is that nothing is lost when we
 * fail to understand it. This is where that pays: fix whatever broke, run
 * this, and every event that fell out gets asked again.
 *
 * A replay is not a rewrite. The processor queries the provider for the
 * object's state *now*, so what lands is the current truth — not whatever the
 * event described when it was sent, however long ago that was.
 */
final class VentpayReplayGatewayEventsCommand extends Command
{
    protected $signature = 'ventpay:replay-gateway-events
        {--event= : One stored event id, instead of every dead letter}';

    protected $description = 'Re-queues gateway events that ended in the dead letter.';

    public function handle(GatewayEvents $events): int
    {
        $id = $this->option('event');
        $reopened = $events->reopen(is_string($id) && $id !== '' ? $id : null);

        if ($reopened === []) {
            $this->info('No gateway event is waiting in the dead letter.');

            return self::SUCCESS;
        }

        foreach ($reopened as $eventId) {
            ProcessGatewayEvent::dispatch($eventId);
        }

        $this->info(count($reopened).' gateway event(s) re-queued.');

        return self::SUCCESS;
    }
}
