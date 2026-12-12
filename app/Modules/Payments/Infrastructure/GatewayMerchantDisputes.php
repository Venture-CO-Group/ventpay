<?php

declare(strict_types=1);

namespace App\Modules\Payments\Infrastructure;

use App\Modules\Payments\Domain\MerchantPayment\ForbiddenMerchantTransition;
use App\Modules\Payments\Domain\Gateway\GatewayFailure;
use App\Modules\Payments\Domain\Gateway\GatewayCallFailed;
use App\Modules\Payments\Domain\Contracts\ConnectGateway;
use App\Modules\Payments\Domain\Contracts\MerchantDisputes;
use App\Modules\Payments\Domain\Contracts\MerchantPayments;
use App\Modules\Payments\Domain\MerchantPayment\CheckoutSettlement;
use App\Modules\Payments\Domain\MerchantPayment\MerchantDisputeDraft;
use App\Modules\Payments\Domain\UnsupportedCapability;
use Illuminate\Support\Facades\Log;

/**
 * The dispute mirror's way in (Connect V4c). The webhook is only a trigger
 * (4. tiltás): the dispute is read back from the merchant's account, and it
 * is tied to a payment ONLY through the charge reference ventPay itself
 * stored — never the event's metadata (ADR 0012 11., B1).
 */
final readonly class GatewayMerchantDisputes implements MerchantDisputes
{
    public function __construct(
        private MerchantPayments $payments,
        private GatewayFactory $gateways,
    ) {}

    public function sync(string $provider, string $accountReference, string $disputeReference, bool $livemode): CheckoutSettlement
    {
        try {
            $read = $this->gatewayFor($provider)->retrieveMerchantDispute($accountReference, $disputeReference);
        } catch (GatewayCallFailed $failed) {
            if ($failed->failure === GatewayFailure::TemporarilyUnavailable) {
                throw $failed;
            }

            // The provider's own answer, and not one ventPay can record (an
            // unknown state, a refusal): failed once, with one alert —
            // never retried forever (review B2).
            Log::critical('A merchant dispute could not be read back in a state ventPay knows; the event fails.', [
                'provider' => $provider,
                'failure' => $failed->failure->value,
            ]);

            return CheckoutSettlement::Mismatch;
        }

        if ($read->accountReference !== $accountReference || $read->livemode !== $livemode) {
            Log::critical('A merchant dispute read back in another world or account; nothing recorded.', ['provider' => $provider]);

            return CheckoutSettlement::Mismatch;
        }

        $payment = $read->chargeReference === null ? null : $this->payments->findByCharge($provider, $accountReference, $read->chargeReference);

        if ($payment === null) {
            // A dispute on a charge ventPay never made: the merchant's own.
            return CheckoutSettlement::Unknown;
        }

        if (! $read->amount->currency->is($payment->amount->currency) || $read->amount->amountMinor > $payment->amount->amountMinor) {
            Log::critical('A merchant dispute cannot be the payment\'s: another currency or more than was paid; nothing recorded.', [
                'merchant_payment_id' => $payment->id,
            ]);

            return CheckoutSettlement::Mismatch;
        }

        try {
            $this->payments->recordDispute($payment->id, new MerchantDisputeDraft(
                amount: $read->amount,
                reason: $read->reason,
                status: $read->status,
                providerReference: $read->reference,
                evidenceDueBy: $read->evidenceDueBy,
                fundsWithdrawn: $read->fundsWithdrawn,
                inquiry: $read->inquiry,
            ));
        } catch (ForbiddenMerchantTransition $backwards) {
            // A closed dispute reopening, a chargeback turning back into an
            // inquiry: not a move the mirror makes. Failed, with one alert.
            Log::critical('A merchant dispute read back in a state it cannot move to; nothing recorded.', [
                'merchant_payment_id' => $payment->id,
            ]);

            return CheckoutSettlement::Mismatch;
        }

        return CheckoutSettlement::Settled;
    }

    private function gatewayFor(string $provider): ConnectGateway
    {
        $gateway = $this->gateways->make($provider);
        $gateway->capabilities()->require('connect');

        if (! $gateway instanceof ConnectGateway) {
            throw UnsupportedCapability::of('connect');
        }

        return $gateway;
    }
}
