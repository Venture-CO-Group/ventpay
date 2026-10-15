<?php

declare(strict_types=1);

namespace App\Modules\Dunning\Application;

use App\Modules\Billing\Domain\Contracts\BillingDocuments;
use App\Modules\Billing\Domain\Documents\DocumentStatus;
use App\Modules\Dunning\Domain\Contracts\DisputeHolds;
use App\Modules\Dunning\Domain\Contracts\DunningProcesses;
use App\Modules\Dunning\Domain\DunningClaim;
use App\Modules\Dunning\Domain\DunningProcess;
use App\Modules\Payments\Domain\Contracts\GatewayStopHistory;
use App\Modules\Payments\Domain\Contracts\PaymentBrowse;
use App\Modules\Payments\Domain\Contracts\Payments;
use App\Modules\Payments\Domain\GatewayStopOverlap;
use App\Modules\Payments\Domain\GatewayTakesNoNewCharges;
use App\Modules\Payments\Domain\Payment\PaymentExceedsOutstanding;
use App\Modules\Payments\Domain\Payment\PaymentRef;
use App\Modules\Payments\Domain\Payment\PaymentState;
use App\Modules\Platform\Domain\Contracts\Tenants;
use App\Modules\Platform\Domain\Tenancy\TenantOffboarded;
use App\Modules\Subscriptions\Domain\Contracts\Subscriptions;
use App\Modules\Subscriptions\Domain\SubscriptionState;
use App\Modules\Subscriptions\Domain\SubscriptionStateMachine;
use Illuminate\Database\DatabaseManager;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\Date;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * One pass of dunning for one tenant (specifikáció 15.1–15.2).
 *
 * Two jobs that look like one and are not. Asking again is about a PAYMENT and
 * follows the retry schedule; the entitlement ladder is about ACCESS and
 * follows the calendar. They come apart exactly where it matters: the schedule
 * runs out on day seven, and the ladder keeps going to day thirty — because
 * giving up on the card is not the same as giving up on the customer.
 */
final readonly class RunDunning
{
    public function __construct(
        private DunningProcesses $processes,
        private Payments $payments,
        private PaymentBrowse $paymentBrowse,
        private BillingDocuments $documents,
        private Subscriptions $subscriptions,
        private Tenants $tenants,
        private DatabaseManager $database,
        private SubscriptionStateMachine $machine,
        private GatewayStopHistory $gatewayStops,
        private DisputeHolds $disputeHolds,
    ) {}

    /**
     * @return array{attempted: int, recovered: int, exhausted: int, moved: int}
     */
    public function handle(): array
    {
        $now = Date::now();

        // HUMAN-QUEUE #80 (a): a bérlő kivezetése után a behajtás egyszerűen
        // megáll — nincs új kísérlet, nincs lépcső-lépés, és nincs sor a
        // `dunning_attempts`-ben sem. Szándékosan NEM a #71 (b) „paused"
        // mintáját követi: az minden hat órás menetben egy sort ír, ami a
        // #95 (d) szerint már az éles leállításnál is append-only naplózási
        // gond — egy kivezetett bérlőnél, aki soha nem jön vissza, ez a sor
        // örökre nőne. A meglévő folyamatok megmaradnak, csak nem mozdulnak.
        //
        // TOCTOU (HUMAN-QUEUE #80 review, PR #100): ez EGYSZER dől el, itt —
        // a bérlő elvben kivezethető egy pillanattal később, menet közben.
        // Azt a versenyt nem ez a sor zárja: a `Payments::chargeOffSession()`
        // a maga, friss olvasásával megtagad, mielőtt pénzt kérdezne a
        // szolgáltatótól, függetlenül attól, mit látott ez a sor.
        if ($this->tenants->isOffboarded()) {
            return ['attempted' => 0, 'recovered' => 0, 'exhausted' => 0, 'moved' => 0];
        }

        $attempted = 0;
        $recovered = 0;

        foreach ($this->processes->due($now) as $process) {
            $outcome = $this->attempt($process);

            // Counted only when this pass held the claim: a process another
            // pass is working on was not attempted here.
            if ($outcome !== null) {
                $attempted++;
            }

            if ($outcome === true) {
                $recovered++;
            }
        }

        $moved = $this->walkTheLadder($now);

        // A lost dispute's subscription runs out on the same day count as
        // the ladder (HUMAN-QUEUE #105 (a)) — on its own clock, because no
        // dunning process exists for a document that was paid.
        $moved += $this->disputeHolds->expire($now);

        return [
            'attempted' => $attempted,
            'recovered' => $recovered,
            'exhausted' => $this->countExhaustedAt($now),
            'moved' => $moved,
        ];
    }

    /**
     * @return bool|null null when this pass did not get the claim
     */
    private function attempt(DunningProcess $process): ?bool
    {
        if ($process->nextAttemptAt === null) {
            return null;
        }

        // Claimed BEFORE anything is asked. Without it an overlapping pass —
        // the scheduler only keeps them apart for thirty minutes — reached
        // the card too, and every guard after that only decided who got to
        // write it down.
        $claim = $this->processes->claim($process->id, $process->nextAttemptAt);

        if ($claim === null) {
            return null;
        }

        // Whether the attempt has reached the card (or is recording an
        // answer the card already gave). By reference: the class is readonly.
        //
        // A TAKEN-OVER claim counts as asked from the start: the card may
        // have been asked by the pass that abandoned it, and anything failing
        // here — even the lookup that would find out — must leave the claim
        // and its origin in place for the next takeover. The cost is one
        // lease of delay on a process already known to be interrupted.
        $cardAsked = $claim->abandonedAt !== null;

        try {
            return $this->attemptClaimed($process, $claim, $cardAsked);
        } catch (Throwable $e) {
            // Thrown BEFORE the card was asked — a lookup failing — the claim
            // is given back, or the process would sit out the next passes for
            // nothing. Thrown AFTER — the recording failing once the provider
            // has answered, or while recording an abandoned pass's payment —
            // the claim STAYS: it is the only trace that the card may have
            // been asked, and when its lease runs out the next pass asks
            // Payments instead of the card.
            if (! $cardAsked) {
                $this->processes->releaseClaim($process->id, $process->nextAttemptAt, $claim->claimedAt);
            }

            throw $e;
        }
    }

    private function attemptClaimed(DunningProcess $process, DunningClaim $claim, bool &$cardAsked): bool
    {
        // Checked by attempt(); repeated for the analyser.
        if ($process->nextAttemptAt === null) {
            return false;
        }

        if ($claim->abandonedAt !== null && $claim->abandonedFor !== null) {
            // A pass claimed a moment and died before recording it — whatever
            // moment it was: the `payment.failed` listener may have moved
            // `next_attempt_at` since, and matching on it would take this for
            // a fresh claim and ask the card a second time for the same rung.
            // It may have charged; a failed payment is never reused, so what
            // it got is recorded instead, for THE MOMENT IT CLAIMED. Only an
            // off-session payment counts: one the customer made on the portal
            // meanwhile is not a dunning attempt.
            $earlier = $this->payments->latestOffSessionFor($process->billingDocumentId, $claim->abandonedAt);

            // A canceled payment is no answer from the card — a person voided
            // an attempt that was in doubt. It is not recorded as one; the
            // card is asked below. (If that charge's recording then fails,
            // the next takeover records it under the chain's ORIGIN moment:
            // the rung count is right, the `scheduled_for` label is the
            // earlier moment.)
            if ($earlier !== null && $earlier->state !== PaymentState::Canceled) {
                $cardAsked = true;
                $outcome = self::outcomeOf($earlier);

                $recorded = $this->processes->recordAttempt(
                    $process->id,
                    $outcome,
                    $outcome === 'failed' ? $earlier->failureCode : null,
                    $earlier->id,
                    // A deferral is about now; a result about the moment claimed.
                    $outcome === 'deferred' ? $process->nextAttemptAt : $claim->abandonedFor,
                );
                // This pass's own claim, if the recording did not spend it.
                $this->processes->releaseClaim($process->id, $process->nextAttemptAt);

                // Counted as recovered only when THIS pass wrote it: another
                // pass that already recorded that moment counted it there.
                return $recorded && $outcome === 'succeeded';
            }
        }

        $document = $this->documents->find($process->billingDocumentId);
        $status = $document->status;

        if ($status === DocumentStatus::Open && ! $document->outstanding()->isPositive()) {
            // Credited in full while the chase was running, on a document
            // from before HUMAN-QUEUE #65 — a credit note now moves such a
            // document to `credited`, and the branch below takes it. Nothing
            // is owed, and without this the charge below would be refused for
            // exactly that reason, the refusal would be caught as "our side
            // broke", and twelve deferrals later the process would stop with
            // an operational alarm saying to go and fix a deployment that is
            // working perfectly.
            //
            // Told apart from a payment, like the three statuses below are: a
            // credit note is not money we won back, and a recovery rate built
            // on `dunning.recovered` would count it as if it were.
            $this->processes->recordNoLongerOwed($process->billingDocumentId, $this->whySettled($process->billingDocumentId));

            return false;
        }

        if ($status !== DocumentStatus::Open) {
            // Paid by hand, voided, or already written off between the failure
            // and this pass. Asking the provider would be a charge nobody is
            // owed — refused downstream, but recorded here as a failure that
            // never happened.
            //
            // And the three are told apart. A voided invoice did not recover:
            // nobody paid it, it stopped being owed — and a recovery rate
            // built on `dunning.recovered` would count it as money we won
            // back. A written-off one is worse: that is a loss reported as a
            // success.
            $status === DocumentStatus::Paid
                ? $this->processes->recordPayment($process->billingDocumentId)
                : $this->processes->recordNoLongerOwed($process->billingDocumentId, $status->value);

            return false;
        }

        $method = $this->payments->usablePaymentMethodFor($process->customerId);

        if ($method === null) {
            // Skipped, not failed. "Nothing to pay with" is not the issuer
            // declining, and it must not spend one of the schedule's attempts
            // as though the card had been asked.
            $this->processes->recordAttempt($process->id, 'skipped', scheduledFor: $process->nextAttemptAt);

            return false;
        }

        $cardAsked = true;

        try {
            $payment = $this->payments->chargeOffSession($process->billingDocumentId, $method);
        } catch (PaymentExceedsOutstanding $e) {
            // NOT our side breaking, and not the customer's card. A credit
            // note landed while a payment was in flight, and until a person
            // cancels that payment there is no amount we could ask for.
            //
            // Caught before the general clause on purpose. Read as "we broke",
            // this deferred twelve times and then stopped the process with
            // `deferred_exhausted` and an operations line telling somebody to
            // go and fix a deployment that was working — the very false alarm
            // this packet removed one door away. The alarm that matters is
            // already on the outbox, recorded once.
            //
            // CONFLICTED, its own outcome. `skipped` would have been the
            // obvious reuse — nobody's card was asked, so no rung is burned —
            // but `skipped` is not a neutral word in this table: it parks the
            // process on the customer and emails them `no_payment_method`,
            // which would tell somebody with a perfect card to go and fix it,
            // and publish that reason across the trust boundary. The customer
            // has nothing to do here; we do.
            Log::warning('A dunning attempt found a payment larger than what is still owed.', [
                'dunning_process_id' => $process->id,
                'billing_document_id' => $process->billingDocumentId,
                'payment_id' => $e->paymentId,
            ]);

            $this->processes->recordAttempt($process->id, 'conflicted', scheduledFor: $process->nextAttemptAt);

            return false;
        } catch (GatewayTakesNoNewCharges) {
            // The owner switched the account off for new charges (HUMAN-QUEUE
            // #71 b). Not our side breaking — read as a deferral, a half-day
            // stop exhausted every chase with an alarm telling somebody to fix
            // a deployment that was working — and not the customer's card.
            // PAUSED: no rung burned, no cap, no email; it waits for the
            // switch to come back on.
            $this->processes->recordAttempt($process->id, 'paused', scheduledFor: $process->nextAttemptAt);

            return false;
        } catch (TenantOffboarded) {
            // HUMAN-QUEUE #80 review (PR #100) NIT: the TOCTOU race
            // `chargeOffSession` itself closes (`handle()`'s own comment) —
            // the tenant left between this pass's own top-of-run check and
            // this one process's turn to ask the card. NOT our side
            // breaking, and not the card's answer: the card was never
            // asked, so NOTHING is recorded — a `deferred` row here would be
            // both inaccurate (nothing failed) and, for a tenant that never
            // comes back, exactly the append-only growth `handle()`'s
            // comment already refuses at the top of the pass.
            $cardAsked = false;
            $this->processes->releaseClaim($process->id, $process->nextAttemptAt, $claim->claimedAt);

            Log::info('A dunning attempt skipped: the tenant was offboarded between this pass starting and this process\'s own turn.', [
                'dunning_process_id' => $process->id,
            ]);

            return false;
        } catch (Throwable $e) {
            // Our side broke, not the customer's card. A timeout, a database
            // hiccup, a revoked mandate: none of them is the issuer saying no,
            // and recording them as a gateway failure used to end the whole
            // process — `unknown` classifies as final, so ONE timeout on the
            // first of four attempts stopped the chase for good, told nobody,
            // and the ladder still wrote the debt off on day thirty as
            // uncollectible without ever having asked for it.
            Log::warning('A dunning attempt could not be completed.', [
                'dunning_process_id' => $process->id,
                // The class, never the message: a QueryException carries the
                // statement with its bindings, and this is a log line.
                'exception' => $e::class,
            ]);

            $this->processes->recordAttempt($process->id, 'deferred', scheduledFor: $process->nextAttemptAt);

            return false;
        }

        $outcome = self::outcomeOf($payment);

        $recorded = $this->processes->recordAttempt(
            $process->id,
            $outcome,
            $outcome === 'failed' ? $payment->failureCode : null,
            $payment->id,
            $process->nextAttemptAt,
        );

        return $recorded && $outcome === 'succeeded';
    }

    /**
     * What a payment says about the attempt. In doubt — confirmation pending,
     * money moving, the provider not answering — is NOT a failure: recorded
     * as one, it burned a rung with no failure code for a card nobody had
     * heard back from, and a request that never reached the provider burned
     * them all, then wrote the debt off. It is deferred and comes round
     * again; the deferral cap turns a payment that never resolves into an
     * operational alarm.
     */
    private static function outcomeOf(PaymentRef $payment): string
    {
        return match ($payment->state) {
            PaymentState::Succeeded => 'succeeded',
            PaymentState::RequiresConfirmation, PaymentState::Processing, PaymentState::Unknown => 'deferred',
            default => 'failed',
        };
    }

    /**
     * The entitlement ladder (specifikáció 15.2).
     *
     * Driven by how long the document has been unpaid, not by the state of the
     * retry schedule — the schedule is spent on day seven and the ladder runs
     * to day thirty. Both numbers are configuration: they are a commercial
     * judgement about how long to carry a customer, and every business answers
     * it differently.
     *
     * STOPPED TIME IS EXCLUDED (HUMAN-QUEUE #95 e, owner decision of
     * 2026-10-01): while the gateway account is stopped the ladder already
     * holds below (`$held`) — but a process that started BEFORE a long stop
     * and is read again only AFTER it resumed must not have spent that stop
     * against the customer. Before this, day count ran from the calendar
     * alone: a stop lasting longer than `cancel_after_days` made the very
     * first pass after resuming step straight to the bottom of the ladder,
     * with not one charge attempted — the owner's switch, not the customer,
     * caused every one of those days.
     *
     * NIT (PR #101 review): `$effectiveStart` is shifted by whole SECONDS,
     * then floored to a calendar day in the tenant's own timezone — the same
     * two-step the day count already took before this packet. That floor can
     * delay a step by up to one day beyond the exact second the exclusion
     * would otherwise allow, never bring one forward: always in the
     * customer's favour, never against them.
     */
    private function walkTheLadder(Carbon $now): int
    {
        $timezone = $this->tenants->timezone();
        $readonlyAfter = (int) Config::get('ventpay.dunning.readonly_after_days', 14);
        $cancelAfter = (int) Config::get('ventpay.dunning.cancel_after_days', 30);
        $moved = 0;

        // A switched-off gateway account (HUMAN-QUEUE #71 b) holds the ladder
        // as well as the chase: nobody was asked to pay, so nobody loses
        // access, and nothing is written off as uncollectible, for a card
        // the owner's switch kept us from charging. Settled documents still
        // close below — that is not a step against the customer.
        $held = ! $this->payments->takesNewCharges();

        // Fetched ONCE per pass, not per process: the history is the same
        // for every one of the tenant's processes, and this table is tiny.
        $stopIntervals = $this->gatewayStops->intervals();

        $open = $this->database->connection()
            ->table('dunning_processes')
            ->whereIn('state', ['active', 'awaiting_customer', 'exhausted', 'stopped'])
            // Ordered, so a pass that stops early stops at a predictable
            // place — and so two passes see the same sequence.
            ->orderBy('started_at')
            ->orderBy('id')
            ->get();

        // ONE query for the pass, not one per process (A14 review): which of
        // these documents have a `processing` payment out (#67).
        $inFlight = $held ? [] : array_flip($this->payments->documentsWithMoneyInFlight(
            $open->pluck('billing_document_id')->map(fn (mixed $id): string => (string) $id)->unique()->values()->all()
        ));
        $grace = (int) Config::get('ventpay.dunning.in_flight_grace_days', 14);

        foreach ($open as $row) {
            $documentId = (string) $row->billing_document_id;

            try {
                $startedAt = Carbon::parse((string) $row->started_at);

                // The raw instant shifted forward by however much of
                // `[startedAt, now]` was stopped — never past `now` itself
                // (`GatewayStopOverlap` never returns more seconds than the
                // window holds). Calendar-day diffed AFTERWARDS, exactly as
                // before: only WHICH instant counts as "the start" changes.
                $effectiveStart = $startedAt->copy()->addSeconds(
                    GatewayStopOverlap::stoppedSecondsBetween($startedAt, $now, $stopIntervals)
                );

                $days = $effectiveStart->setTimezone($timezone)
                    ->startOfDay()
                    ->diffInDays($now->copy()->setTimezone($timezone)->startOfDay());

                // The write-off is decided by the DOCUMENT's age, not by
                // whether the subscription moved. Two unpaid documents on one
                // subscription would otherwise leave the second one unwritten
                // for ever: the first cancels the subscription, and the second
                // finds nothing left to transition.
                // Asked ONCE, before anything moves. Writing the document
                // off makes it settled, and re-reading afterwards would skip
                // the access step that belongs to the same day — the customer
                // would keep the subscription while the debt was written off.
                $stillOpen = in_array((string) $row->state, ['active', 'awaiting_customer'], true);

                if ($this->isSettled($documentId)) {
                    // And CLOSE it, not just skip it. `attempt()` closes a
                    // process it reaches, but it only ever reaches ACTIVE and
                    // due ones: a process parked in `awaiting_customer` — the
                    // state an `authentication_required` failure leaves — is
                    // never attempted again, so a credit note settling its
                    // document left it open for ever, in every report of
                    // outstanding collections. The second reviewer found it.
                    //
                    // Idempotent on the repository's side: a process already
                    // ended is left alone.
                    // Only for a process that is still open. This loop walks
                    // `stopped` and `exhausted` rows too — they are here for
                    // the ENTITLEMENT ladder, which keeps running after the
                    // chase ends — and calling the repository for every one of
                    // them, every pass, for ever, is two queries of pure
                    // nothing each: the repository returns on its first line
                    // and `whySettled()` reads the document to compute an
                    // argument nobody uses. Measured at five closed processes:
                    // 22 queries a pass against 12. The row's own state is
                    // already in hand.
                    if ($stillOpen) {
                        $this->processes->recordNoLongerOwed($documentId, $this->whySettled($documentId));
                    }

                    continue;
                }

                if ($held) {
                    continue;
                }

                if (isset($inFlight[$documentId]) && $days < $cancelAfter + $grace) {
                    // The customer's money is on its way (HUMAN-QUEUE #67, owner
                    // decision 2026-10-15): no step against their access and no
                    // write-off while a `processing` payment is out. It settles —
                    // and the document closes above on a later pass — or it
                    // fails, and the ladder resumes from where the calendar is.
                    //
                    // BOUNDED (A14 security review): at most `in_flight_grace_days`
                    // past the cancellation day, however many slow payments
                    // follow one another — a chain of them must not hold access
                    // for ever.
                    continue;
                }

                $subscriptionId = $row->subscription_id === null ? null : (string) $row->subscription_id;

                if ($subscriptionId !== null) {
                    $target = match (true) {
                        $days >= $cancelAfter => SubscriptionState::Canceled,
                        $days >= $readonlyAfter => SubscriptionState::Unpaid,
                        default => SubscriptionState::PastDue,
                    };

                    if ($this->moveTo($subscriptionId, $target)) {
                        $moved++;
                    }
                }

                // The write-off is decided by the DOCUMENT's age, not by
                // whether the subscription moved. Two unpaid documents on one
                // subscription would otherwise leave the second unwritten for
                // ever: the first cancels the subscription, and the second
                // finds nothing left to transition.
                if ($days >= $cancelAfter) {
                    $this->writeOff($documentId);
                    $moved++;
                }
            } catch (Throwable $e) {
                // One customer's trouble is not every customer's. Without this
                // the first subscription whose state cannot take the step —
                // a trial, a paused one, one already further down the ladder —
                // throws out of the loop, and every customer after it keeps an
                // access they should have lost, silently, every hour.
                Log::error('A dunning ladder step failed for one process.', [
                    'dunning_process_id' => (string) $row->id,
                    'exception' => $e::class,
                ]);
            }
        }

        return $moved;
    }

    /**
     * Take one step down the ladder, if the subscription can take it.
     *
     * Asked rather than commanded. The ladder computes where a customer OUGHT
     * to be from the calendar, and the subscription's own machine decides
     * which moves exist: `active` cannot jump straight to `unpaid`, a trial
     * cannot go past due, a paused subscription goes nowhere. Commanding the
     * target throws — and one throw used to end the pass for every other
     * customer in the tenant.
     *
     * Skipping is the right answer rather than forcing a path: a trial that
     * has not converted is not a debtor, and a paused subscription was paused
     * for a reason that is not this module's to overrule.
     */
    private function moveTo(string $subscriptionId, SubscriptionState $target): bool
    {
        $current = $this->subscriptions->find($subscriptionId)->state;

        if ($current === $target || $current === SubscriptionState::Canceled) {
            return false;
        }

        // Always through the step, never straight to the target — even when
        // the machine would allow the jump. `active → canceled` IS a legal
        // transition, so a run that has been down for forty-five days used to
        // cancel a customer in one pass without ever showing them `past_due`
        // or `unpaid`. That is the immediate exclusion the specification warns
        // about, arriving through an outage of ours rather than a decision.
        $step = $this->stepTowards($current, $target);

        if ($step === null) {
            return false;
        }

        $target = $step;

        $this->subscriptions->transition($subscriptionId, $target, 'dunning:'.$target->value);

        return true;
    }

    /**
     * The next legal step in the direction of where the calendar says to be.
     *
     * One step per pass, deliberately: the ladder's stages are how a customer
     * is told what is happening, and skipping from full access to cancelled
     * because a run was missed is exactly the "immediate exclusion" the
     * specification warns about.
     */
    private function stepTowards(SubscriptionState $current, SubscriptionState $target): ?SubscriptionState
    {
        foreach ([SubscriptionState::PastDue, SubscriptionState::Unpaid, SubscriptionState::Canceled] as $step) {
            if ($this->machine->allows($current, $step)) {
                return $step;
            }

            if ($step === $target) {
                // The target itself is not reachable from here — a trial that
                // never converted, a paused subscription. Not this module's
                // business to force a path around the machine.
                return null;
            }
        }

        return null;
    }

    private function writeOff(string $billingDocumentId): void
    {
        // Idempotent in Billing: a document already written off comes back
        // unchanged. The status and the ledger event move together there, in
        // one transaction, so "written off" and "booked" cannot disagree.
        if ($this->documents->find($billingDocumentId)->sellsTokens()) {
            // A token package is voided, not written off (M6.4b, decision
            // 5.4): unpaid, its tokens never reached the wallet, so the sale
            // simply did not happen — and a write-off would book a loss
            // against a liability that was never released.
            // A live charge first: voided with a payment still able to
            // succeed, the money would arrive on a sale that no longer exists.
            // An outcome nobody knows yet (processing, unknown) waits for the
            // next pass rather than voiding under it.
            foreach ($this->paymentBrowse->forDocument($billingDocumentId) as $payment) {
                if ($payment->state->isFinal()) {
                    continue;
                }

                // `requires_confirmation` too: that is the moment another
                // worker is confirming it, with no provider reference yet — a
                // cancel would close it here while the charge goes through
                // there.
                if (in_array($payment->state, [PaymentState::Processing, PaymentState::Unknown, PaymentState::RequiresConfirmation], true)) {
                    return;
                }

                if ($this->payments->cancel($payment->id, 'dunning:unpaid_token_package')->state->isSettled()) {
                    // The customer finished paying while we cancelled: the
                    // settlement marked the document paid, and there is
                    // nothing left to void.
                    return;
                }
            }

            $this->documents->void($billingDocumentId, 'dunning:unpaid_token_package');

            return;
        }

        $this->documents->writeOff($billingDocumentId, 'dunning:uncollectible');
    }

    /**
     * Whether this document is out of the chase for good.
     *
     * Paid, voided, or already written off. A voided document was never owed
     * and a written-off one has been given up on — chasing either is chasing
     * money nobody expects.
     */
    /**
     * Whether there is anything left to chase.
     *
     * TWO QUESTIONS, and for a while this asked only the first. A terminal
     * status settles a document — paid, voided, written off. But a document
     * CREDITED IN FULL is none of those: the credit note does not move the
     * status, deliberately, because a credit note is not a void. Nothing is
     * owed on it all the same.
     *
     * Asking only the status left such a document being chased for ever: the
     * ladder walked it down to cancelled — taking a customer's access away
     * over an invoice they owed nothing on — and the write-off at the bottom
     * refused it every hour, logging an error about a document with nothing
     * wrong with it. The second reviewer reproduced the whole sequence.
     *
     * So the question the ladder asks is the one it actually means: is
     * anything still owed.
     */
    /**
     * Why a document owes nothing, in the ledger's own terms.
     *
     * Two different facts wear the same shape here. A document credited in
     * full owes nothing because somebody took the claim back; a document whose
     * total is zero — a hundred per cent coupon — owes nothing because there
     * was never anything to owe. The first version called both `credited`,
     * which put a word into the audit trail of a document nobody had ever
     * corrected.
     */
    private function whySettled(string $billingDocumentId): string
    {
        return $this->documents->find($billingDocumentId)->credited->isPositive()
            ? 'credited'
            : 'nothing_outstanding';
    }

    private function isSettled(string $billingDocumentId): bool
    {
        $document = $this->documents->find($billingDocumentId);

        if (! $document->outstanding()->isPositive()) {
            return true;
        }

        return in_array(
            $document->status,
            [DocumentStatus::Paid, DocumentStatus::Void, DocumentStatus::Uncollectible, DocumentStatus::Credited],
            true
        );
    }

    private function countExhaustedAt(Carbon $now): int
    {
        return $this->database->connection()
            ->table('dunning_processes')
            ->where('state', 'exhausted')
            ->where('ended_at', '>=', $now->copy()->subMinutes(5))
            ->count();
    }
}
