<?php

declare(strict_types=1);

namespace App\Modules\Invoicing\Domain\MerchantFiscal;

use App\Modules\Platform\Domain\Money\Money;
use InvalidArgumentException;

/**
 * What a merchant's fiscal document is (ADR 0012 8. (a), HUMAN-QUEUE #152,
 * owner decision 2026-12-12): an advance invoice at the deposit, a final
 * invoice at the balance (deducting the advance), one invoice for a full
 * prepayment or a missed-appointment fee, and the storno / correction a refund
 * calls for — advance invoices included.
 */
enum MerchantFiscalKind: string
{
    case AdvanceInvoice = 'advance_invoice';
    case FinalInvoice = 'final_invoice';
    case Invoice = 'invoice';
    case Storno = 'storno';
    case Correction = 'correction';

    /** The kinds a payment itself calls for — at most one of them per payment. */
    public function isPrimary(): bool
    {
        return in_array($this, [self::AdvanceInvoice, self::FinalInvoice, self::Invoice], true);
    }

    /**
     * @param  string  $purpose  a `MerchantPaymentPurpose` value
     * @param  bool  $hasOpenAdvance  an advance invoice of the same booking that no final invoice has deducted yet
     */
    public static function forPurpose(string $purpose, bool $hasOpenAdvance): self
    {
        return match ($purpose) {
            'deposit' => self::AdvanceInvoice,
            // Nothing to deduct: one ordinary invoice, not a "final" one that finals nothing.
            'balance' => $hasOpenAdvance ? self::FinalInvoice : self::Invoice,
            // `full`: a full prepayment is ONE invoice. `pass`: the fee for a missed appointment is the
            // consideration for the service, an ordinary invoice line at the merchant's rate (decision (c)).
            default => self::Invoice,
        };
    }

    /**
     * Full → storno, partial → correction (the existing 13.3 rule, also for
     * advance invoices: decision (b)). What is left of an invoice that has
     * been corrected already is corrected again, never stornoed: a storno
     * cancels the whole document and the earlier correction would come off
     * twice.
     */
    public static function forRefund(Money $invoiced, Money $refunded, bool $alreadyCorrected): self
    {
        if ($invoiced->currency->code !== $refunded->currency->code) {
            throw new InvalidArgumentException('A refund and the invoice it corrects are in the same currency.');
        }

        if ($refunded->amountMinor <= 0) {
            throw new InvalidArgumentException('A refund of nothing needs no document.');
        }

        if ($refunded->amountMinor > $invoiced->amountMinor) {
            throw new InvalidArgumentException('A refund cannot exceed the invoice it corrects.');
        }

        return $refunded->amountMinor === $invoiced->amountMinor && ! $alreadyCorrected
            ? self::Storno
            : self::Correction;
    }
}
