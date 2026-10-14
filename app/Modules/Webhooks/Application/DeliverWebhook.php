<?php

declare(strict_types=1);

namespace App\Modules\Webhooks\Application;

use App\Modules\Platform\Domain\Contracts\TenantContext;
use App\Modules\Platform\Domain\Tenancy\Mode;
use App\Modules\Webhooks\Domain\Contracts\WebhookSender;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;

/**
 * The first attempt, straight away (specifikáció 22).
 *
 * The scheduled sweep is what brings a failed delivery back, and a sweep runs
 * once a minute. The delivery latency budget is ten seconds at p95, which a
 * minute-granularity sweep cannot meet no matter how fast the HTTP call is —
 * so the first attempt is dispatched when the event is recorded, and the sweep
 * becomes what it should be: the net under the retries, and under anything the
 * dispatch itself lost.
 *
 * Its own queue, because a consumer's slow server must not sit in front of a
 * payment notification. `webhooks-out` is the name specifikáció 22 gives it.
 *
 * The job carries ids and re-reads the row. A job holding the payload would be
 * a second copy ageing in Redis while the row is the record — and a delivery
 * that was already dead-lettered, or already delivered by the sweep, must see
 * that rather than act on a snapshot from before.
 */
final class DeliverWebhook implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public const QUEUE = 'webhooks-out';

    /**
     * One. The retry ladder lives in the delivery row, where it survives a
     * worker restart and where somebody can read it; a queue-level retry would
     * be a second, invisible ladder with different timings.
     */
    public int $tries = 1;

    public function __construct(
        public readonly string $tenantId,
        // The world the deliveries belong to (ADR 0004).
        public readonly Mode $mode,
    ) {
        $this->onQueue(self::QUEUE);
    }

    public function handle(TenantContext $tenants, WebhookSender $sender): void
    {
        $tenants->runFor($this->tenantId, function () use ($sender): void {
            $sender->deliverDue();
        }, $this->mode);
    }
}
