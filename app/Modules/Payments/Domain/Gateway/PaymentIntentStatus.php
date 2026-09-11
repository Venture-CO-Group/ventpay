<?php

declare(strict_types=1);

namespace App\Modules\Payments\Domain\Gateway;

/**
 * The gateway-agnostic payment state machine (specifikáció 12.2).
 *
 * A provider's own status names never reach the core: the adapter maps onto
 * these, and a consumer app that sees `stripe` anywhere has found a bug.
 */
enum PaymentIntentStatus: string
{
    case RequiresPaymentMethod = 'requires_payment_method';
    case RequiresConfirmation = 'requires_confirmation';
    case RequiresAction = 'requires_action';
    case Processing = 'processing';
    case Succeeded = 'succeeded';
    case Failed = 'failed';
    case Canceled = 'canceled';

    public function isFinal(): bool
    {
        return in_array($this, [self::Succeeded, self::Failed, self::Canceled], true);
    }
}
