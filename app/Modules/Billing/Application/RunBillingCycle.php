<?php

declare(strict_types=1);

namespace App\Modules\Billing\Application;

use App\Modules\Billing\Domain\Contracts\BillingCycleDocuments;
use App\Modules\Billing\Domain\Contracts\BillingDocuments;
use App\Modules\Billing\Domain\Contracts\BillingRun;
use App\Modules\Payments\Domain\Contracts\ChargingPolicy;
use App\Modules\Payments\Domain\Contracts\GatewayStopHistory;
use App\Modules\Payments\Domain\Contracts\PaymentBrowse;
use App\Modules\Payments\Domain\Contracts\Payments;
use App\Modules\Payments\Domain\GatewayStopOverlap;
use App\Modules\Payments\Domain\StopInterval;
use App\Modules\Platform\Domain\Contracts\Outbox;
use App\Modules\Platform\Domain\Contracts\Tenants;
use App\Modules\Platform\Domain\Contracts\Trace;
use App\Modules\Platform\Domain\Outbox\OutboxEvent;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * The billing cycle, end to end (HUMAN-QUEUE #73, 2/2).
 *
 * Until this, every piece existed and nothing joined them: the run was never
 * scheduled, `finalize()` had no caller, and no first charge was ever made —
 * the only caller of an off-session charge was dunning, which starts after a
 * failure. In production not one subscription would have been billed.
 *
 * One pass, in order, for the tenant bound when it runs:
 *
 * 1. the run, for the hour — a restarted hour joins the same run;
 * 2. drafts parked for a tax review are asked about again, and decided ones
 *    get their tax written in place;
 * 3. drafts whose tax is decided are finalised;
 * 4. documents finalised recently and never charged get ONE off-session
 *    charge — only with PAYMENTS_LIVE on, because the null gateway answers
 *    every charge with success and the cycle would mark documents paid with
 *    no money behind them. A document that already saw any payment is left
 *    alone: after a failure it belongs to dunning.
 *
 * Every document inside its own failure boundary: one refusal must not leave
 * the rest of the tenant unbilled.
 */
final readonly class RunBillingCycle
{
    public function __construct(
        private BillingRun $run,
        private BillingCycleDocuments $cycle,
        private BillingDocuments $documents,
        private Payments $payments,
        private PaymentBrowse $paymentBrowse,
        private Trace $trace,
        private TokenPackageOrders $tokenOrders,
        private Tenants $tenants,
        private GatewayStopHistory $gatewayStops,
        private ChargingPolicy $charging,
        private Outbox $outbox,
    ) {}

    /**
     * `charged` counts charges STARTED: a charge waiting on strong
     * authentication is one too, and settles or fails on its own path.
     *
     * @return array{raised: int, reassessed: int, finalized: int, charged: int, no_method: int, outside_window: int, failed: int, token_orders_completed: int, token_orders_abandoned: int, token_orders_uncharged: int, token_orders_credited: int}
     */
    public function handle(Carbon $at): array
    {
        $report = ['raised' => 0, 'reassessed' => 0, 'finalized' => 0, 'charged' => 0, 'no_method' => 0, 'outside_window' => 0, 'failed' => 0, 'token_orders_completed' => 0, 'token_orders_abandoned' => 0, 'token_orders_uncharged' => 0, 'token_orders_credited' => 0];

        // Paid, and not in the wallet: the credit runs on the payment event,
        // and one that dead-lettered is money in with no tokens out. Healed
        // here — the credit is idempotent on the document — and counted.
        //
        // BEFORE the offboarded skip below (HUMAN-QUEUE #80 review, PR
        // #100): this is fulfilment of a price ALREADY PAID, not a new
        // charge — the money moved whatever this tenant's standing is
        // today, on an event that already happened, and a customer who paid
        // keeps what they paid for. `chargeOffSession` itself is the one
        // choke point that refuses NEW money (`DatabasePayments`); nothing
        // here asks the provider for anything.
        $lookBack = $at->copy()->subDays(30);

        foreach ($this->cycle->tokenDocumentsPaidSince($lookBack) as $documentId) {
            $this->guarded($report, 'token_credit', $documentId, function () use ($documentId, &$report): void {
                // The lot's life from the PAYMENT (#88), not from this late
                // credit: a month's delay must not be a month's extra life.
                if (! $this->tokenOrders->credited($documentId) && $this->tokenOrders->creditTokens($documentId, $this->cycle->paidAt($documentId))) {
                    $report['token_orders_credited']++;
                }
            });
        }

        // Just past the look-back, a paid order still not credited is no
        // longer retried — it is raised, once, for a person (#88).
        foreach ($this->cycle->tokenDocumentsPaidBetween($lookBack->copy()->subDays(30), $lookBack) as $documentId) {
            $this->guarded($report, 'token_credit_alarm', $documentId, function () use ($documentId): void {
                if (! $this->tokenOrders->credited($documentId)) {
                    $this->outbox->recordOnce(new OutboxEvent('token_order.paid_not_credited', [
                        'billing_document_id' => $documentId,
                    ]), 'paid_not_credited:'.$documentId);
                }
            });
        }

        if ($report['token_orders_credited'] > 0) {
            Log::warning('ventPay billing cycle credited paid token orders the payment event had not.', [
                'count' => $report['token_orders_credited'],
                'trace_id' => $this->trace->id(),
            ]);
        }

        // HUMAN-QUEUE #80 (a): a bérlő kivezetése után a lánc meg sem
        // próbál. Nincs új felvetés, nincs adódöntés, nincs véglegesítés,
        // nincs terhelés — a bérlő pénze marad, de ez a kör nem nyúl hozzá.
        //
        // TOCTOU, said out loud: this is read ONCE, here, and a tenant could
        // be offboarded a moment later, mid-pass. That race is not this
        // check's to close — `DatabasePayments::chargeOffSession()` reads
        // the tenant's standing again, on its OWN, right before it would
        // ask the provider for money, and refuses there regardless of what
        // this line saw.
        if ($this->tenants->isOffboarded()) {
            return $report;
        }

        $report['raised'] = $this->run->execute($at->copy()->startOfHour());

        foreach ($this->cycle->awaitingTaxReview() as $documentId) {
            $this->guarded($report, 'reassess', $documentId, function () use ($documentId, &$report): void {
                if ($this->cycle->reassessTax($documentId)) {
                    $report['reassessed']++;
                }
            });
        }

        // Token orders parked for a review (M6.4b). Past their day of supply
        // first: finalised now, the invoice would state a day the ledger does
        // not book on — so they are given up, and the customer orders again.
        foreach ($this->cycle->tokenDraftsExpired($at) as $documentId) {
            $this->guarded($report, 'abandon', $documentId, function () use ($documentId, &$report): void {
                $this->documents->abandonDraft($documentId, 'supply_day_passed');
                $report['token_orders_abandoned']++;
            });
        }

        // Ready drafts, and issued ones that never saw a charge. `complete()`
        // decides — and checks the day of supply itself, since this pass may
        // run across midnight.
        // ONE first-charge window, for token orders and subscriptions alike.
        $since = $at->copy()->subDays(max(1, (int) Config::get('ventpay.billing.first_charge_window_days', 7)));
        $tokenDocuments = array_values(array_unique([...$this->cycle->tokenDraftsReady($at), ...$this->cycle->tokenDocumentsUncharged($since)]));

        foreach ($tokenDocuments as $documentId) {
            $this->guarded($report, 'token_order', $documentId, function () use ($documentId, &$report): void {
                match ($this->tokenOrders->complete($documentId)) {
                    'completed' => $report['token_orders_completed']++,
                    'abandoned' => $report['token_orders_abandoned']++,
                    'no_method' => $report['token_orders_uncharged']++,
                    default => null,
                };
            });
        }

        if ($report['token_orders_uncharged'] > 0) {
            Log::warning('ventPay billing cycle found issued token orders it could not charge: no card with a mandate.', [
                'count' => $report['token_orders_uncharged'],
                'trace_id' => $this->trace->id(),
            ]);
        }

        foreach ($this->cycle->readyToFinalize() as $documentId) {
            $this->guarded($report, 'finalize', $documentId, function () use ($documentId, &$report): void {
                $this->documents->finalize($documentId);
                $report['finalized']++;
            });
        }

        // Live, or test mode with a test-mode gateway (HUMAN-QUEUE #109 b).
        // Never on the Null driver: its "success" is not money.
        if (! $this->charging->mayCharge()) {
            return $report;
        }

        // HUMAN-QUEUE #95 (b), owner decision 2026-10-01: SUBSCRIPTION
        // documents get an EXTENDED window — the ordinary
        // `first_charge_window_days`, plus however long THAT DOCUMENT'S OWN
        // charge was stopped for. A stop makes the first charge IMPOSSIBLE,
        // not merely late — a document finalised while it was down must not
        // be abandoned to `outside_window` forever just because the stop
        // outlasted the ordinary window. The NEXT scheduled run picks it up
        // through this same, already-idempotent charge path below; nothing
        // is charged synchronously from the resume request itself
        // (`DatabaseGatewayAccountSwitch`), which would duplicate every
        // guard this loop already has (offboarded tenant, already charged,
        // no usable method) outside of them.
        //
        // PR #101 review, BLOCKING B1: the decision is PER DOCUMENT, against
        // EACH document's own two clocks — a single tenant-wide extension
        // (the whole gateway's stop history, applied to every document
        // alike) would charge a document the stop never actually touched,
        // and miss one a shorter, OLDER stop should have reached.
        // `chargeableNow()` decides every open subscription document, which
        // is also what makes `outside_window` use the exact same predicate
        // as the charge itself.
        //
        // NO SQL-SIDE PREFILTER on top of that (PR #101 review, round 2
        // NIT): an earlier version narrowed the query by a `$since` widened
        // with the tenant's WHOLE stop history, on the theory that no
        // document's own window could ever need to reach further back than
        // that. True, and useless — querying "since" that bound and
        // "before" the SAME bound is every open document there is, so the
        // "prefilter" filtered nothing and cost a second query for the
        // privilege of looking like it did. `openSubscriptionDocuments()`
        // just says so and returns the lot; every row still gets exactly
        // one classification, below.
        //
        // Token package documents are NOT extended here: HUMAN-QUEUE #95 (b)
        // is about subscription billing documents, and `$since` for them
        // stays exactly what it already was.
        $intervals = $this->gatewayStops->intervals();

        $chargeableIds = [];
        $outsideWindowIds = [];

        foreach ($this->cycle->openSubscriptionDocuments() as $candidate) {
            if ($this->chargeableNow($since, $at, $candidate->finalizedAt, $candidate->periodEnd, $intervals)) {
                $chargeableIds[] = $candidate->id;
            } else {
                $outsideWindowIds[] = $candidate->id;
            }
        }

        foreach ([...$outsideWindowIds, ...$this->cycle->tokenDocumentsOpenBefore($since)] as $documentId) {
            // Never charged and now outside the window: not charged by
            // surprise, but counted, so an open invoice nobody is collecting
            // shows up in the report instead of nowhere (second reviewer).
            $this->guarded($report, 'count', $documentId, function () use ($documentId, &$report): void {
                if ($this->paymentBrowse->forDocument($documentId) === []) {
                    $report['outside_window']++;
                }
            });
        }

        if ($report['outside_window'] > 0) {
            Log::warning('ventPay billing cycle found open documents outside the first-charge window that were never charged.', [
                'count' => $report['outside_window'],
                'trace_id' => $this->trace->id(),
            ]);
        }

        foreach ($chargeableIds as $documentId) {
            $this->guarded($report, 'charge', $documentId, function () use ($documentId, &$report): void {
                if ($this->paymentBrowse->forDocument($documentId) !== []) {
                    // Charged before — succeeded, pending, or failed and now
                    // dunning's. A second first charge is a double charge.
                    return;
                }

                $customerId = $this->documents->find($documentId)->customerId;
                $method = $this->payments->usablePaymentMethodFor($customerId);

                if ($method === null) {
                    // Nothing to charge. The document stays open for the
                    // customer to pay; not a failure, and not a decline.
                    $report['no_method']++;

                    // But somebody is told, ONCE per document (HUMAN-QUEUE
                    // #76 (a)): left silent, the first-charge window closes in
                    // a week and a card added on the eighth day is charged by
                    // nothing. ventMail (TODO) and an operator list read it.
                    $this->outbox->recordOnce(new OutboxEvent('billing_document.awaiting_payment_method', [
                        'billing_document_id' => $documentId,
                        'customer_id' => $customerId,
                        'charge_window_days' => max(1, (int) Config::get('ventpay.billing.first_charge_window_days', 7)),
                    ]), 'awaiting_payment_method:'.$documentId);

                    return;
                }

                $this->payments->chargeOffSession($documentId, $method);
                $report['charged']++;
            });
        }

        if ($report['no_method'] > 0) {
            // Until ventMail and an operator list read
            // `billing_document.awaiting_payment_method` (BACKLOG), the log says it.
            Log::warning('ventPay billing cycle found open documents whose customer has no usable payment method.', [
                'count' => $report['no_method'],
                'trace_id' => $this->trace->id(),
            ]);
        }

        return $report;
    }

    /**
     * Whether ONE document's own first-charge window, stop history included,
     * still covers `$at` (PR #101 review, BLOCKING B1): the window is
     * `since` (the ordinary cutoff), pushed further back by exactly how much
     * of `[$clockInstant, $at]` this document's own charging account was
     * stopped for — never by more, and never by the WHOLE tenant's stop
     * history regardless of whether it ever touched this document.
     *
     * BOTH clocks must still be inside the window, independently — a
     * document finalised recently for a period that ended long ago is not
     * rescued by one clock being fine, same as before this packet.
     *
     * @param  list<StopInterval>  $intervals
     */
    private function chargeableNow(Carbon $since, Carbon $at, Carbon $finalizedAt, Carbon $periodEnd, array $intervals): bool
    {
        return $finalizedAt->greaterThanOrEqualTo($this->extendedSince($since, $at, $finalizedAt, $intervals))
            && $periodEnd->greaterThanOrEqualTo($this->extendedSince($since, $at, $periodEnd, $intervals));
    }

    /**
     * `$since`, pushed back by how much of `[$clockInstant, $at]` fell inside
     * a stop — the document's OWN overlap, not the tenant's whole history.
     *
     * @param  list<StopInterval>  $intervals
     */
    private function extendedSince(Carbon $since, Carbon $at, Carbon $clockInstant, array $intervals): Carbon
    {
        return $since->copy()->subSeconds(
            GatewayStopOverlap::stoppedSecondsBetween($clockInstant, $at, $intervals)
        );
    }

    /**
     * @param  array<string, int>  $report
     */
    private function guarded(array &$report, string $step, string $documentId, callable $work): void
    {
        try {
            $work();
        } catch (Throwable $e) {
            $report['failed']++;

            // The class, not the message: a QueryException's message carries
            // its bindings, and this line reaches a log.
            Log::warning('ventPay billing cycle skipped one document.', [
                'step' => $step,
                'billing_document_id' => $documentId,
                'exception' => $e::class,
                'trace_id' => $this->trace->id(),
            ]);
        }
    }
}
