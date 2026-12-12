<?php

declare(strict_types=1);

namespace App\Modules\Payments\Domain\Gateway;

/**
 * Where a charge on a merchant's account stands, in ventPay's words (Connect
 * V4b): an off-session charge as the provider answered it or reports it when
 * asked.
 */
enum MerchantIntentState: string
{
    /** The money is on its way, or the outcome is not final yet. */
    case Processing = 'processing';
    case Succeeded = 'succeeded';
    /**
     * The issuer wants the guest (`authentication_required`): the guest has
     * to come back on-session. Never retried silently (12.3).
     */
    case RequiresAction = 'requires_action';
    /** Refused; no money moved. */
    case Failed = 'failed';
    case Canceled = 'canceled';
}
