<?php

declare(strict_types=1);

namespace App\Modules\Payments\Infrastructure;

use App\Modules\Payments\Domain\Contracts\ActionLinks;
use App\Modules\Payments\Domain\Contracts\ConnectGateway;
use App\Modules\Payments\Domain\Contracts\MerchantCharges;
use App\Modules\Payments\Domain\Contracts\MerchantCheckouts;
use App\Modules\Payments\Domain\Contracts\MerchantPayments;
use App\Modules\Payments\Domain\Contracts\Merchants;
use App\Modules\Payments\Domain\Gateway\GatewayCallFailed;
use App\Modules\Payments\Domain\Gateway\GatewayFailure;
use App\Modules\Payments\Domain\Gateway\MerchantChargeRequest;
use App\Modules\Payments\Domain\Gateway\MerchantCheckoutRequest;
use App\Modules\Payments\Domain\Gateway\MerchantIntentReadback;
use App\Modules\Payments\Domain\Gateway\MerchantIntentState;
use App\Modules\Payments\Domain\Merchant\ConnectNotLive;
use App\Modules\Payments\Domain\MerchantPayment\ChargedMerchantPayment;
use App\Modules\Payments\Domain\MerchantPayment\CheckoutSettlement;
use App\Modules\Payments\Domain\MerchantPayment\MandateExceeded;
use App\Modules\Payments\Domain\MerchantPayment\MandateRequired;
use App\Modules\Payments\Domain\MerchantPayment\MerchantCannotCharge;
use App\Modules\Payments\Domain\MerchantPayment\MerchantChargeStart;
use App\Modules\Payments\Domain\MerchantPayment\MerchantPaymentDraft;
use App\Modules\Payments\Domain\MerchantPayment\MerchantPaymentFailureCode;
use App\Modules\Payments\Domain\MerchantPayment\MerchantPaymentNotFound;
use App\Modules\Payments\Domain\MerchantPayment\MerchantPaymentStatus;
use App\Modules\Payments\Domain\MerchantPayment\PlatformFeeSchedule;
use App\Modules\Payments\Domain\MerchantPayment\UnknownMerchantReference;
use App\Modules\Payments\Domain\UnsupportedCapability;
use App\Modules\Platform\Domain\Contracts\TenantContext;
use App\Modules\Platform\Domain\Money\Money;
use DateTimeInterface;
use Illuminate\Contracts\Config\Repository;
use Illuminate\Database\DatabaseManager;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use LogicException;
use Throwable;

/**
 * Connect V4b: off-session charges to a guest's card saved at a merchant
 * (ADR 0012 2., 12.3, 14. (a)) — a direct charge on the merchant's account,
 * merchant-initiated under the guest's mandate.
 *
 * Three outcomes of the one provider call, and none is a silent retry:
 *
 * - an answer: the payment follows it; the issuer wanting the guest is
 *   `requires_action` with ventPay's own link to a NEW hosted page on the
 *   merchant's account (the guest pays on-session there — ADR 0012 2.);
 * - a refusal: `failed`;
 * - no answer: the charge may have happened. The payment is `processing` and
 *   the request is answered as such, so the caller's Idempotency-Key is
 *   remembered and a retry cannot charge twice; the sweeper replays the SAME
 *   provider key while the provider still remembers it.
 *
 * The platform fee is zero until HUMAN-QUEUE #153, from the tenant's schedule,
 * never the caller's (ADR 0012 2.).
 */
final readonly class GatewayMerchantCharges implements MerchantCharges
{
    /**
     * How long the provider remembers an idempotency key (24 hours), less an
     * hour of margin: a replay past it would be a new charge.
     */
    private const REPLAY_WINDOW_HOURS = 23;

    public function __construct(
        private DatabaseManager $database,
        private Merchants $merchants,
        private MerchantPayments $payments,
        private GatewayFactory $gateways,
        private ActionLinks $links,
        private TenantContext $tenants,
        private Repository $config,
        private MerchantCheckouts $checkouts,
    ) {}

    public function assertCanCharge(MerchantChargeStart $start): void
    {
        $this->context($start);
    }

    public function charge(MerchantChargeStart $start): ChargedMerchantPayment
    {
        $context = $this->context($start);

        $id = $this->payments->record(new MerchantPaymentDraft(
            merchantId: $start->merchantId,
            customerId: $start->customerId,
            purpose: $start->purpose,
            amount: $start->amount,
            // HUMAN-QUEUE #153: zero until the fee has an approved ledger line.
            feeSchedule: PlatformFeeSchedule::none($start->amount->currency),
            provider: $context['provider'],
            offSession: true,
            paymentMethodId: $start->paymentMethodId,
            externalRef: $start->externalRef,
            description: $start->description,
            successUrl: $start->successUrl,
            cancelUrl: $start->cancelUrl,
        ));

        $link = $this->call($id, $context);

        return new ChargedMerchantPayment(
            payment: $this->payments->find($id) ?? throw MerchantPaymentNotFound::for('payment'),
            actionUrl: $link[0] ?? null,
            actionExpiresAt: $link[1] ?? null,
        );
    }

    public function settleIntent(string $provider, string $accountReference, string $intentReference, bool $livemode): CheckoutSettlement
    {
        $payment = $this->payments->findByIntent($provider, $intentReference);

        // A hosted checkout's own charge is settled through its checkout; only
        // an off-session charge is ours to read here.
        if ($payment === null || ! $payment->offSession) {
            return CheckoutSettlement::Unknown;
        }

        $stored = $this->payments->accountOf($payment->id);

        if ($stored === null || ! hash_equals($stored, $accountReference)) {
            Log::critical('A Connect charge event names an account other than the payment\'s; ignored.', [
                'merchant_payment_id' => $payment->id,
            ]);

            return CheckoutSettlement::Mismatch;
        }

        $read = $this->gatewayFor($provider)->retrieveMerchantIntent($stored, $intentReference);

        if ($read->reference !== $intentReference || $read->livemode !== $livemode || ! $read->amount->equals($payment->amount)) {
            Log::critical('A merchant charge read back with another world or amount than recorded; ignored.', [
                'merchant_payment_id' => $payment->id,
            ]);

            return CheckoutSettlement::Mismatch;
        }

        $this->payments->settleIntent($payment->id, $read);

        if ($read->state === MerchantIntentState::RequiresAction) {
            $this->openHostedPage($payment->id);
        }

        return CheckoutSettlement::Settled;
    }

    public function sweep(): array
    {
        $counts = ['replayed' => 0, 'opened' => 0, 'failed' => 0];
        $now = Carbon::now();
        $after = max(1, (int) $this->config->get('ventpay.connect.sweep_after_minutes', 10));

        // No answer on record: the provider call left and nothing came back,
        // or the process stopped before the answer was stored.
        $stranded = $this->table('merchant_payments')
            ->where('off_session', true)
            ->where('status', MerchantPaymentStatus::Processing->value)
            ->whereNull('intent_reference')
            ->where('created_at', '<', $now->copy()->subMinutes($after))
            ->orderBy('created_at')
            ->orderBy('id')
            ->get(['id', 'created_at']);

        foreach ($stranded as $row) {
            $id = (string) $row->id;

            if (Carbon::parse((string) $row->created_at)->lt($now->copy()->subHours(self::REPLAY_WINDOW_HOURS))) {
                // Past the provider's memory of the key: a replay would be a
                // second charge. Whether the first happened is a person's
                // question, asked on the merchant's dashboard.
                $counts['failed']++;
                Log::critical('An off-session merchant charge has no known outcome and is past the replay window; a person decides.', [
                    'merchant_payment_id' => $id,
                ]);

                continue;
            }

            try {
                $this->call($id, $this->replayContext($id));
                $counts['replayed']++;
            } catch (Throwable $e) {
                $counts['failed']++;
                Log::error('An off-session merchant charge could not be replayed.', ['merchant_payment_id' => $id, 'exception' => $e::class]);
            }
        }

        // The issuer wants the guest, and the hosted page did not open.
        $unopened = $this->table('merchant_payments')
            ->where('off_session', true)
            ->where('status', MerchantPaymentStatus::RequiresAction->value)
            ->whereNull('checkout_reference')
            ->orderBy('created_at')
            ->orderBy('id')
            ->pluck('id');

        foreach ($unopened as $id) {
            $this->openHostedPage((string) $id) === null ? $counts['failed']++ : $counts['opened']++;
        }

        return $counts;
    }

    public function reconcile(DateTimeInterface $since): array
    {
        $counts = ['read' => 0, 'failed' => 0];
        $live = $this->tenants->mode()->isLive();

        // Ours, unsettled, with a provider reference ventPay stored: nothing
        // else is ever asked about (ADR 0012 11.).
        $open = $this->table('merchant_payments')
            ->whereNotNull('account_reference')
            ->whereIn('status', [
                MerchantPaymentStatus::RequiresPaymentMethod->value,
                MerchantPaymentStatus::RequiresAction->value,
                MerchantPaymentStatus::Processing->value,
            ])
            ->where(fn (Builder $q) => $q->whereNotNull('checkout_reference')->orWhere(fn (Builder $q) => $q->where('off_session', true)->whereNotNull('intent_reference')))
            ->where('created_at', '>=', $since)
            ->orderBy('created_at')
            ->orderBy('id')
            ->get(['id', 'provider', 'account_reference', 'checkout_reference', 'intent_reference', 'off_session', 'status']);

        foreach ($open as $row) {
            $counts['read']++;

            try {
                // An off-session charge still processing is its intent's; a
                // page still open (V4a, or V4b's recovery page) is its checkout's.
                $outcome = (bool) $row->off_session && $row->intent_reference !== null && (string) $row->status === MerchantPaymentStatus::Processing->value
                    ? $this->settleIntent((string) $row->provider, (string) $row->account_reference, (string) $row->intent_reference, $live)
                    : $this->checkouts->settle((string) $row->provider, (string) $row->account_reference, (string) $row->checkout_reference, $live);

                if ($outcome !== CheckoutSettlement::Settled) {
                    $counts['failed']++;
                    Log::error('A merchant payment did not reconcile with its read-back.', ['merchant_payment_id' => (string) $row->id, 'outcome' => $outcome->name]);
                }
            } catch (Throwable $e) {
                $counts['failed']++;
                Log::error('A merchant payment could not be reconciled.', ['merchant_payment_id' => (string) $row->id, 'exception' => $e::class]);
            }
        }

        return $counts;
    }

    /**
     * The one provider call, with the record's own key, and what follows from
     * its outcome.
     *
     * @param  array{provider: string, account: string, customer: string, method: string}  $context
     * @return array{0: string, 1: Carbon}|null the hosted page's link, when the issuer wants the guest
     */
    private function call(string $id, array $context): ?array
    {
        $payment = $this->payments->find($id) ?? throw MerchantPaymentNotFound::for('payment');

        try {
            $answer = $this->gatewayFor($context['provider'])->chargeMerchantOffSession(new MerchantChargeRequest(
                accountReference: $context['account'],
                paymentId: $id,
                amount: $payment->amount,
                platformFee: $payment->platformFee,
                customerReference: $context['customer'],
                paymentMethodReference: $context['method'],
                // From the record, never from the caller (ADR 0012 12.).
                idempotencyKey: "merchant-payment:{$id}:charge",
            ));
        } catch (GatewayCallFailed $failed) {
            if (in_array($failed->failure, [GatewayFailure::TemporarilyUnavailable, GatewayFailure::Unknown], true)) {
                // In doubt: the charge may have gone through.
                Log::warning('An off-session merchant charge got no answer; left processing for the sweeper.', ['merchant_payment_id' => $id]);
                $this->park($id, $failed);

                return null;
            }

            // The provider decided before any charge existed.
            $this->payments->refuse($id, MerchantPaymentFailureCode::fromGateway($failed->failure));

            return null;
        } catch (Throwable $failed) {
            // Ours, before the request could leave (a malformed reference):
            // nothing was charged.
            $this->cancel($id, $failed);

            throw $failed;
        }

        return $this->apply($id, $context['account'], $payment->amount, $answer);
    }

    /**
     * The provider answered: the payment follows it. Anything of ours failing
     * now — after the money may have moved — leaves the payment `processing`
     * for the sweeper rather than an error the caller would retry with a new
     * key (a second charge).
     *
     * @return array{0: string, 1: Carbon}|null
     */
    private function apply(string $id, string $account, Money $amount, MerchantIntentReadback $answer): ?array
    {
        if ($answer->accountReference !== $account || $answer->livemode !== $this->tenants->mode()->isLive() || ! $answer->amount->equals($amount)) {
            Log::critical('An off-session merchant charge was answered for another account, world or amount; left processing.', [
                'merchant_payment_id' => $id,
            ]);
            $this->park($id, null);

            return null;
        }

        try {
            $this->payments->attachIntent($id, $answer->reference, $account);
            $this->payments->settleIntent($id, $answer);
        } catch (Throwable $failed) {
            Log::critical('A merchant payment could not be recorded after the provider charged; left processing for the sweeper.', [
                'merchant_payment_id' => $id,
                'exception' => $failed::class,
            ]);
            $this->park($id, $failed);

            return null;
        }

        return $answer->state === MerchantIntentState::RequiresAction ? $this->openHostedPage($id) : null;
    }

    /**
     * The guest the issuer wants back pays on a new hosted page on the
     * merchant's account (ADR 0012 2.), behind ventPay's own link, announced
     * once. A page that does not open is logged and left to the sweeper.
     *
     * @return array{0: string, 1: Carbon}|null the link and when it ends
     */
    private function openHostedPage(string $id): ?array
    {
        try {
            $row = $this->table('merchant_payments')->where('id', $id)->first() ?? throw MerchantPaymentNotFound::for('payment');
            $payment = $this->payments->find($id) ?? throw MerchantPaymentNotFound::for('payment');

            if ($row->checkout_reference !== null || $payment->status !== MerchantPaymentStatus::RequiresAction) {
                return null;
            }

            if ($row->success_url === null || $row->cancel_url === null || $row->account_reference === null) {
                throw new LogicException('An off-session payment without its return addresses or account.');
            }

            $session = $this->gatewayFor((string) $row->provider)->createMerchantCheckout(new MerchantCheckoutRequest(
                accountReference: (string) $row->account_reference,
                paymentId: $id,
                amount: $payment->amount,
                platformFee: $payment->platformFee,
                description: (string) ($row->description ?? $payment->purpose->value),
                successUrl: (string) $row->success_url,
                cancelUrl: (string) $row->cancel_url,
                saveCard: false,
                mandateText: null,
                customerReference: null,
                idempotencyKey: "merchant-payment:{$id}:checkout:1",
            ));

            $this->payments->attachCheckout($id, $session->reference, (string) $row->account_reference);
            $url = $this->links->issue($id, $session->url);
            $this->payments->requireAction($id, $url);

            return [$url, $session->expiresAt];
        } catch (Throwable $failed) {
            Log::critical('The hosted page for a guest the issuer wants back could not be opened; the sweeper tries again.', [
                'merchant_payment_id' => $id,
                'exception' => $failed::class,
            ]);

            return null;
        }
    }

    /**
     * `processing`: the outcome is the provider's to tell. If even that cannot
     * be written, the original failure is what the caller hears.
     */
    private function park(string $id, ?Throwable $cause): void
    {
        try {
            $this->payments->moveTo($id, MerchantPaymentStatus::Processing);
        } catch (Throwable $parkFailed) {
            Log::critical('A merchant payment in doubt could not be marked processing.', [
                'merchant_payment_id' => $id,
                'park_failure' => $parkFailed::class,
            ]);

            throw $cause ?? $parkFailed;
        }
    }

    private function cancel(string $id, Throwable $cause): void
    {
        try {
            $this->payments->moveTo($id, MerchantPaymentStatus::Canceled);
        } catch (Throwable $cancelFailed) {
            Log::critical('A merchant payment whose charge could not be sent could not be canceled.', [
                'merchant_payment_id' => $id,
                'cause' => $cause::class,
                'cancel_failure' => $cancelFailed::class,
            ]);
        }
    }

    /**
     * Every refusal, before anything is written (ADR 0012 14. (a)).
     *
     * @return array{provider: string, account: string, customer: string, method: string}
     */
    private function context(MerchantChargeStart $start): array
    {
        if ($this->tenants->mode()->isLive() && $this->config->get('ventpay.live.connect') !== true) {
            throw ConnectNotLive::of('payment');
        }

        $merchant = $this->merchants->find($start->merchantId) ?? throw MerchantPaymentNotFound::for('merchant');

        if (! $merchant->chargesEnabled || $merchant->status->isFinal()) {
            throw MerchantCannotCharge::make();
        }

        $link = $this->table('merchant_gateway_accounts')->where('merchant_id', $merchant->id)->first(['provider', 'account_reference'])
            ?? throw MerchantCannotCharge::make();

        // The guest's OWN card at THIS merchant, still attached. Another
        // guest's, another merchant's, a detached one or none: one answer.
        $method = Str::isUuid($start->paymentMethodId)
            ? $this->table('merchant_payment_methods')
                ->where('id', $start->paymentMethodId)
                ->where('merchant_id', $merchant->id)
                ->where('customer_id', $start->customerId)
                ->where('scope', 'merchant')
                ->whereNull('detached_at')
                ->first()
            : null;

        $customer = $method === null ? null : $this->table('merchant_customers')
            ->where('merchant_id', $merchant->id)
            ->where('customer_id', $start->customerId)
            ->value('provider_reference');

        if ($method === null || ! is_string($customer)) {
            throw UnknownMerchantReference::of('payment_method');
        }

        $mandate = $this->table('merchant_mandates')->where('id', $method->mandate_id)->first();

        if ($mandate === null || $mandate->revoked_at !== null) {
            throw MandateRequired::make();
        }

        /** @var list<string> $purposes */
        $purposes = json_decode((string) $mandate->purposes, true, 4, JSON_THROW_ON_ERROR);

        if (! in_array($start->purpose->value, $purposes, true)
            || (string) $mandate->currency !== $start->amount->currency->code
            || $start->amount->amountMinor > (int) $mandate->max_amount_minor) {
            throw MandateExceeded::make();
        }

        return [
            'provider' => (string) $link->provider,
            'account' => (string) $link->account_reference,
            'customer' => $customer,
            'method' => (string) $method->provider_reference,
        ];
    }

    /**
     * A stranded charge's request, rebuilt from what was stored when it was
     * made — the same parameters, or the provider refuses the key. Not the
     * merchant's current account link: the charge was made on this one.
     *
     * @return array{provider: string, account: string, customer: string, method: string}
     */
    private function replayContext(string $id): array
    {
        $row = $this->table('merchant_payments')->where('id', $id)->first() ?? throw MerchantPaymentNotFound::for('payment');
        $method = $this->table('merchant_payment_methods')->where('id', $row->payment_method_id)->first() ?? throw MerchantPaymentNotFound::for('payment method');
        $customer = $this->table('merchant_customers')
            ->where('merchant_id', $row->merchant_id)
            ->where('customer_id', $row->customer_id)
            ->value('provider_reference');
        $link = $this->table('merchant_gateway_accounts')->where('merchant_id', $row->merchant_id)->first(['account_reference']);

        if (! is_string($customer) || $link === null) {
            throw MerchantPaymentNotFound::for('charge context');
        }

        return [
            'provider' => (string) $row->provider,
            'account' => (string) $link->account_reference,
            'customer' => $customer,
            'method' => (string) $method->provider_reference,
        ];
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

    private function table(string $table): Builder
    {
        return $this->database->connection()->table($table);
    }
}
