<?php

declare(strict_types=1);

namespace App\Modules\Customers\Application;

use App\Modules\Customers\Domain\Contracts\CustomerSearchIndex;
use App\Modules\Platform\Domain\Alerts\OperatorAlert;
use App\Modules\Platform\Domain\Contracts\OperatorAlerts;
use App\Modules\Platform\Domain\Contracts\TenantContext;
use App\Modules\Platform\Domain\Tenancy\Mode;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Brings ONE customer's search document in line with Postgres (M7.1).
 *
 * Driven by an outbox event, but it does not read the event: it reads the
 * customer as it is now. So a repeat, a late or an out-of-order delivery
 * converges on the same document, and "the customer was forgotten" and "the
 * customer was renamed" are the same code path. A customer that is gone or
 * forgotten is removed from the index.
 *
 * The job carries ids only (`QueuedJobConstructorsAreScalarTest`); it binds
 * the tenant and the world itself, because a worker has none.
 *
 * Its own `search` queue — never `payments` and never behind a money job: a
 * slow index must not delay a settlement, and a settlement burst must not
 * leave a forgotten customer in the index.
 */
final class SyncCustomerSearchDocument implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable;

    public const QUEUE = 'search';

    public int $tries = 6;

    public function __construct(
        public readonly string $tenantId,
        public readonly Mode $mode,
        public readonly string $customerId,
    ) {
        $this->onQueue(self::QUEUE);
    }

    /**
     * @return list<int>
     */
    public function backoff(): array
    {
        return [10, 60, 300, 900, 3600];
    }

    public function handle(CustomerSearchIndex $index, CustomerSearchDocuments $documents, TenantContext $tenants): void
    {
        // Switched off since this was queued: nothing to do, nothing to retry.
        if (! $index->enabled()) {
            return;
        }

        $tenants->runFor($this->tenantId, function () use ($index, $documents): void {
            $document = $documents->for($this->customerId);

            $document === null
                ? $index->remove($this->tenantId, $this->mode, $this->customerId)
                : $index->put($this->tenantId, $this->mode, [$document]);
        }, $this->mode);
    }

    public function failed(Throwable $e): void
    {
        // Ids and the class, never a name or an address.
        Log::error('A customer could not be synced to the search index.', [
            'tenant_id' => $this->tenantId,
            'customer_id' => $this->customerId,
            'exception' => $e::class,
        ]);

        // Out of attempts: a forgotten customer may still be in the index (GDPR),
        // and a person has to look. Identifiers only; the alert never throws.
        app(OperatorAlerts::class)->raise(new OperatorAlert(
            OperatorAlert::OUTBOX_ALARM,
            'search.sync_failed',
            $this->customerId,
            $this->tenantId,
            $this->mode->value,
        ));
    }
}
