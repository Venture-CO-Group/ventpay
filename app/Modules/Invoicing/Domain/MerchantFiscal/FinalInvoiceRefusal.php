<?php

declare(strict_types=1);

namespace App\Modules\Invoicing\Domain\MerchantFiscal;

/**
 * Why a final invoice "after the appointment" (v1.35.0) is not opened: the
 * `/v1` problem type of each, and whether the request or the state is at fault.
 */
enum FinalInvoiceRefusal: string
{
    /** Only a deposit has an advance to deduct; a full prepayment already has its one invoice. */
    case NotADeposit = 'payment-not-deposit';
    /** The deposit did not succeed, or part or all of it was given back (what to deduct is the accountant's call, HUMAN-QUEUE #155 (4)). */
    case PaymentNotSucceeded = 'payment-not-succeeded';
    /** The advance invoice is not opened yet (its event has not arrived, or was lost: the reconciliation sweep opens it). */
    case AdvanceInvoiceMissing = 'advance-invoice-missing';
    /** The advance invoice failed: nothing was reported, so there is nothing to deduct. */
    case AdvanceInvoiceFailed = 'advance-invoice-failed';
    /** The advance is deducted already — by this endpoint or by a balance payment's final invoice. */
    case FinalInvoiceExists = 'final-invoice-exists';
    /** The booking has a balance payment: its invoice is the one that deducts the advance. */
    case BalancePaymentExists = 'balance-payment-exists';
    case InvoicerNotConfigured = 'merchant-invoicer-not-configured';
    /** The deposit has a refund (pending or done): what the final invoice deducts then is the accountant's question (HUMAN-QUEUE #155 (6)). */
    case DepositRefundExists = 'deposit-refund-exists';
    /** The service date lies after the merchant's today. */
    case ServiceDateInFuture = 'service-date-in-future';
    /** The service date lies before the advance invoice's fulfilment date. */
    case ServiceDateBeforeAdvance = 'service-date-before-advance';

    public function status(): int
    {
        return in_array($this, [self::ServiceDateInFuture, self::ServiceDateBeforeAdvance], true) ? 422 : 409;
    }
}
