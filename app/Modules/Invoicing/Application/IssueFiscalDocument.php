<?php

declare(strict_types=1);

namespace App\Modules\Invoicing\Application;

use App\Modules\Invoicing\Domain\Contracts\FiscalIssuance;
use App\Modules\Invoicing\Domain\RetrySchedule;
use App\Modules\Platform\Domain\Contracts\TenantContext;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Asking the provider for a fiscal document, away from the request that
 * finalised the billing document (specifikáció 13.2).
 *
 * The queue is the mechanism that keeps the two lifecycles apart, and that is
 * the whole point of it being here rather than inline: the invoicer is a third
 * party, and a request that waited for it would make a provider outage into a
 * stall on revenue. Section 13 opens by forbidding exactly that.
 *
 * It carries two ids and nothing else. A job holding the document's amounts
 * would be a second copy of them, ageing in Redis while the row it came from
 * is the only thing allowed to be the record — and the amounts are frozen at
 * finalisation anyway, so re-reading them is both cheaper and truer.
 */
final class IssueFiscalDocument implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    /**
     * Its own queue. An invoice must not wait behind a monthly report, and a
     * payment notification must not wait behind an invoice — which is the same
     * argument the gateway events queue is made of, pointing the other way.
     */
    public const QUEUE = 'invoicing';

    public int $tries;

    public function __construct(
        public readonly string $tenantId,
        public readonly string $billingDocumentId,
    ) {
        $this->onQueue(self::QUEUE);

        // The same ceiling the document's own attempt counter uses. Two
        // different limits would mean the row says abandoned while the queue
        // is still trying, or the other way round.
        $this->tries = (int) Config::get('ventpay.invoicing.max_attempts', 8);
    }

    public function handle(FiscalIssuance $issuance, TenantContext $tenants): void
    {
        // A worker is not a request: nothing bound the tenant before this, and
        // row level security means an unbound job sees nothing at all. runFor
        // restores whatever was bound before, including when this throws —
        // otherwise the next job on the worker inherits this tenant.
        $tenants->runFor(
            $this->tenantId,
            fn () => $issuance->issueFor($this->billingDocumentId)
        );
    }

    /**
     * @return list<int>
     */
    public function backoff(): array
    {
        $schedule = new RetrySchedule;

        return array_map(
            fn (int $attempt): int => $schedule->secondsBefore($attempt),
            range(1, max($this->tries - 1, 1))
        );
    }

    /**
     * The end of the line for the queue — not for the document.
     *
     * The row is still there, still pending or abandoned, and still carries
     * the same idempotency key: the issuance can be resumed by hand without
     * risking a second invoice. What would otherwise be lost with the worker
     * process is why it stopped.
     */
    public function failed(Throwable $e): void
    {
        Log::error('A fiscal document could not be issued and the queue gave up.', [
            'tenant_id' => $this->tenantId,
            'billing_document_id' => $this->billingDocumentId,
            'reason' => $e->getMessage(),
        ]);
    }
}
