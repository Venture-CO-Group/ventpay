<?php

declare(strict_types=1);

namespace App\Modules\Payments\Infrastructure;

use App\Modules\Payments\Domain\Contracts\PaymentBrowse;
use App\Modules\Payments\Domain\Payment\DisputeRef;
use App\Modules\Payments\Domain\Payment\PaymentAttempt;
use App\Modules\Payments\Domain\Payment\PaymentOutflow;
use App\Modules\Payments\Domain\Payment\PaymentPage;
use App\Modules\Payments\Domain\Payment\PaymentRef;
use App\Modules\Payments\Domain\Payment\PaymentState;
use App\Modules\Payments\Domain\Payment\RefundRef;
use App\Modules\Platform\Domain\Listing\ListFilter;
use App\Modules\Platform\Domain\Money\Money;
use App\Modules\Platform\Domain\Paging\KeysetCursor;
use Illuminate\Database\DatabaseManager;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;

/**
 * Payments for the admin screens, on the application connection — row level
 * security scopes every table here, and a test asserts an unbound connection
 * sees nothing.
 */
final readonly class DatabasePaymentBrowse implements PaymentBrowse
{
    public function __construct(
        private DatabaseManager $database,
        private PaymentRows $rows,
    ) {}

    public function page(?string $cursor = null, int $limit = 25, ?PaymentState $state = null, ListFilter $filter = new ListFilter): PaymentPage
    {
        $limit = max(1, min($limit, 100));

        $query = $this->table('payments')->orderBy('created_at')->orderBy('id')->limit($limit + 1);

        if ($state !== null) {
            $query->where('state', $state->value);
        }

        // UI v2 U5: the filter bar's narrowing, every part a bound parameter.
        if (($from = $filter->fromBoundary()) !== null) {
            $query->where('created_at', '>=', $from);
        }

        if (($to = $filter->toExclusiveBoundary()) !== null) {
            $query->where('created_at', '<', $to);
        }

        if ($filter->currency !== null) {
            $query->where('currency', $filter->currency);
        }

        $after = KeysetCursor::decode($cursor);

        if ($after !== null) {
            $query->whereRaw('(created_at, id) > (?, ?)', $after->boundary());
        }

        $rows = $query->get()->all();
        $hasMore = count($rows) > $limit;
        $rows = array_slice($rows, 0, $limit);
        $last = $rows === [] ? null : $rows[count($rows) - 1];

        return new PaymentPage(
            payments: array_map(fn (object $row): PaymentRef => $this->rows->paymentFrom($row), $rows),
            nextCursor: $hasMore && $last !== null && $last->created_at !== null
                ? KeysetCursor::at(Carbon::parse((string) $last->created_at), (string) $last->id)->encode()
                : null,
        );
    }

    public function detail(string $paymentId): ?PaymentRef
    {
        if (! Str::isUuid($paymentId)) {
            return null;
        }

        $row = $this->table('payments')->where('id', $paymentId)->first();

        return $row === null ? null : $this->rows->paymentFrom($row);
    }

    public function forDocument(string $billingDocumentId): array
    {
        if (! Str::isUuid($billingDocumentId)) {
            return [];
        }

        return $this->table('payments')->where('billing_document_id', $billingDocumentId)
            ->orderBy('created_at')->orderBy('id')->get()
            ->map(fn (object $row): PaymentRef => $this->rows->paymentFrom($row))->values()->all();
    }

    public function attempts(string $paymentId): array
    {
        if (! Str::isUuid($paymentId)) {
            return [];
        }

        return $this->table('payment_attempts')
            ->select(['ordinal', 'off_session', 'state', 'failure_code', 'attempted_at'])
            ->where('payment_id', $paymentId)->orderBy('ordinal')->get()
            ->map(fn (object $row): PaymentAttempt => new PaymentAttempt(
                ordinal: (int) $row->ordinal,
                offSession: (bool) $row->off_session,
                state: PaymentState::from((string) $row->state),
                failureCode: $row->failure_code === null ? null : (string) $row->failure_code,
                attemptedAt: Carbon::parse((string) $row->attempted_at),
            ))->values()->all();
    }

    public function refunds(string $paymentId): array
    {
        if (! Str::isUuid($paymentId)) {
            return [];
        }

        return $this->table('refunds')->where('payment_id', $paymentId)->orderBy('created_at')->orderBy('id')->get()
            ->map(fn (object $row): RefundRef => $this->rows->refundFrom($row))->values()->all();
    }

    public function disputes(string $paymentId): array
    {
        if (! Str::isUuid($paymentId)) {
            return [];
        }

        return $this->table('disputes')->where('payment_id', $paymentId)->orderBy('opened_at')->orderBy('id')->get()
            ->map(fn (object $row): DisputeRef => $this->rows->disputeFrom($row))->values()->all();
    }

    public function outflows(array $payments): array
    {
        if ($payments === []) {
            return [];
        }

        $ids = array_map(fn (PaymentRef $p): string => $p->id, $payments);

        $refunds = $this->table('refunds')->select(['payment_id', 'state', 'currency', 'amount_minor'])
            ->whereIn('payment_id', $ids)->get()->groupBy('payment_id');
        $disputes = $this->table('disputes')->select(['payment_id', 'state', 'currency', 'amount_minor'])
            ->whereIn('payment_id', $ids)->get()->groupBy('payment_id');

        $inFlight = array_map(fn (PaymentState $s): string => $s->value, PaymentOutflow::inFlightRefundStates());
        $held = array_map(fn ($s): string => $s->value, PaymentOutflow::withheldDisputeStates());

        $outflows = [];

        foreach ($payments as $payment) {
            $currency = $payment->amount->currency;
            // THE PAYMENT'S CURRENCY ONLY. The write side refuses a refund in
            // another currency, but nothing in the schema does, and a 50 EUR
            // refund summed into a forint payment reads as "50 HUF".
            $same = fn (object $row): bool => (string) $row->currency === $currency->code;
            $sum = fn (iterable $rows): int => (int) collect($rows)->sum(fn (object $row): int => (int) $row->amount_minor);

            $mine = collect($refunds[$payment->id] ?? [])->filter($same);
            $held_ = collect($disputes[$payment->id] ?? [])->filter($same);

            $outflows[$payment->id] = new PaymentOutflow(
                refunded: Money::of($sum($mine->where('state', PaymentState::Succeeded->value)), $currency),
                refundsInFlight: Money::of($sum($mine->whereIn('state', $inFlight)), $currency),
                withheld: Money::of($sum($held_->whereIn('state', $held)), $currency),
            );
        }

        return $outflows;
    }

    private function table(string $table): Builder
    {
        return $this->database->connection()->table($table);
    }
}
