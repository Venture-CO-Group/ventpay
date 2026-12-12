<?php

declare(strict_types=1);

namespace App\Modules\Invoicing\Domain\MerchantFiscal;

/**
 * Why a merchant's document was not issued — the closed `/v1` list (ADR 0012 8.
 * (c)). What the merchant (or the operator) has to do, never a provider message
 * or code: those quote the request back, buyer's name included.
 */
enum MerchantFiscalFailure: string
{
    case NotConfigured = 'invoicer_not_configured';
    case KeyInvalid = 'invoicer_key_invalid';
    case AgentApiNotInPlan = 'invoicer_agent_api_not_in_plan';
    case Rejected = 'invoicer_rejected';
    case Unavailable = 'invoicer_unavailable';
    /** The test world met a key that is not a declared test account's (the guard). */
    case KeyNotTestAccount = 'invoicer_key_not_test_account';
    case BuyerDataMissing = 'buyer_data_missing';
    /** Subject-exempt without the configured text, or no rate in force in the table. */
    case TaxProfileIncomplete = 'tax_profile_incomplete';
    /** More than one open advance for the booking: which one a final invoice deducts is not ours to guess. */
    case AdvanceAmbiguous = 'advance_invoice_ambiguous';

    /** Whether fixing the cause (and asking again) is expected to work. */
    public function retryable(): bool
    {
        return ! in_array($this, [self::Rejected, self::AdvanceAmbiguous], true);
    }

    /**
     * The codes a merchant's own fix of the invoicer account clears — what
     * saving the account (or a passed test) puts back in the queue.
     *
     * @return list<string>
     */
    public static function clearedByAccountFix(): array
    {
        return [
            self::NotConfigured->value, self::KeyInvalid->value, self::AgentApiNotInPlan->value,
            self::KeyNotTestAccount->value, self::TaxProfileIncomplete->value,
        ];
    }
}
