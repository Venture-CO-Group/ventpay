<?php

declare(strict_types=1);

namespace App\Modules\Invoicing\Application;

use App\Modules\Invoicing\Domain\Contracts\FiscalIssuance;
use App\Modules\Invoicing\Domain\RetrySchedule;
use App\Modules\Platform\Domain\Contracts\TenantContext;
use App\Modules\Platform\Domain\Tenancy\Mode;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Asking the provider for a fiscal CORRECTION, away from the operation that
 * issued the credit note (HUMAN-QUEUE #62, specifikáció 13.3).
 *
 * The twin of IssueFiscalDocument, and deliberately a separate job rather than
 * a flag on it: the two have different unique keys — one per document, one per
 * CREDIT NOTE — and a document can be credited many times while it is invoiced
 * once. One job class with a nullable id would have had to get that right at
 * every call site instead of in its own name.
 *
 * Everything else is the same and for the same reasons: its own queue so an
 * invoice does not wait behind a report, two ids and nothing else so the row
 * stays the only record, and the queue between the credit note and the
 * provider so a third party's outage cannot stall the operation that issued
 * it.
 */
final class CorrectFiscalDocument implements ShouldBeUnique, ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    /**
     * Its own queue. An invoice must not wait behind a monthly report, and a
     * payment notification must not wait behind an invoice — which is the same
     * argument the gateway events queue is made of, pointing the other way.
     */
    public const QUEUE = 'invoicing';

    public int $tries;

    /**
     * How long the "one job per document" lock lives.
     *
     * Without it Laravel takes a lock with no expiry, which only the job's own
     * completion or failure releases — so a worker killed by the supervisor
     * leaves the document locked, and every later dispatch for it is dropped
     * in silence. The same window the database lease uses, for the same
     * reason: one attempt in flight, and an attempt that stops being in flight
     * has to stop holding things.
     */
    public int $uniqueFor;

    public function __construct(
        public readonly string $tenantId,
        public readonly string $creditId,
        // The world the work belongs to (ADR 0004): a job without one does
        // not start, rather than guessing.
        public readonly Mode $mode,
    ) {
        $this->onQueue(self::QUEUE);

        // The same ceiling the document's own attempt counter uses. Two
        // different limits would mean the row says abandoned while the queue
        // is still trying, or the other way round.
        $this->tries = (int) Config::get('ventpay.invoicing.max_attempts', 8);
        $this->uniqueFor = (int) Config::get('ventpay.invoicing.claim_lease_seconds', 50);
    }

    /**
     * One job per document, for the length of the lock.
     *
     * The tenant is part of it because two tenants' documents can share an
     * id, and the two are unrelated work. Without this, a duplicated
     * finalisation event and a hand-started retry can both be in flight — and
     * while the issuance itself now claims its attempt in the database, that
     * claim costs a provider round trip the second job has no reason to make.
     *
     * "For the length of the lock" is meant literally, and the length is
     * shorter than the first backoff on purpose: a lock that outlived a killed
     * worker would drop every later dispatch for this document in silence,
     * which is worse than the duplicate it prevents. So a duplicate job in the
     * retry window is expected rather than impossible — it meets the database
     * lease, stands down, and comes back.
     */
    public function uniqueId(): string
    {
        return $this->tenantId.':credit:'.$this->creditId;
    }

    public function handle(FiscalIssuance $issuance, TenantContext $tenants): void
    {
        // A worker is not a request: nothing bound the tenant before this, and
        // row level security means an unbound job sees nothing at all. runFor
        // restores whatever was bound before, including when this throws —
        // otherwise the next job on the worker inherits this tenant.
        $tenants->runFor(
            $this->tenantId,
            fn () => $issuance->correctFor($this->creditId), $this->mode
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
     * the same idempotency key: the correction can be resumed by hand without
     * risking a second one. What would otherwise be lost with the worker
     * process is why it stopped.
     *
     * AND THE LEDGER ENTRY STANDS WITHOUT IT. The credit note has already
     * moved the books; what fails here is the paper. That is the shape
     * HUMAN-QUEUE #62 names — a VAT return item with no supporting document —
     * and it is why this log line matters more than most.
     */
    public function failed(Throwable $e): void
    {
        Log::error('A fiscal correction could not be issued and the queue gave up.', [
            'tenant_id' => $this->tenantId,
            'billing_document_credit_id' => $this->creditId,
            // The class and nothing else. A QueryException's message is the
            // whole statement with its bindings, and this line goes to a log
            // that is not the place for a buyer's name.
            'exception' => $e::class,
        ]);
    }
}
