<?php

declare(strict_types=1);

namespace App\Modules\Payments\Domain\Gateway;

use App\Modules\Platform\Domain\Money\Money;

/**
 * A charge on a merchant's account as the provider ANSWERED the call that
 * made it or reports it when asked (4th prohibition): never built from a
 * webhook payload.
 *
 * `accountReference` is the account ventPay asked on; `livemode` and
 * `amount` are the provider's own, so the caller can hold them against what
 * ventPay stored (ADR 0012 14., B1). `failure` is set only for `Failed` and
 * `RequiresAction`.
 */
final readonly class MerchantIntentReadback
{
    public function __construct(
        public string $reference,
        public string $accountReference,
        public bool $livemode,
        public MerchantIntentState $state,
        public Money $amount,
        public ?string $chargeReference,
        public ?GatewayFailure $failure,
    ) {}
}
