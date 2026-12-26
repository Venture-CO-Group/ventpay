<?php

declare(strict_types=1);

namespace App\Modules\Payments\Infrastructure;

use App\Modules\Payments\Domain\Contracts\ExpectedPayouts;
use App\Modules\Payments\Domain\Contracts\PaymentBrowse;
use App\Modules\Payments\Domain\Contracts\PaymentDetails;
use App\Modules\Payments\Domain\Payment\DisputeRef;
use App\Modules\Payments\Domain\Payment\DisputeState;
use App\Modules\Payments\Domain\Payment\PaymentAttempt;
use App\Modules\Payments\Domain\Payment\PaymentCard;
use App\Modules\Payments\Domain\Payment\PaymentRef;
use App\Modules\Payments\Domain\Payment\PaymentState;
use App\Modules\Payments\Domain\Payment\RailStep;
use App\Modules\Payments\Domain\Payment\RailStepState;
use App\Modules\Payments\Domain\Payment\RefundRef;
use App\Modules\Platform\Domain\Contracts\OutboxMoments;
use Illuminate\Database\DatabaseManager;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;

/**
 * The payment and customer detail reads, on the application connection — row
 * level security scopes every table here.
 */
final readonly class DatabasePaymentDetails implements PaymentDetails
{
    public function __construct(
        private DatabaseManager $database,
        private PaymentRows $rows,
        private PaymentBrowse $browse,
        private OutboxMoments $moments,
        private ExpectedPayouts $payouts,
    ) {}

    public function forCustomer(string $customerId, int $limit = 50): array
    {
        if (! Str::isUuid($customerId)) {
            return [];
        }

        return $this->database->connection()->table('payments')
            ->where('customer_id', $customerId)
            ->orderByDesc('created_at')
            ->orderByDesc('id')
            ->limit(max(1, min($limit, 100)))
            ->get()
            ->map(fn (object $row): PaymentRef => $this->rows->paymentFrom($row))
            ->values()
            ->all();
    }

    public function rail(string $paymentId): array
    {
        $payment = $this->browse->detail($paymentId);

        if ($payment === null) {
            return [];
        }

        $attempts = $this->browse->attempts($payment->id);
        $refunds = $this->browse->refunds($payment->id);
        $disputes = $this->browse->disputes($payment->id);

        $recorded = $this->moments->firstOf(
            ['payment.requires_action', 'payment.failed', 'payment.canceled'],
            'payment_id',
            $payment->id,
        );

        $steps = [new RailStep(RailStep::CREATED, RailStepState::Done, $payment->createdAt)];

        // The challenge: seen on an attempt, in the state, or in the events.
        $challenged = $payment->state === PaymentState::RequiresAction
            || isset($recorded['payment.requires_action'])
            || array_filter($attempts, fn ($a): bool => $a->state === PaymentState::RequiresAction) !== [];

        if ($challenged) {
            $challengeAttempt = array_values(array_filter($attempts, fn ($a): bool => $a->state === PaymentState::RequiresAction))[0] ?? null;

            $steps[] = new RailStep(
                RailStep::REQUIRES_ACTION,
                $payment->state === PaymentState::RequiresAction ? RailStepState::Current : RailStepState::Done,
                $recorded['payment.requires_action'] ?? $challengeAttempt?->attemptedAt,
            );
        }

        $steps[] = $this->outcome($payment, $attempts, $recorded);

        // M7.12: only with a date the gateway's own schedule gave. Without
        // the capability (or without an answer) the step is absent — hidden,
        // not estimated.
        $payout = $payment->state === PaymentState::Succeeded ? $this->payouts->forPayment($payment) : null;

        // Today or later only: a cached day may have passed since it was read,
        // and a past "expected" day is not shown (no actual time is stored).
        if ($payout !== null && $payout->on->gte(Carbon::now('UTC')->startOfDay())) {
            $steps[] = new RailStep(RailStep::PAID_OUT, RailStepState::Pending, null, $payout->on);
        }

        if ($refunds !== []) {
            $steps[] = $this->refundStep($refunds);
        }

        if ($disputes !== []) {
            $steps[] = $this->disputeStep($disputes);
        }

        return $steps;
    }

    public function card(string $paymentId): ?PaymentCard
    {
        if (! Str::isUuid($paymentId)) {
            return null;
        }

        $methodId = $this->database->connection()->table('payments')->where('id', $paymentId)->value('payment_method_id');

        if ($methodId === null) {
            return null;
        }

        // Named columns: the token and the provider never leave the database.
        $row = $this->database->connection()->table('payment_methods')
            ->select(['brand', 'last_four', 'exp_month', 'exp_year', 'detached_at'])
            ->where('id', (string) $methodId)
            ->first();

        if ($row === null) {
            return null;
        }

        return new PaymentCard(
            brand: $row->brand === null ? null : (string) $row->brand,
            lastFour: $row->last_four === null ? null : (string) $row->last_four,
            expMonth: $row->exp_month === null ? null : (int) $row->exp_month,
            expYear: $row->exp_year === null ? null : (int) $row->exp_year,
            detached: $row->detached_at !== null,
        );
    }

    /**
     * @param  list<PaymentAttempt>  $attempts
     * @param  array<string, Carbon>  $recorded
     */
    private function outcome(PaymentRef $payment, array $attempts, array $recorded): RailStep
    {
        $lastAttempt = $attempts === [] ? null : $attempts[count($attempts) - 1];

        return match ($payment->state) {
            PaymentState::Succeeded => new RailStep(RailStep::SUCCEEDED, RailStepState::Done, $payment->settledAt),
            PaymentState::Failed => new RailStep(RailStep::FAILED, RailStepState::Failed, $recorded['payment.failed'] ?? $lastAttempt?->attemptedAt),
            PaymentState::Canceled => new RailStep(RailStep::CANCELED, RailStepState::Failed, $recorded['payment.canceled'] ?? null),
            // Not decided yet. The step that is being waited on is `current`
            // only while the provider is working on it; when the customer is
            // the one who has to act, the challenge step above is the current
            // one and this is still ahead.
            PaymentState::Processing, PaymentState::Unknown => new RailStep(RailStep::SUCCEEDED, RailStepState::Current, null),
            PaymentState::RequiresPaymentMethod, PaymentState::RequiresConfirmation, PaymentState::RequiresAction => new RailStep(RailStep::SUCCEEDED, RailStepState::Pending, null),
        };
    }

    /**
     * @param  non-empty-list<RefundRef>  $refunds
     */
    private function refundStep(array $refunds): RailStep
    {
        $went = array_values(array_filter($refunds, fn (RefundRef $r): bool => $r->state === PaymentState::Succeeded));

        if ($went !== []) {
            $moments = array_values(array_filter(array_map(fn (RefundRef $r): ?int => $r->refundedAt?->getTimestamp(), $went), fn (?int $t): bool => $t !== null));

            return new RailStep(RailStep::REFUNDED, RailStepState::Done, $moments === [] ? null : Carbon::createFromTimestamp(min($moments))->utc());
        }

        $open = array_filter($refunds, fn (RefundRef $r): bool => ! $r->state->isFinal());

        return new RailStep(RailStep::REFUNDED, $open !== [] ? RailStepState::Current : RailStepState::Failed, null);
    }

    /**
     * @param  non-empty-list<DisputeRef>  $disputes
     */
    private function disputeStep(array $disputes): RailStep
    {
        $first = min(array_map(fn (DisputeRef $d): int => $d->openedAt->getTimestamp(), $disputes));

        $held = array_filter($disputes, fn (DisputeRef $d): bool => $d->state->isWithheld() || $d->state === DisputeState::WarningNeedsResponse);

        return new RailStep(
            RailStep::DISPUTED,
            $held !== [] ? RailStepState::Failed : RailStepState::Done,
            Carbon::createFromTimestamp($first)->utc(),
        );
    }
}
