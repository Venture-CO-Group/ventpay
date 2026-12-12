<?php

declare(strict_types=1);

namespace App\Modules\Payments\Infrastructure;

use App\Modules\Payments\Domain\Contracts\ActionLinks;
use App\Modules\Payments\Domain\Contracts\ConnectGateway;
use App\Modules\Payments\Domain\Contracts\MerchantCheckouts;
use App\Modules\Payments\Domain\Contracts\MerchantPayments;
use App\Modules\Payments\Domain\Contracts\Merchants;
use App\Modules\Payments\Domain\Gateway\MerchantCheckoutRequest;
use App\Modules\Payments\Domain\Merchant\ConnectNotLive;
use App\Modules\Payments\Domain\MerchantPayment\CheckoutSettlement;
use App\Modules\Payments\Domain\MerchantPayment\MerchantCannotCharge;
use App\Modules\Payments\Domain\MerchantPayment\MerchantCheckoutStart;
use App\Modules\Payments\Domain\MerchantPayment\MerchantPaymentDraft;
use App\Modules\Payments\Domain\MerchantPayment\MerchantPaymentNotFound;
use App\Modules\Payments\Domain\MerchantPayment\MerchantPaymentStatus;
use App\Modules\Payments\Domain\MerchantPayment\PlatformFeeSchedule;
use App\Modules\Payments\Domain\MerchantPayment\StartedMerchantCheckout;
use App\Modules\Payments\Domain\UnsupportedCapability;
use App\Modules\Platform\Domain\Contracts\TenantContext;
use Illuminate\Contracts\Config\Repository;
use Illuminate\Database\DatabaseManager;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Connect V4a: the guest's on-session payment to a merchant through the
 * provider's hosted checkout on the merchant's own account (ADR 0012 2., 7.).
 *
 * The platform fee is zero (owner decision, HUMAN-QUEUE #153: no approved
 * chart-of-accounts line yet), and it is never the caller's to set; the V2b
 * plumbing carries it, so a non-zero schedule changes one line here.
 */
final readonly class GatewayMerchantCheckouts implements MerchantCheckouts
{
    public function __construct(
        private DatabaseManager $database,
        private Merchants $merchants,
        private MerchantPayments $payments,
        private GatewayFactory $gateways,
        private ActionLinks $links,
        private TenantContext $tenants,
        private Repository $config,
    ) {}

    public function start(MerchantCheckoutStart $start): StartedMerchantCheckout
    {
        // First, before the merchant's state can say anything else: in the
        // live world nothing moves without CONNECT_LIVE (ADR 0012 10.).
        if ($this->tenants->mode()->isLive() && $this->config->get('ventpay.live.connect') !== true) {
            throw ConnectNotLive::of('payment');
        }

        $merchant = $this->merchants->find($start->merchantId) ?? throw MerchantPaymentNotFound::for('merchant');

        if (! $merchant->chargesEnabled || $merchant->status->isFinal()) {
            throw MerchantCannotCharge::make();
        }

        [$provider, $account] = $this->account($merchant->id);
        $gateway = $this->gatewayFor($provider);

        $id = $this->payments->record(new MerchantPaymentDraft(
            merchantId: $merchant->id,
            customerId: $start->customerId,
            purpose: $start->purpose,
            amount: $start->amount,
            // HUMAN-QUEUE #153: zero until the fee has an approved ledger line.
            feeSchedule: PlatformFeeSchedule::none($start->amount->currency),
            provider: $provider,
            externalRef: $start->externalRef,
            mandateOffer: $start->mandateOffer,
        ));

        $payment = $this->payments->find($id) ?? throw MerchantPaymentNotFound::for('payment');

        try {
            $session = $gateway->createMerchantCheckout(new MerchantCheckoutRequest(
                accountReference: $account,
                paymentId: $id,
                amount: $start->amount,
                platformFee: $payment->platformFee,
                description: $start->description,
                successUrl: $start->successUrl,
                cancelUrl: $start->cancelUrl,
                saveCard: $start->mandateOffer !== null,
                mandateText: $start->mandateOffer?->text,
                customerReference: $start->mandateOffer === null ? null : $this->knownCustomer($merchant->id, $start->customerId),
                // From the record, never from the caller (ADR 0012 12.): the
                // first and only checkout of this payment. A link's later
                // openings (V4c) count up.
                idempotencyKey: "merchant-payment:{$id}:checkout:1",
            ));
        } catch (Throwable $failed) {
            // Nobody was given a page to pay on: the payment ends here. An
            // unanswered call may still have opened a session, which expires
            // on its own with nobody holding its address.
            $this->payments->moveTo($id, MerchantPaymentStatus::Canceled);

            throw $failed;
        }

        $this->payments->attachCheckout($id, $session->reference);

        return new StartedMerchantCheckout(
            payment: $this->payments->find($id) ?? $payment,
            redirectUrl: $this->links->issue($id, $session->url),
            expiresAt: $session->expiresAt,
        );
    }

    public function settle(string $provider, string $accountReference, string $checkoutReference, bool $livemode): CheckoutSettlement
    {
        $payment = $this->payments->findByCheckout($provider, $checkoutReference);

        if ($payment === null) {
            return CheckoutSettlement::Unknown;
        }

        [$storedProvider, $storedAccount] = $this->account($payment->merchantId);

        if ($storedProvider !== $provider || ! hash_equals($storedAccount, $accountReference)) {
            Log::critical('A Connect checkout event names an account other than the merchant\'s; ignored.', [
                'merchant_payment_id' => $payment->id,
            ]);

            return CheckoutSettlement::Mismatch;
        }

        $readback = $this->gatewayFor($provider)->retrieveMerchantCheckout($storedAccount, $checkoutReference);

        if ($readback->livemode !== $livemode || ! $readback->amount->equals($payment->amount)) {
            Log::critical('A merchant checkout read back with another world or amount than recorded; ignored.', [
                'merchant_payment_id' => $payment->id,
            ]);

            return CheckoutSettlement::Mismatch;
        }

        $this->payments->settleCheckout($payment->id, $readback);

        return CheckoutSettlement::Settled;
    }

    /**
     * @return array{0: string, 1: string} the provider and the merchant's account on it
     */
    private function account(string $merchantId): array
    {
        $link = $this->database->connection()->table('merchant_gateway_accounts')
            ->where('merchant_id', $merchantId)
            ->first(['provider', 'account_reference']);

        if ($link === null) {
            throw MerchantCannotCharge::make();
        }

        return [(string) $link->provider, (string) $link->account_reference];
    }

    private function knownCustomer(string $merchantId, string $customerId): ?string
    {
        $reference = $this->database->connection()->table('merchant_customers')
            ->where('merchant_id', $merchantId)
            ->where('customer_id', $customerId)
            ->value('provider_reference');

        return is_string($reference) ? $reference : null;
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
