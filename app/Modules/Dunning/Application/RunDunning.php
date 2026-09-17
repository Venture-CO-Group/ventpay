<?php

declare(strict_types=1);

namespace App\Modules\Dunning\Application;

use App\Modules\Billing\Domain\Contracts\BillingDocuments;
use App\Modules\Billing\Domain\Documents\DocumentStatus;
use App\Modules\Dunning\Domain\Contracts\DunningProcesses;
use App\Modules\Dunning\Domain\DunningProcess;
use App\Modules\Payments\Domain\Contracts\Payments;
use App\Modules\Payments\Domain\Payment\PaymentState;
use App\Modules\Platform\Domain\Contracts\Outbox;
use App\Modules\Platform\Domain\Contracts\Tenants;
use App\Modules\Platform\Domain\Outbox\OutboxEvent;
use App\Modules\Subscriptions\Domain\Contracts\Subscriptions;
use App\Modules\Subscriptions\Domain\SubscriptionState;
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
        private BillingDocuments $documents,
        private Subscriptions $subscriptions,
        private Tenants $tenants,
        private Outbox $outbox,
        private DatabaseManager $database,
    ) {}

    /**
     * @return array{attempted: int, recovered: int, exhausted: int, moved: int}
     */
    public function handle(): array
    {
        $now = Date::now();
        $attempted = 0;
        $recovered = 0;

        foreach ($this->processes->due($now) as $process) {
            $attempted++;

            if ($this->attempt($process)) {
                $recovered++;
            }
        }

        $moved = $this->walkTheLadder($now);

        return [
            'attempted' => $attempted,
            'recovered' => $recovered,
            'exhausted' => $this->countExhaustedAt($now),
            'moved' => $moved,
        ];
    }

    private function attempt(DunningProcess $process): bool
    {
        $method = $this->payments->usablePaymentMethodFor($process->customerId);

        if ($method === null) {
            // Skipped, not failed. "Nothing to pay with" is not the issuer
            // declining, and it must not spend one of the schedule's attempts
            // as though the card had been asked.
            $this->processes->recordAttempt($process->id, 'skipped');

            return false;
        }

        try {
            $payment = $this->payments->chargeOffSession($process->billingDocumentId, $method);
        } catch (Throwable $e) {
            // The attempt happened as far as the customer is concerned —
            // something was sent — so it is recorded as failed rather than
            // skipped, and the schedule moves on.
            Log::warning('A dunning attempt could not be completed.', [
                'dunning_process_id' => $process->id,
                // The class, never the message: a QueryException carries the
                // statement with its bindings, and this is a log line.
                'exception' => $e::class,
            ]);

            $this->processes->recordAttempt($process->id, 'failed', 'unknown');

            return false;
        }

        if ($payment->state === PaymentState::Succeeded) {
            $this->processes->recordAttempt($process->id, 'succeeded', null, $payment->id);

            return true;
        }

        $this->processes->recordAttempt($process->id, 'failed', $payment->failureCode, $payment->id);

        return false;
    }

    /**
     * The entitlement ladder (specifikáció 15.2).
     *
     * Driven by how long the document has been unpaid, not by the state of the
     * retry schedule — the schedule is spent on day seven and the ladder runs
     * to day thirty. Both numbers are configuration: they are a commercial
     * judgement about how long to carry a customer, and every business answers
     * it differently.
     */
    private function walkTheLadder(Carbon $now): int
    {
        $timezone = $this->tenants->timezone();
        $readonlyAfter = (int) Config::get('ventpay.dunning.readonly_after_days', 14);
        $cancelAfter = (int) Config::get('ventpay.dunning.cancel_after_days', 30);
        $moved = 0;

        $open = $this->database->connection()
            ->table('dunning_processes')
            ->whereIn('state', ['active', 'awaiting_customer', 'exhausted', 'stopped'])
            ->get();

        foreach ($open as $row) {
            $subscriptionId = $row->subscription_id === null ? null : (string) $row->subscription_id;

            if ($subscriptionId === null || $this->isPaid((string) $row->billing_document_id)) {
                continue;
            }

            $days = Carbon::parse((string) $row->started_at)->setTimezone($timezone)
                ->startOfDay()
                ->diffInDays($now->copy()->setTimezone($timezone)->startOfDay());

            $target = match (true) {
                $days >= $cancelAfter => SubscriptionState::Canceled,
                $days >= $readonlyAfter => SubscriptionState::Unpaid,
                default => SubscriptionState::PastDue,
            };

            if ($this->moveTo($subscriptionId, $target, (string) $row->billing_document_id)) {
                $moved++;
            }
        }

        return $moved;
    }

    private function moveTo(string $subscriptionId, SubscriptionState $target, string $billingDocumentId): bool
    {
        $current = $this->subscriptions->find($subscriptionId)->state;

        if ($current === $target || $current === SubscriptionState::Canceled) {
            return false;
        }

        $this->subscriptions->transition($subscriptionId, $target, 'dunning:'.$target->value);

        if ($target === SubscriptionState::Canceled) {
            // The write-off, and only here. Exhausting the retry schedule on
            // day seven is not the moment to call a debt uncollectible — we
            // are still carrying the customer. Cancelling is.
            $this->announceUncollectible($billingDocumentId);
        }

        return true;
    }

    private function announceUncollectible(string $billingDocumentId): void
    {
        $document = $this->documents->find($billingDocumentId);

        $this->outbox->record(new OutboxEvent('billing_document.uncollectible', [
            'billing_document_id' => $billingDocumentId,
            // The split the ledger mapping needs. Without it the entry cannot
            // be built and the event would retry for ever at the relay.
            'total_minor' => $document->total->amountMinor,
            'tax_minor' => $document->tax->amountMinor,
            'currency' => $document->total->currency->code,
        ]));
    }

    private function isPaid(string $billingDocumentId): bool
    {
        $status = $this->documents->find($billingDocumentId)->status;

        return in_array($status, [DocumentStatus::Paid, DocumentStatus::Void], true);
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
