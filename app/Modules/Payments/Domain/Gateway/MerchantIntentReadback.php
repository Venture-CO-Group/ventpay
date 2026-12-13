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
        /**
         * The card the charge used, as the provider reports it when asked
         * (V6b): what lets ventPay tell a charge on a card it cloned onto the
         * merchant from the merchant's own traffic. Null when the provider
         * names none.
         */
        public ?string $paymentMethodReference = null,
        /**
         * The label ventPay put on a charge it made (its own payment id, in the
         * intent's metadata) — a LABEL, never a key: anyone with the merchant's
         * dashboard can write one, so it only ever names a payment ventPay itself
         * holds as in flight, and decides nothing else.
         */
        public ?string $paymentLabel = null,
        /**
         * V6b: the provider's own page for the challenge the issuer asked of the
         * guest (`requires_action` on a guest-present charge) — an https address
         * ventPay hides behind its own `/r/` link. Never in `/v1`.
         */
        public ?string $nextActionUrl = null,
    ) {}
}
