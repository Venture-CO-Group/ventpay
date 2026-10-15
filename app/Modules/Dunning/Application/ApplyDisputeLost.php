<?php

declare(strict_types=1);

namespace App\Modules\Dunning\Application;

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
 * The retryable half of a lost dispute's subscription consequence, away from
 * the outbox relay (HUMAN-QUEUE #96 b, PR #102 review, round 3).
 *
 * `DunningServiceProvider::onDisputeLost()` calls `MoveSubscriptionForLostDispute`
 * once, synchronously, as every other outbox listener does. When THAT throws
 * a retryable exception — an expired-but-unswept trial's `ForbiddenTransition`,
 * or a genuine `ConcurrentStateChange` — the listener dispatches this job
 * instead of letting the exception escape: the relay dispatches every
 * listener for one event in a single call, and Laravel stops at the first
 * one that throws, so a retryable case here used to hold back the SAME
 * event's OTHER listeners behind this module's own problem — the ledger (who
 * boots before this module and so was safe only by accident of registration
 * order), Entitlements' cache invalidation, and the webhook fan-out to the
 * family apps (who boots after, and so never ran at all while this one kept
 * failing).
 *
 * Carries three ids and nothing else — `tests/Contract/
 * QueuedJobConstructorsAreScalarTest.php` is why: the subscription's own row
 * is re-read fresh inside `MoveSubscriptionForLostDispute`, never carried
 * here as a snapshot that could go stale sitting in Redis.
 */
final class ApplyDisputeLost implements ShouldBeUnique, ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    /**
     * Its own queue, light as it is: a subscription read-and-transition must
     * not wait behind a slow invoicer call or a ventMail send, and nothing
     * heavier has a reason to wait behind this either.
     */
    public const QUEUE = 'dunning';

    public int $tries;

    /**
     * How long the "one retry per dispute" lock lives.
     *
     * Short, on purpose: a worker killed mid-attempt must not hold this
     * dispute's retry hostage until the lock's own expiry — the subscription
     * read-and-transition this job does is fast, and a lock that outlived a
     * killed worker would silently drop every later dispatch for the same
     * dispute, which is worse than the duplicate attempt it is guarding
     * against.
     */
    public int $uniqueFor = 300;

    public function __construct(
        public readonly string $tenantId,
        public readonly string $disputeId,
        public readonly string $subscriptionId,
        // The world the work belongs to (ADR 0004): a job without one does
        // not start, rather than guessing.
        public readonly Mode $mode,
        // The disputed document (#105 c). Null on a job queued before it was
        // carried: the period check is skipped, never guessed.
        public readonly ?string $billingDocumentId = null,
    ) {
        $this->onQueue(self::QUEUE);

        // DERIVED from the backoff schedule (PR #102 review, round 4,
        // security NIT), never an independent number: one wait precedes
        // each retry, so N waits means N+1 total attempts — the first,
        // immediate one, plus a retry after every wait. Keeping `tries` as
        // its own config value let it drift from the array that actually
        // describes the schedule; this way the two cannot disagree.
        $this->tries = count($this->backoff()) + 1;
    }

    /**
     * One retry in flight per dispute, per tenant — two tenants' disputes can
     * share an id (they cannot, UUIDs being what they are, but nothing here
     * should rely on that), and a duplicate dispatch for the SAME dispute
     * (the listener runs once per `dispute.lost` delivery, and a delivery
     * happens once) costs nothing but a wasted read if it is ever not
     * deduplicated by this.
     */
    public function uniqueId(): string
    {
        return $this->tenantId.':'.$this->disputeId;
    }

    public function handle(MoveSubscriptionForLostDispute $mover, TenantContext $tenants): void
    {
        // A worker is not a request: nothing bound the tenant before this,
        // and row level security means an unbound job sees nothing at all.
        $tenants->runFor(
            $this->tenantId,
            fn () => $mover->handle($this->subscriptionId, $this->disputeId, $this->billingDocumentId), $this->mode
        );
    }

    /**
     * @return list<int>
     */
    public function backoff(): array
    {
        /** @var list<int> $schedule */
        $schedule = Config::get('ventpay.dunning.dispute_lost_retry.backoff_seconds', [60, 300, 900, 1800, 3600, 3600]);

        return $schedule;
    }

    /**
     * The end of the line for the QUEUE — not for the subscription.
     *
     * Nothing here retries by itself afterwards: the subscription stays
     * wherever it stopped, and a human replaying this dispute's consequence
     * (or the ordinary dunning ladder, if the subscription keeps failing to
     * pay on its own merits once the trial genuinely ends) is what moves it
     * from here. The loud line is what says why it never moved on its own.
     */
    public function failed(Throwable $e): void
    {
        Log::error("A lost dispute's subscription consequence could not be applied and the queue gave up.", [
            'tenant_id' => $this->tenantId,
            'dispute_id' => $this->disputeId,
            'subscription_id' => $this->subscriptionId,
            'exception' => $e::class,
        ]);
    }
}
