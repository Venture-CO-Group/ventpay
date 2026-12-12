<?php

declare(strict_types=1);

namespace App\Modules\Payments\Domain\Gateway;

use App\Modules\Platform\Domain\Money\Money;

/**
 * A merchant checkout as the provider reports it when ASKED (4th
 * prohibition): never built from a webhook payload.
 *
 * `accountReference` is the account ventPay ASKED on (the read is made as that
 * account), not a value the provider asserted; `livemode` and `amount` are the
 * provider's own, so the caller can hold them against what ventPay stored
 * (ADR 0012 14., B1). `amount` is the total the guest was asked for.
 *
 * `savedCard` is set only when the provider confirms the card was kept for
 * off-session use; `shownMandateText` is the text the hosted page carried, as
 * read back — the confirmation the mandate is recorded from (12.3).
 */
final readonly class MerchantCheckoutReadback
{
    public function __construct(
        public string $reference,
        public string $accountReference,
        public bool $livemode,
        public MerchantCheckoutState $state,
        public Money $amount,
        public ?string $intentReference,
        public ?string $chargeReference,
        public ?string $customerReference,
        public ?ConfirmedSetup $savedCard,
        public ?string $shownMandateText,
        public ?GatewayFailure $failure,
    ) {}
}
