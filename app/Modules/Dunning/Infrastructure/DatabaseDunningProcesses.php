<?php

declare(strict_types=1);

namespace App\Modules\Dunning\Infrastructure;

use App\Modules\Billing\Domain\Contracts\BillingDocuments;
use App\Modules\Customers\Domain\Contracts\Customers;
use App\Modules\Dunning\Domain\Contracts\DunningProcesses;
use App\Modules\Dunning\Domain\DunningAttemptInFlight;
use App\Modules\Dunning\Domain\DunningClaim;
use App\Modules\Dunning\Domain\DunningCustomerNotice;
use App\Modules\Dunning\Domain\DunningDecision;
use App\Modules\Dunning\Domain\DunningNotOverridable;
use App\Modules\Dunning\Domain\DunningProcess;
use App\Modules\Dunning\Domain\DunningProcessNotFound;
use App\Modules\Dunning\Domain\DunningSchedule;
use App\Modules\Dunning\Domain\DunningTooSoon;
use App\Modules\Payments\Domain\CardUpdate\CardUpdateOrigin;
use App\Modules\Payments\Domain\Contracts\CardUpdateLinks;
use App\Modules\Payments\Domain\Contracts\Payments;
use App\Modules\Payments\Domain\Gateway\GatewayFailure;
use App\Modules\Platform\Domain\Contracts\AuditLog;
use App\Modules\Platform\Domain\Contracts\CurrentActor;
use App\Modules\Platform\Domain\Contracts\Mailer;
use App\Modules\Platform\Domain\Contracts\NotificationSettings;
use App\Modules\Platform\Domain\Contracts\Outbox;
use App\Modules\Platform\Domain\Contracts\Reasons;
use App\Modules\Platform\Domain\Contracts\TenantContext;
use App\Modules\Platform\Domain\Contracts\Tenants;
use App\Modules\Platform\Domain\Outbox\OutboxEvent;
use Illuminate\Database\DatabaseManager;
use Illuminate\Database\Query\Builder;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\Date;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Throwable;

/**
 * The dunning process, written down (specifikáció 15).
 *
 * Three states can end a process and they are kept apart on purpose:
 * `recovered` (the money arrived), `exhausted` (we asked as often as the
 * schedule allows and stopped), and `stopped` (asking again was never going to
 * work, or was itself the wrong thing to do). Merged into one "finished" they
 * would be indistinguishable in a report, and they call for three different
 * conversations with the customer.
 *
 * A failure that cannot be retried still opens a process. It would be simpler
 * to write nothing — but then a stolen card leaves no record of why nobody
 * ever chased the invoice, and the question "what happened to this one" has no
 * answer at all.
 */
final readonly class DatabaseDunningProcesses implements DunningProcesses
{
    public function __construct(
        private DatabaseManager $database,
        private TenantContext $tenants,
        private Tenants $tenantRecords,
        private Payments $payments,
        private BillingDocuments $documents,
        private Customers $customers,
        private Outbox $outbox,
        private Mailer $mailer,
        private NotificationSettings $notifications,
        private AuditLog $audit,
        private CurrentActor $actors,
        private DunningSchedule $schedule,
        private Reasons $reasons,
        private CardUpdateLinks $cardUpdateLinks,
    ) {}

    public function recordFailure(
        string $billingDocumentId,
        string $customerId,
        ?string $failureCode,
        ?string $paymentId = null,
    ): ?DunningProcess {
        $existing = $this->processes()->where('billing_document_id', $billingDocumentId)->first();

        if ($existing !== null && ! in_array((string) $existing->state, ['active', 'awaiting_customer'], true)) {
            // Settled, given up on, or stopped. A late failure event — a
            // replayed webhook, a retry that raced the payment — must not
            // reopen a debt that is closed.
            return null;
        }

        $failure = $failureCode === null ? null : GatewayFailure::tryFrom($failureCode);
        $decision = $failure === null
            // An unrecognised code is treated as final rather than optimistic:
            // anything could be behind it, including a fraud flag, and "let us
            // try anyway" is the worse default.
            ? DunningDecision::StopFinal
            : DunningDecision::forFailure($failure);

        $process = $existing ?? $this->open($billingDocumentId, $customerId);
        $id = (string) $process->id;

        if ($decision === DunningDecision::StopAndDetach) {
            $this->detachMethodFor($paymentId, $failureCode ?? 'unknown');
        }

        if ($decision->schedulesAnotherAttempt()) {
            $timezone = $this->tenantRecords->timezone();
            $next = $this->schedule->attemptAt(
                (int) $process->attempts + 1,
                Carbon::parse((string) $process->started_at),
                $timezone,
            );

            // A process that waited on the customer resumes from TODAY, not
            // from where its schedule would have been.
            $next = $next === null ? null : $this->schedule->notBefore($next, Date::now(), $timezone);

            if ($next !== null) {
                $this->update($id, [
                    'state' => 'active',
                    // As an instant, in UTC. The schedule works in the tenant's
                    // zone because that is what decides which day it is —
                    // stored with that zone attached, the driver writes the
                    // local wall clock into a timestamptz column and every
                    // attempt slides by the offset.
                    'next_attempt_at' => $next->copy()->utc(),
                    'last_failure_code' => $failureCode,
                ]);

                // Once per process, when it opens. A failed retry moves the
                // same process on; announcing it again told consumers a new
                // dunning had started, and ventMail mailed the customer
                // "your payment failed" a second time (test-mode E2E,
                // 2026-10-14).
                if ($existing === null) {
                    $this->announce('dunning.started', $id, $billingDocumentId, $customerId, ['failure_code' => $failureCode]);
                }

                return $this->read($id);
            }

            // The schedule is empty or spent. Not a reason to wait: a process
            // with no next attempt and no ending is a customer nobody will ask
            // again, and nobody will notice.
            $this->end($id, 'exhausted', 'schedule_spent', $failureCode);

            return $this->read($id);
        }

        if ($decision === DunningDecision::AskCustomer) {
            $this->update($id, [
                'state' => 'awaiting_customer',
                'next_attempt_at' => null,
                'last_failure_code' => $failureCode,
                // Parked on the customer, the process holds no claim: this
                // failure IS the answer the claim was waiting for, handled
                // here — left behind, a later pass would take it for an
                // abandoned attempt and record and mail it a second time.
                'attempt_claimed_at' => null,
                'attempt_claimed_for' => null,
                'attempt_claim_origin_at' => null,
                'attempt_claim_origin_for' => null,
            ]);

            // The count of attempts already on the process, unchanged by
            // this call — stable across a replay of the same failure event,
            // which is the point: see askCustomer()'s own note.
            $this->askCustomer($id, $billingDocumentId, $customerId, $failureCode, 'failed', (int) $process->attempts);

            return $this->read($id);
        }

        $this->end($id, 'stopped', $failureCode ?? 'unknown', $failureCode);

        return $this->read($id);
    }

    public function recordPayment(string $billingDocumentId): void
    {
        $process = $this->processes()->where('billing_document_id', $billingDocumentId)->first();

        if ($process === null || ! in_array((string) $process->state, ['active', 'awaiting_customer'], true)) {
            return;
        }

        $this->end((string) $process->id, 'recovered', 'paid', (string) ($process->last_failure_code ?? '') ?: null);
    }

    public function recordNoLongerOwed(string $billingDocumentId, string $reason): void
    {
        $process = $this->processes()->where('billing_document_id', $billingDocumentId)->first();

        if ($process === null || ! in_array((string) $process->state, ['active', 'awaiting_customer'], true)) {
            return;
        }

        $this->end((string) $process->id, 'stopped', 'document_'.$reason, null);
    }

    /**
     * @return list<DunningProcess>
     */
    public function due(Carbon $moment): array
    {
        /** @var list<DunningProcess> $due */
        $due = $this->processes()
            ->where('state', 'active')
            ->where('next_attempt_at', '<=', $moment)
            ->orderBy('next_attempt_at')
            ->get()
            ->map(fn (object $row): DunningProcess => $this->hydrate($row))
            ->all();

        return $due;
    }

    public function reschedule(string $processId, Carbon $at, string $reason): Carbon
    {
        return $this->database->connection()->transaction(function () use ($processId, $at, $reason): Carbon {
            $process = $this->lockedForOverride($processId, fn (string $state): bool => DunningProcess::canBeRescheduled($state), 'rescheduled');

            $from = $process->next_attempt_at === null ? null : Carbon::parse((string) $process->next_attempt_at)->utc();
            // The tenant's weekend rule holds for a person's choice too.
            $to = $this->schedule->onBusinessDay($at, $this->tenantRecords->timezone())->copy()->utc();

            // A floor between the card's last question and the NEXT one — the
            // moment being set, not the click: "now" pressed after every
            // failure would spend the schedule in hours, but moving the charge
            // to payday is the safe direction and must never be blocked. A
            // deferred row with a payment asked the card too (in doubt).
            $floor = max(0, (int) Config::get('ventpay.dunning.override_min_interval_hours', 4));
            $lastAsked = $this->attempts()
                ->where('dunning_process_id', $processId)
                ->where(fn (Builder $q) => $q->whereIn('outcome', ['failed', 'succeeded'])
                    ->orWhere(fn (Builder $d) => $d->where('outcome', 'deferred')->whereNotNull('payment_id')))
                ->max('attempted_at');

            if ($floor > 0 && $lastAsked !== null
                && $to->lessThan(Carbon::parse((string) $lastAsked)->addHours($floor))) {
                throw DunningTooSoon::since($processId, $floor);
            }

            $this->update($processId, ['next_attempt_at' => $to]);

            // The reference only (HUMAN-QUEUE #72) — the text itself lives in
            // `reasons`, pruned on its own retention
            // (`ventpay.retention.reason_days`, read by `ventpay:prune-kernel`),
            // never in this append-only, years-long trail.
            $reasonRef = $this->reasons->store('dunning_process', $processId, 'dunning.rescheduled', $reason);

            // The one write in dunning a person makes; the audit carries who,
            // why, and from what to what — "who moved my charge to Saturday".
            $this->audit->record(
                action: 'dunning.rescheduled',
                resourceType: 'dunning_process',
                resourceId: $processId,
                actor: $this->actors->actor(),
                changes: [
                    'reason_ref' => $reasonRef,
                    'from' => $from?->toIso8601String(),
                    'requested' => $at->copy()->utc()->toIso8601String(),
                    'to' => $to->toIso8601String(),
                ],
            );

            return $to;
        });
    }

    public function stopByAdmin(string $processId, string $reason): void
    {
        $this->database->connection()->transaction(function () use ($processId, $reason): void {
            $process = $this->lockedForOverride($processId, fn (string $state): bool => DunningProcess::canBeStopped($state), 'stopped');

            $this->end($processId, 'stopped', 'admin_override', ($process->last_failure_code ?? null) === null ? null : (string) $process->last_failure_code);

            // The reference only (HUMAN-QUEUE #72) — same as `reschedule()`.
            $reasonRef = $this->reasons->store('dunning_process', $processId, 'dunning.stopped_by_admin', $reason);

            $this->audit->record(
                action: 'dunning.stopped_by_admin',
                resourceType: 'dunning_process',
                resourceId: $processId,
                actor: $this->actors->actor(),
                changes: ['reason_ref' => $reasonRef, 'state_before' => (string) $process->state],
            );
        });
    }

    /**
     * The row, locked, if an override may act on it.
     *
     * @param  \Closure(string): bool  $allowed
     */
    private function lockedForOverride(string $processId, \Closure $allowed, string $action): object
    {
        $process = Str::isUuid($processId)
            ? $this->processes()->where('id', $processId)->lockForUpdate()->first()
            : null;

        if ($process === null) {
            throw DunningProcessNotFound::id($processId);
        }

        if (! $allowed((string) $process->state)) {
            throw DunningNotOverridable::because($processId, (string) $process->state, $action);
        }

        $lease = max(600, (int) Config::get('ventpay.dunning.claim_lease_seconds', 7_200));

        if ($process->attempt_claimed_at !== null
            && Carbon::parse((string) $process->attempt_claimed_at)->greaterThan(Date::now()->subSeconds($lease))) {
            // A pass is at the provider with this process. Moving or ending
            // it now would race an attempt that is already on its way.
            throw DunningAttemptInFlight::on($processId);
        }

        return $process;
    }

    public function resumeAfterCardUpdate(string $subscriptionId): int
    {
        if (! Str::isUuid($subscriptionId)) {
            return 0;
        }

        return (int) $this->database->connection()->transaction(function () use ($subscriptionId): int {
            $now = Date::now();
            // Today, on the tenant's charging days: the new card is asked at
            // the next pass, not at the next rung of an old schedule.
            $at = $this->schedule->onBusinessDay($now->copy(), $this->tenantRecords->timezone())->copy()->utc();
            $lease = max(600, (int) Config::get('ventpay.dunning.claim_lease_seconds', 7_200));
            $resumed = 0;

            $processes = $this->processes()
                ->where('subscription_id', $subscriptionId)
                ->whereIn('state', ['active', 'awaiting_customer'])
                ->lockForUpdate()
                ->get();

            foreach ($processes as $process) {
                if ($process->attempt_claimed_at !== null
                    && Carbon::parse((string) $process->attempt_claimed_at)->greaterThan($now->copy()->subSeconds($lease))) {
                    // A pass is at the provider with this process right now.
                    continue;
                }

                $waiting = (string) $process->state === 'awaiting_customer';
                $next = $process->next_attempt_at === null ? null : Carbon::parse((string) $process->next_attempt_at);

                if (! $waiting && $next !== null && ! $next->greaterThan($at)) {
                    // Already due no later than that.
                    continue;
                }

                $this->update((string) $process->id, ['state' => 'active', 'next_attempt_at' => $at]);

                $this->audit->record(
                    action: 'dunning.resumed_after_card_update',
                    resourceType: 'dunning_process',
                    resourceId: (string) $process->id,
                    actor: $this->actors->actor(),
                    changes: [
                        'state_before' => (string) $process->state,
                        'from' => $next?->copy()->utc()->toIso8601String(),
                        'to' => $at->toIso8601String(),
                    ],
                );

                $resumed++;
            }

            return $resumed;
        });
    }

    public function claim(string $processId, Carbon $scheduledFor): ?DunningClaim
    {
        return $this->database->connection()->transaction(function () use ($processId, $scheduledFor): ?DunningClaim {
            $process = $this->processes()->where('id', $processId)->lockForUpdate()->first();

            if ($process === null
                || (string) $process->state !== 'active'
                || $process->next_attempt_at === null
                || ! Carbon::parse((string) $process->next_attempt_at)->equalTo($scheduledFor)) {
                return null;
            }

            $now = Date::now();
            // Floored: a lease mistyped as seconds instead of minutes would
            // expire while a pass is still at the provider and reopen the race.
            $lease = max(600, (int) Config::get('ventpay.dunning.claim_lease_seconds', 7_200));

            if ($process->attempt_claimed_at !== null
                && Carbon::parse((string) $process->attempt_claimed_at)->greaterThan($now->copy()->subSeconds($lease))) {
                // Another pass is at the provider with this process right now.
                return null;
            }

            // ANY expired claim is abandoned, whatever moment it was for — and
            // what counts is where the chain of unrecorded claims BEGAN, not
            // the last takeover's own time.
            $abandonedAt = match (true) {
                $process->attempt_claim_origin_at !== null => Carbon::parse((string) $process->attempt_claim_origin_at),
                $process->attempt_claimed_at !== null => Carbon::parse((string) $process->attempt_claimed_at),
                default => null,
            };
            $abandonedFor = match (true) {
                $process->attempt_claim_origin_for !== null => Carbon::parse((string) $process->attempt_claim_origin_for),
                $process->attempt_claimed_for !== null => Carbon::parse((string) $process->attempt_claimed_for),
                default => null,
            };

            $this->update($processId, [
                'attempt_claimed_at' => $now,
                'attempt_claimed_for' => $scheduledFor->copy()->utc(),
                'attempt_claim_origin_at' => $abandonedAt ?? $now,
                'attempt_claim_origin_for' => ($abandonedFor ?? $scheduledFor)->copy()->utc(),
            ]);

            return new DunningClaim($abandonedAt, $abandonedFor, $now);
        });
    }

    public function releaseClaim(string $processId, Carbon $scheduledFor, ?Carbon $claimedAt = null): void
    {
        $this->processes()
            ->where('id', $processId)
            ->where('attempt_claimed_for', $scheduledFor)
            // Exact match on the stored second: both sides go through the same
            // `Y-m-d H:i:s` binding into a timestamptz(0) column. A change of
            // precision or zone here would make a release a silent no-op —
            // and the process sit out a lease.
            ->when($claimedAt !== null, fn (Builder $q) => $q->where('attempt_claimed_at', $claimedAt))
            ->update(['attempt_claimed_at' => null, 'attempt_claimed_for' => null, 'attempt_claim_origin_at' => null, 'attempt_claim_origin_for' => null, 'updated_at' => Date::now()]);
    }

    public function recordAttempt(
        string $processId,
        string $outcome,
        ?string $failureCode = null,
        ?string $paymentId = null,
        ?Carbon $scheduledFor = null,
    ): bool {
        // ONE transaction for the attempt row and everything it moves on the
        // process. Written apart, an interruption between them left the row
        // standing and `attempts`/`next_attempt_at` unmoved: the next pass
        // saw the process due again and asked the card once more, off the
        // schedule. And it was not recognised downstream as a repeat: a
        // failed payment is never reused, so the rerun opened a NEW payment
        // with a new key. (No money moved twice — a settled payment marks the
        // document paid, and `payments_one_live_per_document` holds a live
        // one — but a declined card was asked again, off schedule.)
        //
        // What this does NOT close: the gap between the provider call and
        // this write, which is outside any transaction. See PHASE.md c-3d0.
        return (bool) $this->database->connection()->transaction(
            fn (): bool => $this->recordAttemptLocked($processId, $outcome, $failureCode, $paymentId, $scheduledFor)
        );
    }

    private function recordAttemptLocked(
        string $processId,
        string $outcome,
        ?string $failureCode,
        ?string $paymentId,
        ?Carbon $scheduledFor,
    ): bool {
        $process = $this->processes()->where('id', $processId)->lockForUpdate()->first();

        if ($process === null) {
            return false;
        }

        // Whatever happens below — even if the process has left `active`
        // meanwhile — the claim THIS attempt was made under is spent. Only
        // that one: a call without a moment (an override) must not clear a
        // live claim another pass holds while it is at the provider.
        if ($scheduledFor !== null
            && $process->attempt_claimed_for !== null
            && Carbon::parse((string) $process->attempt_claimed_for)->equalTo($scheduledFor)) {
            $this->update($processId, ['attempt_claimed_at' => null, 'attempt_claimed_for' => null, 'attempt_claim_origin_at' => null, 'attempt_claim_origin_for' => null]);
        }

        if ((string) $process->state !== 'active') {
            return false;
        }

        // Two overlapping passes both saw this process due for the same
        // moment. Under the lock they queue, and without this the second
        // would record a second attempt for that moment and burn a second
        // rung. It stands down when that moment is ALREADY RECORDED — not
        // when `next_attempt_at` has moved: the `payment.failed` listener
        // moves it too, and can get there first, and a real attempt must not
        // go unrecorded because of it.
        if ($scheduledFor !== null && $this->attempts()
            ->where('dunning_process_id', $processId)
            ->where('scheduled_for', $scheduledFor)
            ->exists()) {
            return false;
        }

        // The row's own number, which is not the schedule position: a skipped
        // or deferred attempt is written down — it happened — but it is not
        // one of the four chances the schedule gives the customer.
        $attempt = (int) $this->attempts()->where('dunning_process_id', $processId)->count() + 1;
        $now = Date::now();

        try {
            // Inside a nested transaction, which PostgreSQL implements as a
            // SAVEPOINT. A failed statement aborts its whole transaction, so
            // catching the unique violation without one leaves the connection
            // poisoned and every later statement failing — the outage this
            // catch exists to prevent, arriving one step later.
            $this->database->connection()->transaction(function () use (
                $processId, $attempt, $process, $now, $outcome, $failureCode, $paymentId, $scheduledFor
            ): void {
                $this->attempts()->insert([
                    'id' => (string) Str::uuid(),
                    'tenant_id' => $this->tenants->id(),
                    'dunning_process_id' => $processId,
                    'attempt' => $attempt,
                    // The moment the caller acted on, when it says: the listener
                    // may have moved `next_attempt_at` since.
                    'scheduled_for' => $scheduledFor ?? $process->next_attempt_at,
                    'attempted_at' => $now,
                    'outcome' => $outcome,
                    'failure_code' => $outcome === 'failed' ? $failureCode : null,
                    'payment_id' => $paymentId,
                    'created_at' => $now,
                    'updated_at' => $now,
                ]);
            });
        } catch (UniqueConstraintViolationException) {
            // Two passes overlapped and both counted the same attempt number.
            // The index decided; this one stands down rather than taking the
            // whole tenant's pass down with it.
            return false;
        }

        $asked = in_array($outcome, ['succeeded', 'failed'], true);
        $position = (int) $process->attempts + ($asked ? 1 : 0);

        if ($asked) {
            $this->update($processId, ['attempts' => $position]);
        }

        if ($outcome === 'deferred') {
            // Our side broke. Nothing was asked of the card, so nothing is
            // spent — the same attempt comes round again shortly. Recorded
            // rather than silent, because a chase that quietly pauses is
            // indistinguishable from one that is working.
            //
            // But not for ever. A misconfigured gateway account would
            // otherwise defer hourly with the schedule position frozen at
            // zero: the process stays `active`, never exhausts, never raises,
            // and writes a row an hour into a table nothing can delete. A
            // tenant that is completely broken would look like one that is
            // working.
            $deferrals = $this->attempts()
                ->where('dunning_process_id', $processId)
                ->where('outcome', 'deferred')
                ->count();

            if ($deferrals >= (int) Config::get('ventpay.dunning.max_deferrals', 12)) {
                // Stopped with OUR reason, not the customer's. The distinction
                // is what makes it findable: a report of stopped processes
                // asks who to chase, and this one answers "nobody — fix the
                // deployment".
                $this->end($processId, 'stopped', 'deferred_exhausted', null);

                Log::error('A dunning process was stopped because our own side kept failing.', [
                    'dunning_process_id' => $processId,
                    'deferrals' => $deferrals,
                ]);

                return true;
            }

            // On a business day when the tenant charges only then: an hour
            // after a Friday-night deferral is Saturday, and the weekend rule
            // is the tenant's, not the retry clock's (c-3d0 (b)). The DAY,
            // not the hour: `business_hours_only` keeps weekends free, and a
            // Tuesday 02:30 deferral retries at 03:30 — our side broke, and
            // the retry is ours to make, not a new ask of the customer.
            $this->update($processId, [
                'next_attempt_at' => $this->schedule->onBusinessDay(
                    $now->copy()->addSeconds((int) Config::get('ventpay.dunning.deferred_retry_seconds', 3_600)),
                    $this->tenantRecords->timezone(),
                )->copy()->utc(),
            ]);

            return true;
        }

        if ($outcome === 'succeeded') {
            $this->end($processId, 'recovered', 'paid', null);

            return true;
        }

        if ($outcome === 'paused') {
            // The gateway account takes no new charges (HUMAN-QUEUE #71 b).
            // No rung, no cap — the switch is the owner's, and a chase must
            // not die of a maintenance window — and no word to the customer,
            // who has nothing to do. It looks again on its own clock.
            $this->update($processId, [
                'next_attempt_at' => $this->schedule->onBusinessDay(
                    $now->copy()->addSeconds((int) Config::get('ventpay.dunning.paused_retry_seconds', 21_600)),
                    $this->tenantRecords->timezone(),
                )->copy()->utc(),
            ]);

            return true;
        }

        if ($outcome === 'conflicted') {
            // A credit note landed while a payment was in flight. Nobody's
            // card was asked, so no rung is burned — the same as `skipped` —
            // but the customer is NOT told, because the customer has nothing
            // to do: we issued the credit note, and a person on our side has
            // to cancel the payment or let it settle and refund the
            // difference. Recording this as `skipped` emailed them
            // `no_payment_method` while their card was perfect.
            //
            // STAYS ACTIVE, and that is the other half. Parked on the
            // customer it would never wake: only a fresh `payment.failed`
            // moves a process out of `awaiting_customer`, and cancelling a
            // payment produces no such event — so the remainder the customer
            // does still owe would never be asked for again.
            $conflicts = $this->attempts()
                ->where('dunning_process_id', $processId)
                ->where('outcome', 'conflicted')
                ->count();

            if ($conflicts >= (int) Config::get('ventpay.dunning.max_conflicts', 20)) {
                // Bounded like a deferral, with its OWN reason: a report of
                // stopped processes asks who to chase, and this one answers
                // "nobody — somebody has to resolve a payment that is larger
                // than the debt". A warning rather than an error, because
                // nothing is broken.
                $this->end($processId, 'stopped', 'conflict_unresolved', null);

                Log::warning('A dunning process was stopped because a credit-note conflict was never resolved.', [
                    'dunning_process_id' => $processId,
                    'conflicts' => $conflicts,
                ]);

                return true;
            }

            // ITS OWN CLOCK, not the deferral's. A deferral clears by itself;
            // a conflict clears when a person cancels a payment, and half a
            // day of patience does not survive a Friday evening.
            $this->update($processId, [
                'next_attempt_at' => $this->schedule->onBusinessDay(
                    $now->copy()->addSeconds((int) Config::get('ventpay.dunning.conflict_retry_seconds', 21_600)),
                    $this->tenantRecords->timezone(),
                )->copy()->utc(),
            ]);

            return true;
        }

        if ($outcome === 'skipped') {
            // Nothing was asked, because there was nothing to ask with. The
            // schedule cannot help: tomorrow there will still be no card, and
            // burning attempts against an empty wallet just moves the process
            // to `exhausted` without anyone ever being told. This waits for
            // the customer instead, and says so.
            $this->update($processId, [
                'state' => 'awaiting_customer',
                'next_attempt_at' => null,
            ]);

            $this->askCustomer(
                $processId,
                (string) $process->billing_document_id,
                (string) $process->customer_id,
                'no_payment_method',
                'skipped',
                // The row's own attempt number — already settled by the
                // unique index above, so a replay of this same skipped
                // attempt reads the identical value.
                $attempt,
            );

            return true;
        }

        $failure = $failureCode === null ? null : GatewayFailure::tryFrom($failureCode);

        // A code this system has no mapping for is final here, exactly as it
        // is when the process opens. The two used to disagree: an unmapped
        // code stopped a new process and quietly kept an existing one
        // retrying — which is the forbidden retry, reached through a provider
        // that started sending a code we had not been taught.
        if ($failureCode !== null && $failure === null) {
            $this->recordFailure(
                (string) $process->billing_document_id,
                (string) $process->customer_id,
                $failureCode,
                $paymentId,
            );

            return true;
        }

        if ($failure !== null && ! DunningDecision::forFailure($failure)->schedulesAnotherAttempt()) {
            // The reason changed between attempts: a card that had no funds
            // yesterday is reported stolen today. The schedule does not
            // continue on the old classification.
            $this->recordFailure(
                (string) $process->billing_document_id,
                (string) $process->customer_id,
                $failureCode,
                $paymentId,
            );

            return true;
        }

        $timezone = $this->tenantRecords->timezone();
        $next = $this->schedule->attemptAt(
            $position + 1,
            Carbon::parse((string) $process->started_at),
            $timezone,
        );

        // Counted from the start, a resumed process's next rung is in the
        // past — and the next hourly pass would ask the card again at once,
        // then again, until the schedule was spent in an afternoon.
        $next = $next === null ? null : $this->schedule->notBefore($next, Date::now(), $timezone);

        if ($next === null) {
            $this->end($processId, 'exhausted', 'schedule_spent', $failureCode);

            return true;
        }

        $this->update($processId, [
            'next_attempt_at' => $next->copy()->utc(),
            'last_failure_code' => $failureCode,
        ]);

        return true;
    }

    private function open(string $billingDocumentId, string $customerId): object
    {
        // Through the contract, not the table. The module boundary test caught
        // this reading `billing_documents` directly — which works, and is how
        // Billing renaming a column breaks Dunning with no import anybody
        // could have grepped for.
        $document = $this->documents->find($billingDocumentId);

        $id = (string) Str::uuid();
        $now = Date::now();

        try {
            $this->processes()->insert([
                'id' => $id,
                'tenant_id' => $this->tenants->id(),
                'billing_document_id' => $billingDocumentId,
                'subscription_id' => $document->subscriptionId,
                'customer_id' => $customerId,
                // Opened as awaiting_customer rather than active: the state is
                // decided a line later, and `active` without a next attempt is
                // a row the database refuses.
                'state' => 'awaiting_customer',
                'attempts' => 0,
                'started_at' => $now,
                'created_at' => $now,
                'updated_at' => $now,
            ]);
        } catch (UniqueConstraintViolationException) {
            // Two failure events for one document arrived at once. The index
            // decided which one opens it; both then advance the same row.
            return (object) $this->processes()->where('billing_document_id', $billingDocumentId)->first();
        }

        return (object) $this->processes()->where('id', $id)->first();
    }

    /**
     * @param  array<string, mixed>  $values
     */
    private function update(string $id, array $values): void
    {
        $this->processes()->where('id', $id)->update($values + ['updated_at' => Date::now()]);
    }

    private function end(string $id, string $state, string $reason, ?string $failureCode): void
    {
        $now = Date::now();

        $this->update($id, [
            'state' => $state,
            'next_attempt_at' => null,
            'ended_at' => $now,
            'ended_reason' => $reason,
            'last_failure_code' => $failureCode,
            // An ended process holds nothing.
            'attempt_claimed_at' => null,
            'attempt_claimed_for' => null,
            'attempt_claim_origin_at' => null,
            'attempt_claim_origin_for' => null,
        ]);

        $process = $this->read($id);

        $this->announce(
            match ($state) {
                'recovered' => 'dunning.recovered',
                'exhausted' => 'dunning.exhausted',
                default => 'dunning.stopped',
            },
            $id,
            $process->billingDocumentId,
            $process->customerId,
            ['reason' => $reason, 'attempts' => $process->attempts],
        );
    }

    private function askCustomer(string $id, string $billingDocumentId, string $customerId, ?string $failureCode, string $trigger, int $attempt): void
    {
        $this->announce('dunning.customer_action_required', $id, $billingDocumentId, $customerId, [
            'failure_code' => $failureCode,
        ]);

        // The real address, through the Customers module's Domain contract —
        // not a table read: which field wins (the billing profile's own
        // invoice e-mail, or the one given at signup) is Customers' decision
        // to make once, not Dunning's to re-derive.
        $email = $this->customers->billingEmail($customerId);

        if ($email === null) {
            // Nobody to write to — a customer with no e-mail on file, or one
            // who was forgotten mid-chase. Recording nothing here would look
            // the same as ventMail being asked and staying silent; this says
            // which one happened, in the log a stuck notice would otherwise
            // send somebody looking at the wrong system for.
            Log::warning('The dunning customer notice was not sent: no billing e-mail on file.', [
                'dunning_process_id' => $id,
                'customer_id' => $customerId,
            ]);

            return;
        }

        // The tenant may have switched this notice off (U10) — the decision to
        // ask the customer stands and is announced above; only the mail is not.
        if (! $this->notifications->isEnabled(DunningCustomerNotice::EVENT)) {
            Log::info('The dunning customer notice is switched off for this tenant.', [
                'dunning_process_id' => $id,
            ]);

            return;
        }

        // ventMail owns e-mail. Until it is wired up the message is logged by
        // the null mailer with its own TODO, and what matters here is that the
        // decision to notify is recorded and testable rather than implied.
        //
        // AFTER COMMIT. The decision is written in a transaction — ours, or a
        // caller's — and a mail cannot be rolled back with it: sent from
        // inside, a rolled-back attempt would still tell the customer to act
        // on a state that never existed. With no transaction open it runs at
        // once.
        $mailKey = "dunning:{$id}:{$trigger}:{$attempt}";

        $message = DunningCustomerNotice::message(
            to: $email,
            billingDocumentId: $billingDocumentId,
            failureCode: $failureCode,
            cardUpdateUrl: $this->cardUpdateLink($id, $billingDocumentId, $mailKey),
            // One ask, one row — a replayed `payment.failed` event or a
            // re-run sweep reaching this same process at the same attempt
            // count must not write (and send) a second notice. `$attempt` is
            // stable across a replay because nothing between the two calls
            // changes it: the failure path reads it before any attempt is
            // recorded, and the skipped-attempt path reads it from the row
            // its own unique index already settled.
            //
            // `$trigger` namespaces the two paths' counters, which are NOT
            // the same number: `askCustomer()`'s failure-path caller passes
            // the process's own `attempts` column, the skipped-attempt path
            // passes the attempt row's own sequence number — two different
            // counts that land on the same value often enough to matter. Two
            // asks sharing one un-namespaced key collapsed into one row, and
            // the second customer notice was silently never sent.
            idempotencyKey: $mailKey,
            // Opaque to Platform — only "this is about customer X", so an
            // erasure request can find the row without knowing what address
            // it went to at the time.
            subjectRef: "customer:{$customerId}",
        );

        $this->database->connection()->afterCommit(function () use ($message, $id): void {
            try {
                $this->mailer->send($message);
            } catch (Throwable $e) {
                // After commit, the decision stands; a mail that failed must
                // not take the rest of the tenant's pass down with it.
                Log::error('The dunning customer notice could not be sent.', [
                    'dunning_process_id' => $id,
                    'exception' => $e::class,
                ]);
            }
        });
    }

    /**
     * The customer's hosted card update link for this ask (M7.6, ADR 0007),
     * through Payments' Domain contract. Keyed by the mail's own key: a
     * replay of the same ask finds the same link (no address — the mail
     * itself is not sent twice) and never revokes the one already mailed.
     * Null when the process has no subscription, or no link can be issued:
     * the notice still goes, without it.
     *
     * LOCK ORDER (PR #180 review, SHOULD 4). This runs inside the caller's
     * transaction, which already holds the `dunning_processes` row
     * (`recordFailure()` / `recordAttempt()` lock it first). `issue()` then
     * locks the `subscriptions` row (`lockAndFind`) and last the
     * `card_update_links` rows. The one order every path takes is:
     *
     *   dunning_processes → subscriptions → card_update_links
     *
     * `/v1` issuing takes the tail of it (subscriptions → card_update_links);
     * opening, completing and revoking a link lock `card_update_links` alone;
     * `resumeAfterCardUpdate()` runs from the relay in its own transaction
     * and locks `dunning_processes` alone; `RunDunning::moveTo()` transitions
     * the subscription outside any dunning lock. No path locks a
     * subscription and THEN a dunning process, so no cycle exists. A new
     * path that needs both must take them in this order.
     */
    private function cardUpdateLink(string $id, string $billingDocumentId, string $mailKey): ?string
    {
        $subscriptionId = $this->processes()->where('id', $id)->value('subscription_id');

        if ($subscriptionId === null) {
            return null;
        }

        try {
            return $this->cardUpdateLinks->issue(
                (string) $subscriptionId,
                CardUpdateOrigin::Dunning,
                $billingDocumentId,
                null,
                hash('sha256', 'dunning|'.$mailKey),
                hash('sha256', (string) $subscriptionId.'|'.$billingDocumentId),
            )->url;
        } catch (Throwable $e) {
            Log::warning('The dunning notice goes without a card update link.', [
                'dunning_process_id' => $id,
                'exception' => $e::class,
            ]);

            return null;
        }
    }

    /**
     * Take the card off file.
     *
     * The method comes from the payment that failed, not from "the customer's
     * current card": those differ exactly when it matters, and detaching the
     * wrong one leaves the stolen card on file while removing a good one.
     */
    private function detachMethodFor(?string $paymentId, string $reason): void
    {
        // After commit, and outside any transaction: this reaches the
        // provider, and `detachPaymentMethod` detaches locally FIRST — its
        // whole guarantee. Inside a transaction, a provider error would roll
        // the local detach back, and the row lock would be held for the
        // network call.
        $this->database->connection()->afterCommit(function () use ($paymentId, $reason): void {
            try {
                $this->detachMethodNow($paymentId, $reason);
            } catch (Throwable $e) {
                // After commit, the decision stands; a detach that failed must
                // not take the rest of the tenant's pass down with it.
                Log::error('A payment method could not be detached after commit.', [
                    'payment_id' => $paymentId,
                    'exception' => $e::class,
                ]);
            }
        });
    }

    private function detachMethodNow(?string $paymentId, string $reason): void
    {
        if ($paymentId === null) {
            return;
        }

        try {
            $methodId = $this->payments->find($paymentId)->paymentMethodId;
        } catch (Throwable $e) {
            // The payment cannot be read — a replayed event naming a row that
            // was pruned, a reference from another system. The card stays on
            // file, which is bad, but stopping the chase here would be worse:
            // the process would not even be recorded, and nobody would know a
            // stolen card had been reported.
            Log::error('A payment method could not be detached after a stolen-card failure.', [
                'payment_id' => $paymentId,
                'exception' => $e::class,
            ]);

            return;
        }

        if ($methodId === null) {
            return;
        }

        $this->payments->detachPaymentMethod($methodId, $reason);
    }

    /**
     * @param  array<string, mixed>  $extra
     */
    private function announce(string $name, string $id, string $documentId, string $customerId, array $extra): void
    {
        $this->outbox->record(new OutboxEvent($name, [
            'dunning_process_id' => $id,
            'billing_document_id' => $documentId,
            'customer_id' => $customerId,
        ] + $extra));

        $this->audit->record(
            action: $name,
            resourceType: 'dunning_process',
            resourceId: $id,
            actor: $this->actors->actor(),
            changes: $extra,
        );
    }

    private function read(string $id): DunningProcess
    {
        return $this->hydrate((object) $this->processes()->where('id', $id)->first());
    }

    private function hydrate(object $row): DunningProcess
    {
        return DunningRows::process($row);
    }

    private function attempts(): Builder
    {
        return $this->database->connection()->table('dunning_attempts');
    }

    private function processes(): Builder
    {
        return $this->database->connection()->table('dunning_processes');
    }
}
