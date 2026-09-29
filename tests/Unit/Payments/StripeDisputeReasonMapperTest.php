<?php

declare(strict_types=1);

use App\Modules\Payments\Domain\Gateway\DisputeReason;
use App\Modules\Payments\Infrastructure\Stripe\StripeDisputeReasonMapper;

/**
 * HUMAN-QUEUE #92 (a): `disputes.reason` was Stripe's own vocabulary,
 * unmapped — the same gap the payment failure codes already had one for
 * (`GatewayFailure`/`StripeErrorMapper`). This mapper is that seam for a
 * dispute's reason: it is the only place in the codebase that knows what
 * Stripe spells `product_not_received`.
 */
beforeEach(fn () => $this->mapper = new StripeDisputeReasonMapper);

it('minden dokumentált Stripe dispute-okot egy domain esethez rendel', function (string $stripe, DisputeReason $expected) {
    expect($this->mapper->map($stripe))->toBe($expected);
})->with([
    'fraudulent' => ['fraudulent', DisputeReason::Fraudulent],
    'duplicate' => ['duplicate', DisputeReason::Duplicate],
    'product_not_received' => ['product_not_received', DisputeReason::ProductNotReceived],
    'product_unacceptable' => ['product_unacceptable', DisputeReason::ProductUnacceptable],
    'subscription_canceled' => ['subscription_canceled', DisputeReason::SubscriptionCanceled],
    'unrecognized' => ['unrecognized', DisputeReason::Unrecognized],
    'credit_not_processed' => ['credit_not_processed', DisputeReason::CreditNotProcessed],
    'customer_initiated' => ['customer_initiated', DisputeReason::CustomerInitiated],
    'insufficient_funds' => ['insufficient_funds', DisputeReason::InsufficientFunds],
    'incorrect_account_details' => ['incorrect_account_details', DisputeReason::IncorrectAccountDetails],
    'bank_cannot_process' => ['bank_cannot_process', DisputeReason::BankCannotProcess],
    'debit_not_authorized' => ['debit_not_authorized', DisputeReason::DebitNotAuthorized],
    'check_returned' => ['check_returned', DisputeReason::CheckReturned],
    'general' => ['general', DisputeReason::General],
]);

it('egy ismeretlen vagy jövőbeli Stripe-kódot Other-re képez, nem dob és nem hagyja nyersen', function () {
    expect($this->mapper->map('some_future_reason_stripe_invents'))->toBe(DisputeReason::Other);
});

it('hiányzó reasonre is Other-t ad, sosem nullt — a hívó ne különböztessen "nincs ok" és "ismeretlen ok" között feleslegesen', function () {
    expect($this->mapper->map(null))->toBe(DisputeReason::Other);
});

it('a leképzés soha nem viszi tovább a szolgáltató szövegét — a 7. tiltás', function () {
    $reason = $this->mapper->map('product_not_received');

    expect($reason->value)->not->toContain('stripe')
        ->and(DisputeReason::tryFrom($reason->value))->toBe($reason);
});
