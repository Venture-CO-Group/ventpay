<?php

declare(strict_types=1);

namespace App\Modules\Invoicing\Infrastructure;

use App\Modules\Customers\Domain\Contracts\Customers;
use App\Modules\Invoicing\Domain\Contracts\DocumentArchive;
use App\Modules\Invoicing\Domain\Contracts\Invoicer;
use App\Modules\Invoicing\Domain\Contracts\MerchantFiscalIssuance;
use App\Modules\Invoicing\Domain\InvoicerRejected;
use App\Modules\Invoicing\Domain\InvoicerUnavailable;
use App\Modules\Invoicing\Domain\Invoicing\CorrectionRequest;
use App\Modules\Invoicing\Domain\Invoicing\FiscalAmounts;
use App\Modules\Invoicing\Domain\Invoicing\FiscalDocumentResult;
use App\Modules\Invoicing\Domain\Invoicing\FiscalParty;
use App\Modules\Invoicing\Domain\Invoicing\InvoiceRole;
use App\Modules\Invoicing\Domain\Invoicing\IssueInvoiceRequest;
use App\Modules\Invoicing\Domain\Invoicing\StornoRequest;
use App\Modules\Invoicing\Domain\MerchantFiscal\FinalInvoiceRefusal;
use App\Modules\Invoicing\Domain\MerchantFiscal\FinalInvoiceRefused;
use App\Modules\Invoicing\Domain\MerchantFiscal\MerchantBuyer;
use App\Modules\Invoicing\Domain\MerchantFiscal\MerchantFiscalDocumentPastRetention;
use App\Modules\Invoicing\Domain\MerchantFiscal\MerchantFiscalFailure;
use App\Modules\Invoicing\Domain\MerchantFiscal\MerchantFiscalKind;
use App\Modules\Invoicing\Domain\MerchantFiscal\MerchantIssuanceRefused;
use App\Modules\Invoicing\Domain\MerchantFiscal\MerchantTaxTreatment;
use App\Modules\Invoicing\Domain\MerchantFiscal\SettledFinalInvoice;
use App\Modules\Invoicing\Domain\MerchantInvoicer\InvoicingMerchantNotLive;
use App\Modules\Invoicing\Domain\MerchantInvoicer\MerchantKeyNotForTestWorld;
use App\Modules\Invoicing\Domain\MerchantInvoicer\MerchantVatStatus;
use App\Modules\Invoicing\Domain\RequestNotBuildable;
use App\Modules\Invoicing\Domain\RetrySchedule;
use App\Modules\Payments\Domain\Contracts\MerchantPayments;
use App\Modules\Payments\Domain\Contracts\Merchants;
use App\Modules\Payments\Domain\MerchantPayment\MerchantPaymentPurpose;
use App\Modules\Payments\Domain\MerchantPayment\MerchantPaymentStatus;
use App\Modules\Payments\Domain\MerchantPayment\MerchantPaymentView;
use App\Modules\Payments\Domain\MerchantPayment\MerchantRefundStatus;
use App\Modules\Platform\Domain\Contracts\AuditLog;
use App\Modules\Platform\Domain\Contracts\Currencies;
use App\Modules\Platform\Domain\Contracts\CurrentActor;
use App\Modules\Platform\Domain\Contracts\Outbox;
use App\Modules\Platform\Domain\Contracts\TenantContext;
use App\Modules\Platform\Domain\Contracts\Tenants;
use App\Modules\Platform\Domain\Money\Money;
use App\Modules\Platform\Domain\Outbox\OutboxEvent;
use App\Modules\Tax\Domain\Contracts\TaxRates;
use App\Support\Logging\SafeReason;
use DateTimeInterface;
use Illuminate\Contracts\Container\Container;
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
 * Connect V7b (ADR 0012 8., HUMAN-QUEUE #152) — see the contract.
 *
 * The row is the outbox: `pending` with a `next_attempt_at`, claimed with a
 * lease, retried by the sweeper. The platform's own issuance
 * (`DatabaseFiscalIssuance`) is the model for the discipline — a claim before
 * anything is sent, the query-back BEFORE every repeat (a timeout may have
 * died after the invoice was issued: the 4th prohibition applied to
 * invoicing), a refusal never retried — and the difference is the account: the
 * merchant's, opened with the merchant's key for this one call.
 *
 * PII: the buyer's name and address are in the row and in the request, and in
 * no log line, audit entry or event. Failures log the class and the ids.
 */
final readonly class DatabaseMerchantFiscalIssuance implements MerchantFiscalIssuance
{
    private const PRIMARY = ['advance_invoice', 'final_invoice', 'invoice'];

    private const SETTLED = [MerchantPaymentStatus::Succeeded, MerchantPaymentStatus::PartiallyRefunded, MerchantPaymentStatus::Refunded];

    public function __construct(
        private DatabaseManager $database,
        private TenantContext $tenants,
        private Tenants $tenantRecords,
        private AuditLog $audit,
        private CurrentActor $actors,
        private Outbox $outbox,
        private MerchantPayments $payments,
        private Merchants $merchants,
        private Customers $customers,
        private TaxRates $taxRates,
        private Currencies $currencies,
        private Container $container,
        private FiscalExchangeRates $exchangeRates,
    ) {}

    public function openForPayment(string $merchantPaymentId): ?string
    {
        $payment = $this->payments->find($merchantPaymentId);

        if ($payment === null || ! in_array($payment->status, self::SETTLED, true)) {
            return null;
        }

        if (($found = $this->primaryIdOf($merchantPaymentId)) !== null) {
            return $found;
        }

        // Twice: a concurrent opening of the SAME payment wins the first time (its row is ours to
        // return); a concurrent final invoice that took the advance first makes the second pass
        // recompute — a plain invoice, or the ambiguity — never a payment with no document.
        for ($pass = 0; $pass < 2; $pass++) {
            try {
                return $this->database->connection()->transaction(fn (): string => $this->insertPrimary($payment));
            } catch (UniqueConstraintViolationException) {
                // Read again: the conflict means somebody wrote since the first look.
                $raced = $this->primaryIdAfterConflict($merchantPaymentId);

                if ($raced !== null) {
                    return $raced;
                }
            }
        }

        throw new \RuntimeException('The merchant payment could not be given a fiscal document after a recompute.');
    }

    private function primaryIdAfterConflict(string $merchantPaymentId): ?string
    {
        return $this->primaryIdOf($merchantPaymentId);
    }

    private function primaryIdOf(string $merchantPaymentId): ?string
    {
        $id = $this->documents()->where('merchant_payment_id', $merchantPaymentId)->where(fn (Builder $q) => $this->ownDocument($q))->value('id');

        return $id === null ? null : (string) $id;
    }

    /**
     * The document a payment itself is answered by (one per payment, `payment_own_unique`): its
     * primary document — never a final invoice that settles a deposit and only names it — or,
     * for a balance paid after such a settlement, the correction that adds it to the final
     * invoice (v1.38.1, owner decision 2026-12-25).
     */
    private function ownDocument(Builder $query): Builder
    {
        return $query
            ->where(fn (Builder $p) => $p->whereIn('kind', self::PRIMARY)->where('settles_deposit', false))
            ->orWhere(fn (Builder $c) => $c->where('kind', MerchantFiscalKind::Correction->value)->whereNull('merchant_refund_id'));
    }

    public function openForRefund(string $merchantRefundId): ?string
    {
        $refund = $this->payments->findRefund($merchantRefundId);

        if ($refund === null || $refund->status !== MerchantRefundStatus::Succeeded) {
            return null;
        }

        $existing = fn (): ?string => ($id = $this->documents()->where('merchant_refund_id', $merchantRefundId)->value('id')) === null ? null : (string) $id;

        if (($found = $existing()) !== null) {
            return $found;
        }

        // A refund corrects the document its payment was invoiced by — except after a final invoice
        // settled the deposit (owner decision 2026-12-25, HUMAN-QUEUE #155 (6)): then a refund of
        // the deposit, or of a balance added to that final invoice, corrects the FINAL invoice.
        $primary = fn (): ?object => $this->settledParentFor($refund->paymentId)
            ?? $this->documents()->where('merchant_payment_id', $refund->paymentId)->whereIn('kind', self::PRIMARY)->where('settles_deposit', false)->first();
        $parent = $primary();

        if ($parent === null) {
            // The refund job ran before the payment's: the supply happened, so the invoice for it is
            // opened now — the reversal waits behind it. (A fully refunded, never invoiced payment
            // gets an invoice AND a storno: the performance, if it took place, is invoiced; the
            // legally safe side. An accountant may still narrow this — HUMAN-QUEUE #155.)
            $this->openForPayment($refund->paymentId);
            $parent = $primary();
        }

        $payment = $this->payments->find($refund->paymentId);
        // A balance added to a settling final invoice: its increase is a dependency too (#181 review).
        $increase = $parent !== null && (bool) ($parent->settles_deposit ?? false) ? $this->increaseOf($refund->paymentId, $parent) : null;

        $blockedBy = $increase !== null && ! in_array((string) $increase->state, ['pending', 'issued'], true) ? (string) $increase->id : null;

        if ($parent === null || $payment === null || ! in_array((string) $parent->state, ['pending', 'issued'], true) || $blockedBy !== null) {
            // No invoice stands to be corrected: never issued, or it failed
            // and nothing was ever reported to the tax authority.
            $this->audit->record(
                action: 'merchant_fiscal_document.refund_without_invoice',
                resourceType: 'merchant_payment',
                resourceId: $refund->paymentId,
                actor: $this->actors->actor(),
                changes: ['merchant_refund_id' => $merchantRefundId] + ($blockedBy === null ? [] : ['blocked_by_document_id' => $blockedBy]),
            );

            if ($blockedBy !== null) {
                // The refund waits behind an increase that failed or was abandoned: it follows once a
                // person puts that increase back and it issues. Told once per refund (#181 review).
                $this->alarm('merchant_invoice.refund_blocked', $merchantRefundId, [
                    'merchant_refund_id' => $merchantRefundId,
                    'merchant_payment_id' => $refund->paymentId,
                    'blocked_by_document_id' => $blockedBy,
                    'final_invoice_id' => (string) $parent->id,
                ]);
            }

            return null;
        }

        try {
            return $this->database->connection()->transaction(fn (): string => $this->insertReversal($refund->id, $refund->amount, $payment, $parent));
        } catch (UniqueConstraintViolationException) {
            return $existing();
        }
    }

    public function issue(string $documentId): void
    {
        $doc = $this->documents()->where('id', $documentId)->first();

        if ($doc === null) {
            return;
        }

        if ((string) $doc->state === 'issued') {
            if ($doc->pdf_reference === null) {
                $this->archive($doc);
            }

            // Idempotent: a crash between the issue and this step must not lose a reversal.
            $this->openWaitingReversals($doc);

            return;
        }

        if ((string) $doc->state !== 'pending' || ($doc->next_attempt_at !== null && Carbon::parse((string) $doc->next_attempt_at)->isFuture())) {
            return;
        }

        $from = (int) $doc->attempts;
        $attempt = $from + 1;

        $token = $this->claim((string) $doc->id, $from);

        if ($token === null) {
            return;
        }

        try {
            [$invoicer, $send, $lookup] = $this->prepare($doc);
        } catch (MerchantIssuanceRefused $e) {
            $this->settleRefusal($doc, $attempt, $e);

            return;
        }

        try {
            $result = $from > 0 ? $lookup() : null;

            if ($result === null) {
                if (! $this->stillMine((string) $doc->id, $token)) {
                    // The lookup outlived the lease: another worker owns this document now.
                    return;
                }

                $result = $send();
            }
        } catch (InvoicerRejected $e) {
            $this->fail($doc, $attempt, $this->failureFor($e));

            return;
        } catch (InvoicerUnavailable|RequestNotBuildable $e) {
            // Not buildable: nothing was sent. An exchange rate not published
            // yet (M6.16) may still come, so it is retried as an outage is —
            // but said, because what is missing is ours to provide.
            if ($e instanceof RequestNotBuildable) {
                Log::warning('A merchant fiscal document could not be built; it is retried.', [
                    'merchant_fiscal_document_id' => (string) $doc->id,
                    'attempts' => $attempt,
                    'reason' => SafeReason::of($e),
                ]);
            }

            $this->retryOrAbandon($doc, $attempt, $e);

            return;
        } catch (Throwable $e) {
            // Not the provider's answer — ours to look into. The claim is
            // released with the attempt counted; the lease would hold it anyway.
            $this->release((string) $doc->id, $attempt);
            Log::error('A merchant fiscal document attempt failed for a reason that is not the provider.', [
                'merchant_fiscal_document_id' => (string) $doc->id,
                'exception' => $e::class,
            ]);

            throw $e;
        }

        $this->recordIssued($doc, $attempt, $result);
        $this->archive($this->documents()->where('id', $documentId)->first(), $invoicer);
        $this->openWaitingReversals($doc);
    }

    /**
     * A primary document is issued: every refund of its payment that has no document yet (it came
     * while the invoice was failed, pending or not yet opened) gets its storno or correction now —
     * and is tried at once, in the order the refunds were made.
     */
    private function openWaitingReversals(object $doc): void
    {
        $isIncrease = (string) $doc->kind === MerchantFiscalKind::Correction->value && $doc->merchant_refund_id === null;

        if (! in_array((string) $doc->kind, self::PRIMARY, true) && ! $isIncrease) {
            return;
        }

        // An increase issued (#181 review): the refunds of its balance — waiting, or failed only
        // because it had — follow it now.
        $payments = [(string) $doc->merchant_payment_id];

        if ((bool) ($doc->settles_deposit ?? false)) {
            // A settling final invoice issued (v1.38.1): the balances added to it that failed only
            // because it had go back and are tried now; then the refunds of the deposit and of
            // the deposit (each increase opens its own balance's refunds when it issues) get their documents.
            $increases = $this->documents()->where('parent_document_id', $doc->id)->where('kind', MerchantFiscalKind::Correction->value)
                ->whereNull('merchant_refund_id')->orderBy('created_at')->get()->all();

            foreach ($increases as $increase) {
                if ((bool) $increase->inherited_failure && in_array((string) $increase->state, ['failed', 'abandoned'], true)) {
                    $this->putBack((string) $increase->id, 'merchant_fiscal_document.requeued', []);
                }

                // Its own issuing opens the refunds of its balance (above).
                $this->issue((string) $increase->id);
            }
        }

        $refunds = array_merge(...array_map(fn (string $payment): array => $this->payments->refundsOf($payment), $payments));
        usort($refunds, fn ($a, $b): int => $a->createdAt <=> $b->createdAt);

        foreach ($refunds as $refund) {
            if ($refund->status !== MerchantRefundStatus::Succeeded) {
                continue;
            }

            $inherited = $this->documents()->where('merchant_refund_id', $refund->id)->where('inherited_failure', true)
                ->whereIn('state', ['failed', 'abandoned'])->value('id');

            if (is_string($inherited)) {
                // It failed only because this document had: the cause is gone.
                $this->putBack($inherited, 'merchant_fiscal_document.requeued', []);
            }

            $child = $this->openForRefund($refund->id);

            if ($child !== null) {
                $this->issue($child);
            }
        }
    }

    public function openFinalAfterAppointment(string $depositPaymentId, ?string $serviceDate): string
    {
        $deposit = $this->payments->find($depositPaymentId)
            ?? throw new \InvalidArgumentException('No such merchant payment on the bound tenant and world.');

        if ($deposit->purpose !== MerchantPaymentPurpose::Deposit) {
            throw new FinalInvoiceRefused(FinalInvoiceRefusal::NotADeposit);
        }

        foreach ($this->payments->refundsOf($deposit->id) as $refund) {
            if (in_array($refund->status, [MerchantRefundStatus::Pending, MerchantRefundStatus::Succeeded], true)) {
                // Money going (or gone) back: deduct the advance net of it? HUMAN-QUEUE #155 (6).
                throw new FinalInvoiceRefused(FinalInvoiceRefusal::DepositRefundExists);
            }
        }

        if ($deposit->status !== MerchantPaymentStatus::Succeeded) {
            // Partly or wholly given back: what the final invoice deducts then is the accountant's
            // question (HUMAN-QUEUE #155 (4)) — the same wait as `advance_invoice_ambiguous`.
            throw new FinalInvoiceRefused(FinalInvoiceRefusal::PaymentNotSucceeded);
        }

        $today = $this->day(null);
        $date = $serviceDate ?? $today;

        if ($date > $today) {
            throw new FinalInvoiceRefused(FinalInvoiceRefusal::ServiceDateInFuture);
        }

        if (! $this->database->connection()->table('merchant_invoicer_accounts')->where('merchant_id', $deposit->merchantId)->exists()) {
            throw new FinalInvoiceRefused(FinalInvoiceRefusal::InvoicerNotConfigured);
        }

        if ($deposit->externalRef !== null) {
            foreach ($this->payments->page($deposit->merchantId, $deposit->externalRef, $deposit->customerId, null, 200)->payments as $candidate) {
                if ($candidate->purpose === MerchantPaymentPurpose::Balance && ! $candidate->status->isFinal()) {
                    // A balance that is (or may still be) paid: ITS invoice deducts the advance.
                    throw new FinalInvoiceRefused(FinalInvoiceRefusal::BalancePaymentExists);
                }
            }
        }

        try {
            return $this->database->connection()->transaction(function () use ($deposit, $date): string {
                $advance = $this->documents()->where('merchant_payment_id', $deposit->id)->where('kind', 'advance_invoice')
                    ->where('settles_deposit', false)->lockForUpdate()->first()
                    ?? throw new FinalInvoiceRefused(FinalInvoiceRefusal::AdvanceInvoiceMissing);

                if (! in_array((string) $advance->state, ['pending', 'issued'], true)) {
                    throw new FinalInvoiceRefused(FinalInvoiceRefusal::AdvanceInvoiceFailed);
                }

                if ($this->documents()->where('kind', 'final_invoice')->where('advance_document_id', $advance->id)->exists()) {
                    throw new FinalInvoiceRefused(FinalInvoiceRefusal::FinalInvoiceExists);
                }

                // The service cannot have been performed before the day the advance invoice states.
                if ($date < (string) Str::before((string) $advance->fulfilment_date, ' ')) {
                    throw new FinalInvoiceRefused(FinalInvoiceRefusal::ServiceDateBeforeAdvance);
                }

                // The full price is the deposit: nothing remains (v1.35.0), so the final invoice states
                // exactly the advance it deducts — no arithmetic, no second rounding.
                $gross = Money::of((int) $advance->gross_minor, $deposit->amount->currency);
                $descriptions = (array) Config::get('ventpay.invoicing.merchant.line_descriptions', []);

                return $this->insert([
                    'merchant_id' => $deposit->merchantId,
                    'merchant_payment_id' => $deposit->id,
                    'customer_id' => $deposit->customerId,
                    'kind' => MerchantFiscalKind::FinalInvoice->value,
                    'state' => 'pending',
                    'settles_deposit' => true,
                    'advance_document_id' => (string) $advance->id,
                    'currency' => $gross->currency->code,
                    'gross_minor' => $gross->amountMinor,
                    'line_description' => (string) ($descriptions['balance'] ?? 'Szolgáltatás'),
                    'fulfilment_date' => $date,
                ]);
            });
        } catch (UniqueConstraintViolationException) {
            // A balance payment's final invoice (or a concurrent request) took the advance first.
            throw new FinalInvoiceRefused(FinalInvoiceRefusal::FinalInvoiceExists);
        }
    }

    public function reconcileMissing(DateTimeInterface $since, DateTimeInterface $before, int $limit, ?string $cursor = null): array
    {
        $limit = max(1, $limit);
        $scanLimit = max($limit, (int) Config::get('ventpay.invoicing.merchant.reconcile_scan_limit', 5000));
        $opened = [];
        $failed = [];
        $scanned = 0;

        do {
            $page = $this->payments->settledBetween($since, $before, $cursor, min(200, $scanLimit));
            $ids = array_map(fn (MerchantPaymentView $payment): string => $payment->id, $page->payments);
            $scanned += count($ids);

            $invoiced = $ids === [] ? [] : $this->documents()->whereIn('merchant_payment_id', $ids)->where(fn (Builder $q) => $this->ownDocument($q))
                ->pluck('merchant_payment_id')->map(fn (mixed $id): string => (string) $id)->all();

            foreach (array_values(array_diff($ids, $invoiced)) as $paymentId) {
                if (count($opened) >= $limit) {
                    // The rest of this page is the next run's: it starts where this page started.
                    return ['opened' => $opened, 'failed' => $failed, 'scanned' => $scanned, 'next_cursor' => $cursor, 'capped' => true];
                }

                try {
                    // The same idempotent opening the event would have made: a document that appeared
                    // meanwhile is returned, not doubled. Each payment in its own (nested) transaction —
                    // a savepoint when the caller already holds one: an SQL error rolls back this
                    // payment alone, and the audit row below and the rest of the run still write
                    // (v1.36.0, from the v1.35.0 security review).
                    $documentId = $this->database->connection()->transaction(fn (): ?string => $this->openForPayment($paymentId));
                } catch (Throwable $e) {
                    // One poisoned payment must not stall the tenant: named, skipped, the scan goes on.
                    // The class only — a database message may quote the row.
                    Log::error('The merchant invoice reconciliation could not open a document for a payment.', [
                        'merchant_payment_id' => $paymentId,
                        'exception' => $e::class,
                    ]);
                    $this->audit->record(
                        action: 'merchant_fiscal_document.reconcile_failed',
                        resourceType: 'merchant_payment',
                        resourceId: $paymentId,
                        actor: $this->actors->actor(),
                        changes: ['exception' => $e::class],
                    );
                    $failed[] = $paymentId;

                    continue;
                }

                if ($documentId === null) {
                    continue;
                }

                $this->audit->record(
                    action: 'merchant_fiscal_document.reconciled',
                    resourceType: 'merchant_payment',
                    resourceId: $paymentId,
                    actor: $this->actors->actor(),
                    changes: ['merchant_fiscal_document_id' => $documentId],
                );
                $opened[] = $documentId;
            }

            $cursor = $page->nextCursor;
        } while ($cursor !== null && $scanned < $scanLimit);

        return ['opened' => $opened, 'failed' => $failed, 'scanned' => $scanned, 'next_cursor' => $cursor, 'capped' => $cursor !== null];
    }

    public function due(): array
    {
        $now = Date::now();
        $lease = $now->copy()->subSeconds($this->leaseSeconds());
        $free = fn (Builder $q) => $q->whereNull('claimed_at')->orWhere('claimed_at', '<=', $lease);

        return $this->documents()
            ->where(fn (Builder $q) => $q
                ->where(fn (Builder $p) => $p->where('state', 'pending')
                    ->where(fn (Builder $n) => $n->whereNull('next_attempt_at')->orWhere('next_attempt_at', '<=', $now))
                    ->where($free))
                ->orWhere(fn (Builder $i) => $i->where('state', 'issued')->whereNull('pdf_reference')->where($free)))
            ->orderBy('created_at')
            ->limit(500)
            ->pluck('id')
            ->map(fn (mixed $id): string => (string) $id)
            ->all();
    }

    public function requeue(string $merchantId, array $errorCodes, ?string $customerId = null): array
    {
        if ($errorCodes === []) {
            return [];
        }

        $ids = $this->documents()
            ->where('merchant_id', $merchantId)
            ->whereIn('state', ['failed', 'abandoned'])
            ->whereIn('last_error_code', $errorCodes)
            ->when($customerId !== null, fn (Builder $q) => $q->where('customer_id', $customerId))
            // Not one past the retention bound: its snapshot is forgotten (v1.36.0).
            ->where('created_at', '>=', $this->retentionBound())
            ->orderBy('created_at')
            ->pluck('id')
            ->all();

        $back = [];

        foreach ($ids as $id) {
            if ($this->putBack((string) $id, 'merchant_fiscal_document.requeued', [])) {
                $back[] = (string) $id;
            }
        }

        return $back;
    }

    public function reopen(string $documentId, string $reason, string $operator): void
    {
        if (trim($reason) === '' || trim($operator) === '') {
            throw new \InvalidArgumentException('Reopening a fiscal document needs a reason and an operator: a step only a database history knows about is a defect.');
        }

        $code = $this->documents()->where('id', $documentId)->value('last_error_code');

        if ($code === MerchantFiscalFailure::AdvanceAmbiguous->value) {
            // A dead end by design: a final invoice without a single advance to deduct cannot exist
            // pending (the schema says so). Which advance counts is the accountant's call — the
            // booking's documents are settled by hand, with a new payment document, not by this.
            throw new \InvalidArgumentException('A document that failed with advance_invoice_ambiguous cannot be reopened: it has no single advance to deduct. Settle the booking\'s advances first.');
        }

        $created = $this->documents()->where('id', $documentId)->whereIn('state', ['failed', 'abandoned'])->value('created_at');

        if ($created !== null && Carbon::parse((string) $created)->lessThan($this->retentionBound())) {
            throw MerchantFiscalDocumentPastRetention::for($documentId);
        }

        $this->putBack($documentId, 'merchant_fiscal_document.reopened', ['reason' => Str::limit($reason, 200, ''), 'operator' => Str::limit($operator, 100, '')]);
    }

    /**
     * The retention bound of a never-issued document (`ventpay:prune-merchant-fiscal` nulls its
     * buyer snapshot past it): older than this, it is never put back — issuing it would take the
     * guest's CURRENT details, not the ones of the supply.
     */
    private function retentionBound(): Carbon
    {
        return Carbon::instance(Date::now())->subYears(max(1, (int) Config::get('ventpay.retention.merchant_fiscal_years', 10)));
    }

    /**
     * @param  array<string, mixed>  $changes
     */
    private function putBack(string $id, string $action, array $changes): bool
    {
        return (bool) $this->database->connection()->transaction(function () use ($id, $action, $changes): bool {
            $moved = $this->documents()
                ->where('id', $id)
                ->whereIn('state', ['failed', 'abandoned'])
                // The last word, in the same statement: never a document past the bound.
                ->where('created_at', '>=', $this->retentionBound())
                ->update([
                    'state' => 'pending', 'next_attempt_at' => null, 'claimed_at' => null, 'inherited_failure' => false, 'updated_at' => Date::now(),
                    // The budget is new; the memory is not: an earlier attempt may have
                    // reached the provider, so the next one still asks before it sends.
                    'attempts' => $this->database->raw('least(attempts, 1)'),
                ]);

            if ($moved === 1) {
                $this->audit->record(action: $action, resourceType: 'merchant_fiscal_document', resourceId: $id, actor: $this->actors->actor(), changes: $changes);
            }

            return $moved === 1;
        });
    }

    private function insertPrimary(MerchantPaymentView $payment): string
    {
        $purpose = $payment->purpose->value;
        $advance = null;
        $ambiguous = false;
        $behindUnissuedStorno = [];

        if ($purpose === 'balance' && $payment->externalRef !== null) {
            // Locked first, then the advances: the same order everywhere a balance is decided.
            [$settled, $behindUnissuedStorno] = $this->settlingFinals($payment);
            [$open, $partial] = $this->openAdvances($payment);

            if (count($settled) === 1 && $open === []) {
                // The booking was settled "after the appointment": this balance adds to the final
                // invoice (owner decision 2026-12-25, HUMAN-QUEUE #155 (6)). The advance is
                // deducted already, so how much of it was given back does not matter here.
                return $this->insertIncrease($payment, $settled[0]);
            }

            $ambiguous = count($open) + count($settled) > 1 || ($settled === [] && $partial);
            $advance = count($open) === 1 && ! $ambiguous ? $open[0] : null;
        }

        $kind = MerchantFiscalKind::forPurpose($purpose, $advance !== null || $ambiguous);
        $gross = $kind === MerchantFiscalKind::FinalInvoice && $advance !== null
            ? $payment->amount->plus(Money::of((int) $advance->gross_minor, $payment->amount->currency))
            : $payment->amount;

        $descriptions = (array) Config::get('ventpay.invoicing.merchant.line_descriptions', []);
        $description = (string) ($descriptions[$kind === MerchantFiscalKind::FinalInvoice ? 'balance' : $purpose] ?? 'Szolgáltatás');

        $id = $this->insert([
            'merchant_id' => $payment->merchantId,
            'merchant_payment_id' => $payment->id,
            'customer_id' => $payment->customerId,
            'kind' => $kind->value,
            // A final invoice with no single advance to deduct is born failed: the schema
            // does not let one exist pending.
            'state' => $ambiguous ? 'failed' : 'pending',
            'advance_document_id' => $advance === null ? null : (string) $advance->id,
            'last_error_code' => $ambiguous ? MerchantFiscalFailure::AdvanceAmbiguous->value : null,
            'currency' => $gross->currency->code,
            'gross_minor' => $gross->amountMinor,
            'line_description' => $description,
            'fulfilment_date' => $this->day($payment->succeededAt),
        ]);

        if ($ambiguous) {
            $this->announceFailure($this->documents()->where('id', $id)->first(), 0, MerchantFiscalFailure::AdvanceAmbiguous, 'failed');
        }

        if ($kind === MerchantFiscalKind::Invoice && $behindUnissuedStorno !== []) {
            // A plain invoice because the final invoice has a storno that has not issued (yet): if
            // that storno never issues, the final invoice still stands and this balance belonged on
            // it. Only a person can tell (#181 review).
            $this->alarm('merchant_invoice.balance_behind_unissued_storno', $payment->id, [
                'merchant_payment_id' => $payment->id,
                'merchant_fiscal_document_id' => $id,
                'final_invoice_id' => $behindUnissuedStorno[0],
            ]);
        }

        return $id;
    }

    /**
     * @return array{0: list<object>, 1: bool} the advance documents of this booking (same merchant, guest and external reference)
     *                                         that no final invoice has deducted yet and that were not given back whole
     */
    private function openAdvances(MerchantPaymentView $balance): array
    {
        $deposits = [];
        $partial = false;

        foreach ($this->payments->page($balance->merchantId, $balance->externalRef, $balance->customerId, null, 200)->payments as $candidate) {
            if ($candidate->purpose->value !== 'deposit' || $candidate->amount->currency->code !== $balance->amount->currency->code) {
                continue;
            }

            if ($candidate->status === MerchantPaymentStatus::PartiallyRefunded) {
                // Deduct the advance net of its corrections? HUMAN-QUEUE #155/#3: an accountant's
                // question. Until then it is not ours to guess — the document waits for a person.
                $partial = true;
            }

            if (in_array($candidate->status, [MerchantPaymentStatus::Succeeded, MerchantPaymentStatus::PartiallyRefunded], true)) {
                $deposits[] = $candidate->id;
            }
        }

        if ($deposits === []) {
            return [[], $partial];
        }

        $open = $this->documents()
            ->where('kind', 'advance_invoice')
            ->whereIn('merchant_payment_id', $deposits)
            ->whereIn('state', ['pending', 'issued'])
            ->whereNotIn('id', $this->documents()->where('kind', 'final_invoice')->whereNotNull('advance_document_id')->select('advance_document_id'))
            ->lockForUpdate()
            ->orderBy('created_at')
            ->get()
            ->all();

        return [$open, $partial];
    }

    /**
     * The settling final invoice a refund of this payment corrects, if the payment is the deposit
     * it settled, or a balance added to it by a correction (v1.38.1); null otherwise.
     */
    private function settledParentFor(string $paymentId): ?object
    {
        $settling = $this->documents()->where('merchant_payment_id', $paymentId)->where('settles_deposit', true)->first();

        if ($settling !== null) {
            return $settling;
        }

        $parentId = $this->documents()->where('merchant_payment_id', $paymentId)->where('kind', MerchantFiscalKind::Correction->value)
            ->whereNull('merchant_refund_id')->value('parent_document_id');

        return $parentId === null ? null : $this->documents()->where('id', $parentId)->first();
    }

    /**
     * The settling final invoice with its corrections, read under its row lock: a refund's storno
     * or correction and a balance's increase on the same final invoice are decided one after
     * the other, each seeing the other's row (READ COMMITTED: the statements after the lock
     * read what committed before it was granted).
     *
     * What counts (#181 review) is only what can never take the document below zero: an
     * increase once it has ISSUED; a decrease while it is pending or issued — and a balance's
     * decrease only once that balance's increase has issued (until then it cannot issue
     * either: `prepare()` makes the increase its dependency). Any correction row, in any
     * state, still rules out a storno.
     */
    private function lockedSettlement(object $final): SettledFinalInvoice
    {
        $this->documents()->where('id', $final->id)->lockForUpdate()->value('id');

        $currency = $this->currencies->get((string) $final->currency);
        $corrections = fn (): Builder => $this->documents()->where('parent_document_id', $final->id)->where('kind', MerchantFiscalKind::Correction->value);

        $increased = (int) $corrections()->whereNull('merchant_refund_id')->where('state', 'issued')->sum('gross_minor');
        $decreased = (int) $corrections()->whereNotNull('merchant_refund_id')->whereIn('state', ['pending', 'issued'])
            ->where(fn (Builder $q) => $q->where('merchant_payment_id', $final->merchant_payment_id)
                ->orWhereIn('merchant_payment_id', $corrections()->whereNull('merchant_refund_id')->where('state', 'issued')->select('merchant_payment_id')))
            ->sum('gross_minor');

        return new SettledFinalInvoice(
            Money::of((int) $final->gross_minor, $currency),
            Money::of($increased, $currency),
            Money::of($decreased, $currency),
            $corrections()->exists(),
        );
    }

    /**
     * The increasing correction a balance payment added to a settling final invoice (v1.38.1);
     * null for any other payment. A refund of that balance builds on it (#181 review).
     */
    private function increaseOf(string $paymentId, object $final): ?object
    {
        if ((string) $final->merchant_payment_id === $paymentId) {
            return null;
        }

        return $this->documents()->where('merchant_payment_id', $paymentId)->where('parent_document_id', $final->id)
            ->where('kind', MerchantFiscalKind::Correction->value)->whereNull('merchant_refund_id')->first();
    }

    /**
     * The final invoices that settled a deposit of this booking (same merchant, guest, external
     * reference and currency) and still stand — no storno row of any state on them — row-locked.
     * The storno check runs after the lock, as its own statement: a storno committed while this
     * waited is seen. A failed or abandoned storno is not dead: `requeue()` and `reopen()` put it
     * back, and a storno over a corrected invoice would break the V7b rule (#181 review). The
     * second list names the finals excluded by a storno that has not issued: a person is told.
     *
     * @return array{0: list<object>, 1: list<string>}
     */
    private function settlingFinals(MerchantPaymentView $balance): array
    {
        $deposits = [];

        foreach ($this->payments->page($balance->merchantId, $balance->externalRef, $balance->customerId, null, 200)->payments as $candidate) {
            if ($candidate->purpose === MerchantPaymentPurpose::Deposit && $candidate->amount->currency->code === $balance->amount->currency->code
                && in_array($candidate->status, self::SETTLED, true)) {
                $deposits[] = $candidate->id;
            }
        }

        if ($deposits === []) {
            return [[], []];
        }

        $finals = $this->documents()->where('kind', MerchantFiscalKind::FinalInvoice->value)->where('settles_deposit', true)
            ->whereIn('merchant_payment_id', $deposits)->orderBy('created_at')->lockForUpdate()->get()->all();

        $standing = [];
        $behindUnissued = [];

        foreach ($finals as $final) {
            $storno = $this->documents()->where('parent_document_id', $final->id)->where('kind', MerchantFiscalKind::Storno->value)->value('state');

            if ($storno === null) {
                $standing[] = $final;
            } elseif ((string) $storno !== 'issued') {
                $behindUnissued[] = (string) $final->id;
            }
        }

        return [$standing, $behindUnissued];
    }

    /** A balance paid after the settlement: the correction that adds it to the final invoice. */
    private function insertIncrease(MerchantPaymentView $payment, object $final): string
    {
        $descriptions = (array) Config::get('ventpay.invoicing.merchant.line_descriptions', []);

        return $this->insert([
            'merchant_id' => $payment->merchantId,
            'merchant_payment_id' => $payment->id,
            'customer_id' => $payment->customerId,
            'kind' => MerchantFiscalKind::Correction->value,
            'state' => 'pending',
            'parent_document_id' => (string) $final->id,
            'currency' => $payment->amount->currency->code,
            // The payment's gross, as paid: no arithmetic, the one rounding is its own net/VAT split.
            'gross_minor' => $payment->amount->amountMinor,
            'line_description' => (string) ($descriptions['balance'] ?? 'Szolgáltatás'),
            'fulfilment_date' => $this->day($payment->succeededAt),
        ]);
    }

    private function insertReversal(string $refundId, Money $refunded, MerchantPaymentView $payment, object $parent): string
    {
        if ((bool) ($parent->settles_deposit ?? false)) {
            $settlement = $this->lockedSettlement($parent);
            // A balance's refund: the final invoice carries that balance's increase, so it is
            // corrected by definition — never stornoed. The deposit's refund: full → storno,
            // partial → correction, never a storno once corrected — measured on what stands.
            $kind = $this->increaseOf($payment->id, $parent) !== null ? MerchantFiscalKind::Correction : $settlement->kindForRefund($refunded);
        } else {
            $alreadyCorrected = $this->documents()->where('parent_document_id', $parent->id)->where('kind', 'correction')->exists();
            $kind = MerchantFiscalKind::forRefund($payment->amount, $refunded, $alreadyCorrected);
        }

        $gross = $kind === MerchantFiscalKind::Storno ? Money::of((int) $parent->gross_minor, $refunded->currency) : $refunded;
        $reason = (string) Config::get('ventpay.invoicing.merchant.reversal_reason', 'Visszatérítés a vendég részére');

        return $this->insert([
            'merchant_id' => $payment->merchantId,
            'merchant_payment_id' => $payment->id,
            'merchant_refund_id' => $refundId,
            'customer_id' => $payment->customerId,
            'kind' => $kind->value,
            'state' => 'pending',
            'parent_document_id' => (string) $parent->id,
            'currency' => $gross->currency->code,
            'gross_minor' => $gross->amountMinor,
            'line_description' => $reason,
            'fulfilment_date' => $this->day(null),
        ]);
    }

    /**
     * @param  array<string, mixed>  $row
     */
    private function insert(array $row): string
    {
        $id = (string) Str::uuid();
        $now = Date::now();

        $this->documents()->insert($row + [
            'id' => $id,
            'tenant_id' => $this->tenants->id(),
            'livemode' => $this->tenants->mode()->isLive(),
            'attempts' => 0,
            'created_at' => $now,
            'updated_at' => $now,
        ]);

        $this->audit->record(
            action: 'merchant_fiscal_document.opened',
            resourceType: 'merchant_fiscal_document',
            resourceId: $id,
            actor: $this->actors->actor(),
            changes: ['kind' => $row['kind'], 'merchant_payment_id' => $row['merchant_payment_id']],
        );

        return $id;
    }

    /**
     * Everything that must hold before the provider is asked, in the order the
     * merchant can fix it: the account, the world's guard, the guest, the tax.
     *
     * @return array{0: Invoicer, 1: callable(): FiscalDocumentResult, 2: callable(): ?FiscalDocumentResult}
     *
     * @throws MerchantIssuanceRefused
     */
    private function prepare(object $doc): array
    {
        $account = $this->documentsAccount((string) $doc->merchant_id);
        $invoicer = $this->invoicerFor($doc, $account);
        $kind = MerchantFiscalKind::from((string) $doc->kind);

        $parent = $doc->parent_document_id === null ? null : $this->documents()->where('id', $doc->parent_document_id)->first();
        $advance = $doc->advance_document_id === null ? null : $this->documents()->where('id', $doc->advance_document_id)->first();

        // A refund of a balance added to a settling final invoice builds on that balance's increase
        // as well (#181 review): it never goes out before the increase did.
        $increase = $kind === MerchantFiscalKind::Correction && $doc->merchant_refund_id !== null && $parent !== null && (bool) ($parent->settles_deposit ?? false)
            ? $this->increaseOf((string) $doc->merchant_payment_id, $parent) : null;

        foreach ([$parent, $advance, $increase] as $dependency) {
            if ($dependency !== null) {
                $this->assertDependencyIssued($doc, $dependency);
            }
        }

        if ($kind === MerchantFiscalKind::Correction && $doc->merchant_refund_id !== null && $parent !== null && (bool) ($parent->settles_deposit ?? false)) {
            $this->assertFloorHolds($doc, $parent);
        }

        $settings = (array) json_decode((string) $account->settings, true);
        $reference = (string) $doc->id;

        if ($kind === MerchantFiscalKind::Storno) {
            if ($this->documents()->where('parent_document_id', $parent->id)->where('kind', MerchantFiscalKind::Correction->value)
                ->whereIn('state', ['pending', 'issued'])->exists()) {
                // Defence in depth (#181 review): a storno cancels the WHOLE document, and a correction
                // on it would then come off (or on) twice. Never sent; a person decides.
                $this->alarm('merchant_invoice.storno_held_over_correction', (string) $doc->id, [
                    'merchant_fiscal_document_id' => (string) $doc->id,
                    'parent_document_id' => (string) $parent->id,
                ]);

                throw new MerchantIssuanceRefused(MerchantFiscalFailure::Unavailable, 'the document to cancel carries a correction');
            }

            // A storno states what the document it cancels states.
            $this->documents()->where('id', $doc->id)->update([
                'net_minor' => $parent->net_minor, 'vat_minor' => $parent->vat_minor,
                'rate_bps' => $parent->rate_bps, 'tax_rate_id' => $parent->tax_rate_id, 'updated_at' => Date::now(),
            ]);
            $request = new StornoRequest(number: (string) $parent->number, reason: (string) $doc->line_description, documentReference: $reference, idempotencyKey: $reference);

            return [$invoicer, fn () => $invoicer->storno($request), fn () => $invoicer->findByExternalKey($reference)];
        }

        $buyer = $this->buyerOf($doc, $parent);
        $treatment = $parent !== null ? $this->treatmentOf($parent) : $this->treatmentFor($doc, $account);
        $amounts = $this->amountsFor($doc, $treatment);
        $note = $treatment->isExempt() ? $this->exemptNote() : null;

        $this->documents()->where('id', $doc->id)->update([
            'net_minor' => $amounts->net->amountMinor,
            'vat_minor' => $amounts->vat->amountMinor,
            'rate_bps' => $treatment->rateBps,
            'tax_rate_id' => $treatment->taxRateId,
            'buyer' => json_encode($buyer->toArray(), JSON_THROW_ON_ERROR),
            'updated_at' => Date::now(),
        ]);

        $party = new FiscalParty($buyer->name, $buyer->postalCode, $buyer->city, $buyer->street, $buyer->country, $buyer->taxNumber, $buyer->euVatNumber, $buyer->email);
        $date = (string) Str::before((string) $doc->fulfilment_date, ' ');
        $exchangeRate = $this->exchangeRates->for($amounts->vat, $date, $doc->fx_rate_id === null ? null : (string) $doc->fx_rate_id);

        if ($exchangeRate !== null) {
            $this->documents()->where('id', $doc->id)->update(['fx_rate_id' => $exchangeRate->rateId]);
        }

        $method = (string) Config::get('ventpay.invoicing.szamlazz.payment_method', 'Bankkártya');
        $language = (string) ($settings['language'] ?? 'hu');
        $prefix = $this->prefix($settings);

        if ($kind === MerchantFiscalKind::Correction) {
            $request = new CorrectionRequest(
                number: (string) $parent->number, reason: (string) $doc->line_description, amounts: $amounts, buyer: $party,
                fulfilmentDate: $date, dueDate: $date, paymentMethod: $method, language: $language,
                documentReference: $reference, idempotencyKey: $reference, taxReference: $note, numberPrefix: $prefix,
                // A correction that answers a payment, not a refund, adds (v1.38.1).
                increases: $doc->merchant_refund_id === null,
                exchangeRate: $exchangeRate,
            );

            return [$invoicer, fn () => $invoicer->correct($request), fn () => $invoicer->findByReference($reference)];
        }

        $request = new IssueInvoiceRequest(
            documentReference: $reference, buyer: $party, amounts: $amounts, fulfilmentDate: $date, dueDate: $date,
            paymentMethod: $method, language: $language, idempotencyKey: $reference, taxReference: $note,
            lineDescription: (string) $doc->line_description,
            role: match ($kind) {
                MerchantFiscalKind::AdvanceInvoice => InvoiceRole::Advance,
                MerchantFiscalKind::FinalInvoice => InvoiceRole::Final,
                default => InvoiceRole::Standard,
            },
            advanceNumber: $advance === null ? null : (string) $advance->number,
            numberPrefix: $prefix,
            sendEmail: (bool) ($settings['send_email'] ?? false),
            paid: true,
            exchangeRate: $exchangeRate,
        );

        return [$invoicer, fn () => $invoicer->issue($request), fn () => $invoicer->findByReference($reference)];
    }

    private function documentsAccount(string $merchantId): object
    {
        return $this->database->connection()->table('merchant_invoicer_accounts')->where('merchant_id', $merchantId)->first()
            ?? throw new MerchantIssuanceRefused(MerchantFiscalFailure::NotConfigured);
    }

    private function invoicerFor(object $doc, object $account): Invoicer
    {
        $key = $this->container->make(MerchantKeyReader::class)->open($account, (string) $doc->merchant_id);

        // A key that cannot be opened is one the merchant must give again.
        if ($key === null) {
            throw new MerchantIssuanceRefused(MerchantFiscalFailure::NotConfigured);
        }

        try {
            return $this->container->make(MerchantInvoicerAdapters::class)->for($key);
        } catch (MerchantKeyNotForTestWorld) {
            throw new MerchantIssuanceRefused(MerchantFiscalFailure::KeyNotTestAccount);
        } catch (InvoicingMerchantNotLive) {
            // The switch is a human decision; the document waits for it as an outage.
            throw new MerchantIssuanceRefused(MerchantFiscalFailure::Unavailable, 'INVOICING_MERCHANT_LIVE is off');
        }
    }

    /**
     * The last word before a decrease of a settling final invoice is sent: what the tax authority
     * has of the final invoice (its gross and its ISSUED corrections) must not go below zero.
     * If it would, the document waits — as for a dependency, no attempt consumed — and a person
     * sees it pending.
     */
    private function assertFloorHolds(object $doc, object $final): void
    {
        $issued = fn (): Builder => $this->documents()->where('parent_document_id', $final->id)->where('kind', MerchantFiscalKind::Correction->value)->where('state', 'issued');
        $standing = (int) $final->gross_minor
            + (int) $issued()->whereNull('merchant_refund_id')->sum('gross_minor')
            - (int) $issued()->whereNotNull('merchant_refund_id')->sum('gross_minor');

        if ($standing - (int) $doc->gross_minor < 0) {
            Log::warning('A decreasing correction would take a settling final invoice below zero; it waits.', [
                'merchant_fiscal_document_id' => (string) $doc->id,
                'final_invoice_id' => (string) $final->id,
            ]);
            // Once per document, not once per sweep (#181 review): it waits for a person.
            $this->alarm('merchant_invoice.correction_held_below_zero', (string) $doc->id, [
                'merchant_fiscal_document_id' => (string) $doc->id,
                'final_invoice_id' => (string) $final->id,
            ]);

            throw new MerchantIssuanceRefused(MerchantFiscalFailure::Unavailable, 'the final invoice would go below zero');
        }
    }

    private function assertDependencyIssued(object $doc, object $dependency): void
    {
        $state = (string) $dependency->state;

        if ($state === 'issued') {
            return;
        }

        if ($state === 'pending') {
            throw new MerchantIssuanceRefused(MerchantFiscalFailure::Unavailable, 'waiting for the document this one builds on');
        }

        // The document it builds on never issued; the cause is the same.
        throw new MerchantIssuanceRefused(MerchantFiscalFailure::from((string) ($dependency->last_error_code ?? 'invoicer_rejected')), inherited: true);
    }

    private function buyerOf(object $doc, ?object $parent): MerchantBuyer
    {
        $snapshot = $parent->buyer ?? $doc->buyer;

        if ($snapshot === null) {
            $row = $this->database->connection()->table('merchant_fiscal_buyers')
                ->where('merchant_id', $doc->merchant_id)->where('customer_id', $doc->customer_id)->first();

            $snapshot = $row === null ? null : json_encode([
                'name' => $row->name, 'country' => $row->country, 'postal_code' => $row->postal_code, 'city' => $row->city,
                'street' => $row->street, 'tax_number' => $row->tax_number, 'eu_vat_number' => $row->eu_vat_number, 'email' => $row->email,
            ], JSON_THROW_ON_ERROR);
        }

        if ($snapshot === null) {
            throw new MerchantIssuanceRefused(MerchantFiscalFailure::BuyerDataMissing);
        }

        $buyer = (array) json_decode((string) $snapshot, true);

        return new MerchantBuyer(
            name: (string) $buyer['name'], country: (string) $buyer['country'], postalCode: (string) $buyer['postal_code'],
            city: (string) $buyer['city'], street: (string) $buyer['street'],
            taxNumber: $buyer['tax_number'] ?? null, euVatNumber: $buyer['eu_vat_number'] ?? null, email: $buyer['email'] ?? null,
        );
    }

    private function treatmentFor(object $doc, object $account): MerchantTaxTreatment
    {
        if ((string) $account->vat_status === MerchantVatStatus::SubjectExempt->value) {
            // A document without the legally required text is not issued.
            $this->exemptNote();

            return MerchantTaxTreatment::subjectExempt();
        }

        $merchant = $this->merchants->find((string) $doc->merchant_id);
        $country = $merchant === null ? '' : strtoupper($merchant->country);

        // The table decides which kinds exist and what they are on the day of
        // supply — not this code (11th prohibition).
        $rate = $country === '' ? null : $this->taxRates->inForce($country, (string) $account->default_vat_rate_code, (string) Str::before((string) $doc->fulfilment_date, ' '));

        if ($rate === null) {
            throw new MerchantIssuanceRefused(MerchantFiscalFailure::TaxProfileIncomplete, 'no rate in force for the merchant\'s rate code');
        }

        return MerchantTaxTreatment::rated($rate->rateBps, $rate->id);
    }

    private function treatmentOf(object $parent): MerchantTaxTreatment
    {
        if ($parent->rate_bps === null) {
            $this->exemptNote();

            return MerchantTaxTreatment::subjectExempt();
        }

        return MerchantTaxTreatment::rated((int) $parent->rate_bps, (string) $parent->tax_rate_id);
    }

    private function exemptNote(): string
    {
        $note = trim((string) Config::get('ventpay.invoicing.merchant.subject_exempt_note', ''));

        return $note !== '' ? $note : throw new MerchantIssuanceRefused(MerchantFiscalFailure::TaxProfileIncomplete, 'no text is configured for an alanyi adómentes document');
    }

    private function amountsFor(object $doc, MerchantTaxTreatment $treatment): FiscalAmounts
    {
        try {
            return $treatment->amountsFor(Money::of((int) $doc->gross_minor, $this->currencies->get((string) $doc->currency)));
        } catch (\InvalidArgumentException) {
            throw new MerchantIssuanceRefused(MerchantFiscalFailure::TaxProfileIncomplete, 'the rate cannot be stated');
        }
    }

    /**
     * @param  array<string, mixed>  $settings
     */
    private function prefix(array $settings): ?string
    {
        $prefix = $settings['invoice_prefix'] ?? null;

        return is_string($prefix) && trim($prefix) !== '' ? trim($prefix) : null;
    }

    private function failureFor(InvoicerRejected $e): MerchantFiscalFailure
    {
        // Only codes the operator has confirmed in a sandbox are mapped
        // (HUMAN-QUEUE #3): an unconfirmed one stays the generic refusal.
        return match (true) {
            in_array($e->errorCode, array_map('strval', (array) Config::get('ventpay.invoicing.merchant.agent_api_not_in_plan_codes', [])), true) => MerchantFiscalFailure::AgentApiNotInPlan,
            in_array($e->errorCode, array_map('strval', (array) Config::get('ventpay.invoicing.merchant.key_invalid_codes', [])), true) => MerchantFiscalFailure::KeyInvalid,
            default => MerchantFiscalFailure::Rejected,
        };
    }

    /**
     * Longer than the worst attempt (a query-back and a send, each up to the adapter's
     * timeout plus its connect timeout): a slow attempt must not read as a dead worker.
     */
    private function leaseSeconds(): int
    {
        return (int) Config::get('ventpay.invoicing.merchant.claim_lease_seconds', 150);
    }

    /**
     * The claim: the attempt counter and a token only this worker holds.
     *
     * @return string|null the token, or null when another worker holds the document
     */
    private function claim(string $id, int $from): ?string
    {
        $now = Date::now();
        $lease = $now->copy()->subSeconds($this->leaseSeconds());
        $token = (string) Str::uuid();

        $won = $this->documents()
            ->where('id', $id)
            ->where('state', 'pending')
            ->where('attempts', $from)
            ->where(fn (Builder $q) => $q->whereNull('claimed_at')->orWhere('claimed_at', '<=', $lease))
            ->update(['attempts' => $from + 1, 'claimed_at' => $now, 'claim_token' => $token, 'updated_at' => $now]) === 1;

        return $won ? $token : null;
    }

    /**
     * Re-asserted immediately before the send (and after the query-back, which may have
     * taken a minute): 0 rows means the lease lapsed and another worker owns the document
     * — nothing is sent. It also renews the lease for the send itself.
     */
    private function stillMine(string $id, string $token): bool
    {
        return $this->documents()->where('id', $id)->where('state', 'pending')->where('claim_token', $token)
            ->update(['claimed_at' => Date::now()]) === 1;
    }

    private function release(string $id, int $attempt): void
    {
        $this->documents()->where('id', $id)->where('state', 'pending')->update(['claimed_at' => null, 'attempts' => $attempt, 'updated_at' => Date::now()]);
    }

    /**
     * A refusal known before sending: waiting is not an attempt; the rest is
     * final until somebody fixes the cause.
     */
    private function settleRefusal(object $doc, int $attempt, MerchantIssuanceRefused $e): void
    {
        if ($e->failure === MerchantFiscalFailure::Unavailable) {
            // Waiting for another document, or for a switch only a person flips
            // (INVOICING_MERCHANT_LIVE): no attempt was made, none is consumed.
            $this->documents()->where('id', $doc->id)->where('state', 'pending')->update([
                'claimed_at' => null,
                'attempts' => $attempt - 1,
                'next_attempt_at' => Date::now()->addSeconds((new RetrySchedule)->secondsBefore(1)),
                'updated_at' => Date::now(),
            ]);

            return;
        }

        $this->fail($doc, $attempt, $e->failure, 'failed', $e->inherited);
    }

    private function retryOrAbandon(object $doc, int $attempt, InvoicerUnavailable|RequestNotBuildable $e): void
    {
        $exhausted = $attempt >= (int) Config::get('ventpay.invoicing.max_attempts', 8);

        if ($exhausted) {
            $this->fail($doc, $attempt, MerchantFiscalFailure::Unavailable, 'abandoned');

            Log::error('A merchant fiscal document was abandoned after repeated failures.', [
                'merchant_fiscal_document_id' => (string) $doc->id,
                'attempts' => $attempt,
                'reason' => SafeReason::of($e),
            ]);

            return;
        }

        $this->documents()->where('id', $doc->id)->where('state', 'pending')->update([
            'claimed_at' => null,
            'next_attempt_at' => Date::now()->addSeconds((new RetrySchedule)->secondsBefore($attempt)),
            'last_error_code' => null,
            'updated_at' => Date::now(),
        ]);
    }

    private function fail(object $doc, int $attempt, MerchantFiscalFailure $failure, string $state = 'failed', bool $inherited = false): void
    {
        $this->database->connection()->transaction(function () use ($doc, $attempt, $failure, $state, $inherited): void {
            $moved = $this->documents()->where('id', $doc->id)->where('state', 'pending')->update([
                'state' => $state,
                'last_error_code' => $failure->value,
                'inherited_failure' => $inherited,
                'attempts' => max($attempt, (int) $doc->attempts),
                'claimed_at' => null,
                'next_attempt_at' => null,
                'updated_at' => Date::now(),
            ]);

            if ($moved === 1) {
                $this->announceFailure($doc, $attempt, $failure, $state);
            }
        });
    }

    private function announceFailure(object $doc, int $attempt, MerchantFiscalFailure $failure, string $state): void
    {
        $this->audit->record(
            action: 'merchant_fiscal_document.failed',
            resourceType: 'merchant_fiscal_document',
            resourceId: (string) $doc->id,
            actor: $this->actors->actor(),
            changes: ['error_code' => $failure->value, 'state' => $state, 'attempts' => $attempt],
        );

        // Once per failure — a document put back and failed again is a new one.
        $this->outbox->recordOnce(
            new OutboxEvent('merchant_invoice.failed', $this->eventBase($doc) + [
                'error_code' => $failure->value,
                'retryable' => $failure->retryable(),
            ]),
            'merchant_invoice.failed:'.$doc->id.':'.$attempt.':'.Str::lower($state),
        );
    }

    private function recordIssued(object $doc, int $attempt, FiscalDocumentResult $result): void
    {
        $now = Date::now();
        $years = (int) Config::get('ventpay.retention.merchant_fiscal_years', 10);

        $this->database->connection()->transaction(function () use ($doc, $attempt, $result, $now, $years): void {
            $recorded = $this->documents()->where('id', $doc->id)->where('state', 'pending')->update([
                'state' => 'issued',
                'number' => $result->number,
                'external_id' => $result->externalId,
                'nav_status' => $result->navStatus,
                'issued_at' => $now,
                'retain_until' => $now->copy()->addYears($years)->toDateString(),
                'attempts' => max($attempt, (int) $doc->attempts),
                'claimed_at' => null,
                'next_attempt_at' => null,
                'last_error_code' => null,
                'updated_at' => $now,
            ]);

            if ($recorded === 0) {
                // A number came back for a row that is no longer pending: a real
                // document exists that this row does not own. Ids only, never the buyer.
                Log::error('A fiscal number came back for a merchant document that is not pending; an invoice exists that this row does not know.', [
                    'merchant_fiscal_document_id' => (string) $doc->id,
                    'number_received' => $result->number,
                ]);

                return;
            }

            $this->audit->record(
                action: 'merchant_fiscal_document.issued',
                resourceType: 'merchant_fiscal_document',
                resourceId: (string) $doc->id,
                actor: $this->actors->actor(),
                changes: ['kind' => (string) $doc->kind, 'number' => $result->number, 'nav_status' => $result->navStatus, 'attempts' => $attempt],
            );

            $this->outbox->recordOnce(
                new OutboxEvent('merchant_invoice.issued', $this->eventBase($doc) + ['number' => $result->number]),
                'merchant_invoice.issued:'.$doc->id,
            );
        });
    }

    /**
     * The scalars every `merchant_invoice.*` event carries (the published
     * list orders them): ids, kind, the consumer's own references. No buyer.
     *
     * @return array<string, mixed>
     */
    private function eventBase(object $doc): array
    {
        $payment = $this->payments->find((string) $doc->merchant_payment_id);
        $merchant = $this->merchants->find((string) $doc->merchant_id);
        $customerRef = $this->customers->externalRefOf((string) $doc->customer_id);

        return [
            'merchant_fiscal_document_id' => (string) $doc->id,
            'merchant_payment_id' => (string) $doc->merchant_payment_id,
            'merchant_id' => (string) $doc->merchant_id,
            'kind' => (string) $doc->kind,
            'external_ref' => $payment?->externalRef,
            'merchant_ref' => $merchant?->externalRef,
            'customer_ref' => is_string($customerRef) ? $customerRef : null,
        ];
    }

    /**
     * The PDF into the DocumentArchive (ventVault, once it lives: no second
     * storage path). The document is issued whether or not this works; the
     * sweeper asks again.
     */
    private function archive(?object $doc, ?Invoicer $invoicer = null): void
    {
        if ($doc === null || $doc->external_id === null || $doc->pdf_reference !== null) {
            return;
        }

        try {
            $invoicer ??= $this->invoicerFor($doc, $this->documentsAccount((string) $doc->merchant_id));
            $reference = $this->container->make(DocumentArchive::class)->store((string) $doc->id, $invoicer->fetchPdf((string) $doc->external_id));
        } catch (Throwable $e) {
            Log::warning('A merchant invoice PDF could not be archived; the document is issued regardless.', [
                'merchant_fiscal_document_id' => (string) $doc->id,
                'exception' => $e::class,
            ]);
            $this->documents()->where('id', $doc->id)->update([
                'last_archive_error' => Str::limit($e::class, 190, ''),
                'updated_at' => Date::now(),
            ]);

            return;
        }

        $this->documents()->where('id', $doc->id)->update(['pdf_reference' => $reference, 'last_archive_error' => null, 'updated_at' => Date::now()]);
    }

    private function day(?DateTimeInterface $at): string
    {
        return Carbon::instance($at ?? Date::now())->setTimezone($this->tenantRecords->timezone())->toDateString();
    }

    /**
     * An outbox alarm (`ventpay.outbox.alarms`: the log, the admin bell; `alerts.mail_alarms`: the
     * operator mail) — once per thing it is about. Ids only. Not a published event.
     *
     * @param  array<string, string>  $payload
     */
    private function alarm(string $name, string $about, array $payload): void
    {
        $this->outbox->recordOnce(new OutboxEvent($name, $payload), $name.':'.$about);
    }

    private function documents(): Builder
    {
        return $this->database->connection()->table('merchant_fiscal_documents');
    }
}
