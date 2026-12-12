<?php

declare(strict_types=1);

namespace App\Modules\Invoicing\Domain\MerchantInvoicer;

use App\Modules\Platform\Domain\ConnectionOutcome;

/**
 * What the merchant has to do (ADR 0012 8. (c)) — the closed `/v1` list. No
 * provider message, no provider code: those quote requests back.
 */
enum MerchantInvoicerErrorCode: string
{
    case NotConfigured = 'invoicer_not_configured';
    case KeyInvalid = 'invoicer_key_invalid';
    case AgentApiNotInPlan = 'invoicer_agent_api_not_in_plan';
    case Rejected = 'invoicer_rejected';
    case Unavailable = 'invoicer_unavailable';

    /** Null for a passed test. */
    public static function fromOutcome(ConnectionOutcome $outcome): ?self
    {
        return match ($outcome) {
            ConnectionOutcome::Ok => null,
            ConnectionOutcome::AuthFailed => self::KeyInvalid,
            ConnectionOutcome::Unavailable => self::Unavailable,
            ConnectionOutcome::NotConfigured => self::NotConfigured,
            ConnectionOutcome::Stale => self::Rejected,
        };
    }
}
