<?php

declare(strict_types=1);

namespace App\Modules\Invoicing\Application;

use App\Modules\Invoicing\Domain\Contracts\MerchantFiscalIssuance;
use App\Modules\Invoicing\Domain\RetrySchedule;
use App\Modules\Platform\Domain\Contracts\TenantContext;
use App\Modules\Platform\Domain\Tenancy\Mode;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * One merchant document's turn on the `invoicing` queue (Connect V7b): the
 * request that finished a payment never waits for a third party.
 *
 * `$subject` says what `$id` names: a succeeded `payment` or a `refund` (the
 * document is opened, idempotently, then issued), or a `document` already
 * opened (a retry, a requeue, an archive that did not take).
 */
final class IssueMerchantFiscalDocuments implements ShouldBeUnique, ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable;

    public const QUEUE = 'invoicing';

    public int $tries;

    public int $uniqueFor;

    public function __construct(
        public readonly string $tenantId,
        public readonly Mode $mode,
        public readonly string $subject,
        public readonly string $id,
    ) {
        $this->onQueue(self::QUEUE);
        $this->tries = (int) Config::get('ventpay.invoicing.max_attempts', 8);
        $this->uniqueFor = (int) Config::get('ventpay.invoicing.claim_lease_seconds', 50);
    }

    /**
     * Put every document that is due on the queue (after a requeue, and by the sweeper).
     *
     * @param  list<string>  $ids
     */
    public static function forDocuments(TenantContext $tenants, array $ids): void
    {
        foreach ($ids as $id) {
            self::dispatch($tenants->id(), $tenants->mode(), 'document', $id);
        }
    }

    public function uniqueId(): string
    {
        return $this->tenantId.':'.$this->mode->value.':'.$this->subject.':'.$this->id;
    }

    public function handle(MerchantFiscalIssuance $issuance, TenantContext $tenants): void
    {
        $tenants->runFor($this->tenantId, function () use ($issuance): void {
            $documentId = match ($this->subject) {
                'payment' => $issuance->openForPayment($this->id),
                'refund' => $issuance->openForRefund($this->id),
                default => $this->id,
            };

            if ($documentId !== null) {
                $issuance->issue($documentId);
            }
        }, $this->mode);
    }

    /** @return list<int> */
    public function backoff(): array
    {
        $schedule = new RetrySchedule;

        return array_map(fn (int $attempt): int => $schedule->secondsBefore($attempt), range(1, max($this->tries - 1, 1)));
    }

    public function failed(Throwable $e): void
    {
        Log::error('A merchant fiscal document could not be issued and the queue gave up.', [
            'tenant_id' => $this->tenantId,
            'subject' => $this->subject,
            'id' => $this->id,
            'exception' => $e::class,
        ]);
    }
}
