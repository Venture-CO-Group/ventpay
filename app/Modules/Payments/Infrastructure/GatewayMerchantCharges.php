<?php

declare(strict_types=1);

namespace App\Modules\Payments\Infrastructure;

use App\Modules\Payments\Domain\Contracts\ActionLinks;
use App\Modules\Payments\Domain\Contracts\ConnectGateway;
use App\Modules\Payments\Domain\Contracts\MerchantCharges;
use App\Modules\Payments\Domain\Contracts\MerchantCheckouts;
use App\Modules\Payments\Domain\Contracts\MerchantOffPlatformCharges;
use App\Modules\Payments\Domain\Contracts\MerchantPaymentMethods;
use App\Modules\Payments\Domain\Contracts\MerchantPayments;
use App\Modules\Payments\Domain\Contracts\MerchantPlatformCards;
use App\Modules\Payments\Domain\Contracts\Merchants;
use App\Modules\Payments\Domain\Gateway\GatewayCallFailed;
use App\Modules\Payments\Domain\Gateway\GatewayFailure;
use App\Modules\Payments\Domain\Gateway\GatewayRequestNotSent;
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
use App\Modules\Payments\Domain\MerchantPayment\MerchantPaymentView;
use App\Modules\Payments\Domain\MerchantPayment\PlatformFeeSchedule;
use App\Modules\Payments\Domain\MerchantPayment\RequestKeyReused;
use App\Modules\Payments\Domain\MerchantPayment\UnknownMerchantReference;
use App\Modules\Payments\Domain\UnsupportedCapability;
use App\Modules\Platform\Domain\Contracts\TenantContext;
use App\Modules\Platform\Domain\Money\Money;
use Closure;
use DateTimeInterface;
use Illuminate\Contracts\Config\Repository;
use Illuminate\Database\DatabaseManager;
use Illuminate\Database\Query\Builder;
use Illuminate\Database\UniqueConstraintViolationException;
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
 * The payment is written `processing`, naming its account, and COMMITTED
 * before the provider call, and the caller's `Idempotency-Key` is bound to
 * it: whatever happens to this process mid-call, a retry finds the same
 * record and the sweeper settles it with the same provider key — never a
 * second record with a second key (a second charge).
 *
 * Outcomes of the one provider call, and none is a silent retry:
 *
 * - an answer: the payment follows it; the issuer wanting the guest is
 *   `requires_action` with ventPay's own link to a NEW hosted page on the
 *   merchant's account (the guest pays on-session there — ADR 0012 2.);
 * - a refusal: `failed` — and a stolen or fraudulent card is revoked and
 *   detached at once (.claude/rules/payments.md);
 * - no answer, an idempotency conflict, or our own failure after the request
 *   left: the charge may have happened. The payment stays `processing`; the
 *   sweeper replays the SAME key while the provider still remembers it, and
 *   flags it for a person after that;
 * - the request never left (`GatewayRequestNotSent`): `canceled`, and the
 *   caller's key is free again.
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

    /** How long an unanswered charge's intent event waits to become ours. */
    private const IN_FLIGHT_MINUTES = 15;

    /** The refusals that are the card's — an answer about the money, even on a replay. */
    private const CARD_FAILURES = [
        GatewayFailure::InsufficientFunds, GatewayFailure::Declined, GatewayFailure::CardUnusable,
        GatewayFailure::CardStolen, GatewayFailure::Fraudulent, GatewayFailure::CardDetailsWrong,
        GatewayFailure::IssuerBlocked, GatewayFailure::AuthenticationRequired,
    ];

    public function __construct(
        private DatabaseManager $database,
        private Merchants $merchants,
        private MerchantPayments $payments,
        private GatewayFactory $gateways,
        private ActionLinks $links,
        private TenantContext $tenants,
        private Repository $config,
        private MerchantCheckouts $checkouts,
        private MerchantPaymentMethods $methods,
        private PaymentLinkOutcomes $linkOutcomes,
        private MerchantOffPlatformCharges $offPlatform,
        private MerchantPlatformCards $cards,
    ) {}

    public function charge(MerchantChargeStart $start): ChargedMerchantPayment
    {
        if ($start->requestKey !== null && ($existing = $this->payments->findByRequestKey($start->requestKey)) !== null) {
            return $this->already($existing, $start);
        }

        $context = $this->context($start);

        try {
            // HUMAN-QUEUE #161: the count and the new row under the mandate's
            // row lock, so two charges at once cannot both fit in the day.
            $outcome = $this->database->connection()->transaction(fn (): string|MerchantPaymentView => $this->withinDailyLimit($context['mandate'], $start->requestKey, fn (): string => $this->payments->record(new MerchantPaymentDraft(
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
                initialStatus: MerchantPaymentStatus::Processing,
                accountReference: $context['account'],
                requestKey: $start->requestKey,
            ))));
        } catch (UniqueConstraintViolationException $race) {
            // A concurrent request with the same key recorded first.
            $existing = $start->requestKey === null ? null : $this->payments->findByRequestKey($start->requestKey);

            if ($existing === null) {
                throw $race;
            }

            return $this->already($existing, $start);
        }

        if ($outcome instanceof MerchantPaymentView) {
            // A concurrent request with the same key recorded while this one
            // waited on the mandate's lock: its charge, not a refusal.
            return $this->already($outcome, $start);
        }

        $id = $outcome;
        $link = $this->call($id, $context, replay: false);

        return new ChargedMerchantPayment(
            payment: $this->payments->find($id) ?? throw MerchantPaymentNotFound::for('payment'),
            actionUrl: $link[0] ?? null,
            actionExpiresAt: $link[1] ?? null,
        );
    }

    public function chargeRecorded(string $paymentId): ChargedMerchantPayment
    {
        $context = $this->replayContext($paymentId);

        if ($context === null) {
            // Nothing in force to charge: the guest's card or consent is gone.
            $this->cancelNotSent($paymentId, MandateRequired::make());

            throw MandateRequired::make();
        }

        $link = $this->call($paymentId, $context, replay: false);

        return new ChargedMerchantPayment(
            payment: $this->payments->find($paymentId) ?? throw MerchantPaymentNotFound::for('payment'),
            actionUrl: $link[0] ?? null,
            actionExpiresAt: $link[1] ?? null,
        );
    }

    public function settleIntent(string $provider, string $accountReference, string $intentReference, bool $livemode): CheckoutSettlement
    {
        $payment = $this->payments->findByIntent($provider, $intentReference);

        if ($payment === null) {
            // An off-session charge on this account whose answer is not
            // recorded yet: this may be its intent. Retried, not dropped.
            if ($this->inFlight($provider, $accountReference)) {
                return CheckoutSettlement::NotYet;
            }

            // Not ours. A charge on a card ventPay cloned onto this account,
            // made outside ventPay, is an observation (V6b, #169 (b)); anything
            // else is the merchant's own business.
            return $this->offPlatform->observe($provider, $accountReference, $intentReference, $livemode);
        }

        // A hosted checkout's own charge is settled through its checkout; only
        // an off-session charge is ours to read here.
        if (! $payment->viaIntent) {
            return CheckoutSettlement::Unknown;
        }

        $stored = $this->payments->accountOf($payment->id);

        if ($stored === null || ! hash_equals($stored, $accountReference)) {
            Log::critical('A Connect charge event names an account other than the payment\'s; ignored.', [
                'merchant_payment_id' => $payment->id,
            ]);

            return CheckoutSettlement::Mismatch;
        }

        if ($this->recoveryOwns($payment->id)) {
            // The guest pays on the recovery page now; the declined intent
            // was canceled for it and says nothing more.
            return CheckoutSettlement::Settled;
        }

        $read = $this->gatewayFor($provider)->retrieveMerchantIntent($stored, $intentReference);

        if ($read->reference !== $intentReference || $read->livemode !== $livemode || ! $read->amount->equals($payment->amount)) {
            Log::critical('A merchant charge read back with another world or amount than recorded; ignored.', [
                'merchant_payment_id' => $payment->id,
            ]);

            return CheckoutSettlement::Mismatch;
        }

        $this->payments->settleIntent($payment->id, $read);
        $this->afterRefusal($payment->id, $read->state === MerchantIntentState::Failed ? $read->failure : null);

        // A guest-present challenge already has its link; a repeated event does not issue another.
        if ($read->state === MerchantIntentState::RequiresAction && ! ($payment->guestPresent && $payment->status === MerchantPaymentStatus::RequiresAction)) {
            $this->openHostedPage($payment->id, $read->nextActionUrl);
        }

        // A payment link paid by a saved card (V6b) is paid by this event too.
        $this->linkOutcomes->settled($payment->id);
        $this->afterGuestPresent($payment->id);

        return CheckoutSettlement::Settled;
    }

    public function sweep(): array
    {
        $counts = ['replayed' => 0, 'opened' => 0, 'attention' => 0, 'failed' => 0];
        $now = Carbon::now();
        $after = max(1, (int) $this->config->get('ventpay.connect.sweep_after_minutes', 10));
        $cutoff = $now->copy()->subHours(self::REPLAY_WINDOW_HOURS);

        // No answer on record: the provider call left and nothing came back,
        // or the process stopped before (or while) asking.
        $stranded = $this->table('merchant_payments')
            ->where('off_session', true)
            ->where('status', MerchantPaymentStatus::Processing->value)
            ->whereNull('intent_reference')
            ->whereNull('needs_attention_at')
            ->where('created_at', '<', $now->copy()->subMinutes($after))
            ->orderBy('created_at')
            ->orderBy('id')
            ->get(['id', 'created_at']);

        foreach ($stranded as $row) {
            $id = (string) $row->id;

            if (Carbon::parse((string) $row->created_at)->lt($cutoff)) {
                // Past the provider's memory of the key: a replay would be a
                // second charge. Whether the first happened is a person's
                // question, asked on the merchant's dashboard.
                $counts['attention'] += $this->attention($id, $this->isGuestPresent($id)
                    ? 'A guest-present merchant charge has no known outcome and is past the replay window; the fate of its pending cloned card and mandate (keep, or detach and revoke) is a person\'s decision too'
                    : 'An off-session merchant charge has no known outcome and is past the replay window');

                continue;
            }

            try {
                $context = $this->replayContext($id);

                if ($context === null) {
                    // The guest's mandate no longer covers it, or the merchant
                    // can no longer charge: not the machine's to replay.
                    $counts['attention'] += $this->attention($id, 'An unanswered off-session merchant charge is no longer covered by its mandate or merchant');

                    continue;
                }

                $this->call($id, $context, replay: true);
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
            // A guest-present challenge is on the intent's own page, not a hosted Checkout (V6b).
            ->where('guest_present', false)
            ->whereNull('needs_attention_at')
            ->orderBy('created_at')
            ->orderBy('id')
            ->get(['id', 'created_at']);

        foreach ($unopened as $row) {
            $id = (string) $row->id;

            if (Carbon::parse((string) $row->created_at)->lt($cutoff)) {
                $counts['attention'] += $this->attention($id, 'The hosted page for a guest the issuer wants back has not opened for a day');

                continue;
            }

            $this->openHostedPage($id) === null ? $counts['failed']++ : $counts['opened']++;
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
            // Newest first, a bounded number a run: the provider's rate limit
            // is shared with every live call (S11, like the refunds').
            ->orderByDesc('created_at')
            ->orderByDesc('id')
            ->limit(max(1, (int) $this->config->get('ventpay.connect.reconcile_ceiling', 500)))
            ->get(['id', 'provider', 'account_reference', 'checkout_reference', 'intent_reference', 'off_session', 'status']);

        foreach ($open as $row) {
            $counts['read']++;

            try {
                // A page (V4a's, or V4b's recovery page) is its checkout's; an
                // off-session charge without one is its intent's.
                $outcome = $row->checkout_reference !== null
                    ? $this->checkouts->settle((string) $row->provider, (string) $row->account_reference, (string) $row->checkout_reference, $live)
                    : $this->settleIntent((string) $row->provider, (string) $row->account_reference, (string) $row->intent_reference, $live);

                if ($outcome !== CheckoutSettlement::Settled) {
                    $counts['failed']++;
                    Log::error('A merchant payment did not reconcile with its read-back.', ['merchant_payment_id' => (string) $row->id, 'outcome' => $outcome->name]);
                }
            } catch (GatewayCallFailed $e) {
                if (in_array($e->failure, [GatewayFailure::TemporarilyUnavailable, GatewayFailure::Unknown], true)) {
                    // Rate-limited or unreachable: nothing is wrong with the
                    // payment. The rest waits for the next run.
                    Log::warning('Reconciling merchant payments stopped: the provider did not answer; the next run continues.', ['merchant_payment_id' => (string) $row->id]);

                    break;
                }

                $counts['failed']++;
                Log::error('A merchant payment could not be reconciled.', ['merchant_payment_id' => (string) $row->id, 'exception' => $e::class]);
            } catch (Throwable $e) {
                $counts['failed']++;
                Log::error('A merchant payment could not be reconciled.', ['merchant_payment_id' => (string) $row->id, 'exception' => $e::class]);
            }
        }

        return $counts;
    }

    /**
     * The payment a request with the same key already made — this caller's,
     * for this charge — or key reuse.
     */
    private function already(MerchantPaymentView $existing, MerchantChargeStart $start): ChargedMerchantPayment
    {
        $visible = $this->payments->findVisible($existing->id);

        if ($visible === null
            || $visible->merchantId !== $start->merchantId
            || $visible->customerId !== $start->customerId
            || $visible->paymentMethod?->id !== $start->paymentMethodId
            || ! $visible->amount->equals($start->amount)
            || $visible->purpose !== $start->purpose) {
            throw RequestKeyReused::make();
        }

        return new ChargedMerchantPayment(payment: $visible, actionUrl: null, actionExpiresAt: null);
    }

    /**
     * The one provider call, with the record's own key, and what follows from
     * its outcome.
     *
     * @param  array{provider: string, account: string, customer: string, method: string}  $context
     * @return array{0: string, 1: Carbon}|null the hosted page's link, when the issuer wants the guest
     */
    private function call(string $id, array $context, bool $replay): ?array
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
                guestPresent: $payment->guestPresent,
                returnUrl: $payment->guestPresent ? (string) $this->table('merchant_payments')->where('id', $id)->value('success_url') : null,
            ));
        } catch (GatewayRequestNotSent $notSent) {
            if ($replay) {
                // The replay did not leave; the first call may have.
                $this->attention($id, 'A replay of an unanswered off-session merchant charge could not be sent');

                return null;
            }

            // Nothing left for the provider: nothing was charged.
            $this->cancelNotSent($id, $notSent);

            throw $notSent;
        } catch (GatewayCallFailed $failed) {
            if (in_array($failed->failure, [GatewayFailure::TemporarilyUnavailable, GatewayFailure::Unknown], true)) {
                // In doubt: the charge may have gone through. It stays
                // `processing` — committed before the call — for the sweeper.
                Log::warning('An off-session merchant charge got no answer; left processing for the sweeper.', ['merchant_payment_id' => $id]);

                return null;
            }

            if ($replay && ! in_array($failed->failure, self::CARD_FAILURES, true)) {
                // Refused, but not about the card: the provider may be
                // refusing the replay, not the charge (S1).
                $this->attention($id, 'A replay of an unanswered off-session merchant charge was refused for a reason not the card\'s');

                return null;
            }

            // The provider decided before any charge existed.
            $this->payments->refuse($id, MerchantPaymentFailureCode::fromGateway($failed->failure));
            $this->afterRefusal($id, $failed->failure);
            $this->afterGuestPresent($id);

            return null;
        } catch (Throwable $failed) {
            // Ours, after the request left (an answer we could not read): the
            // money may have moved. Processing, for the sweeper (S2).
            Log::critical('An off-session merchant charge failed after the request left; left processing for the sweeper.', [
                'merchant_payment_id' => $id,
                'exception' => $failed::class,
            ]);

            return null;
        }

        $link = $this->apply($id, $context['account'], $payment->amount, $answer);

        // The guest was on a payment link's page (V6b): its outcome is the link's.
        $this->linkOutcomes->settled($id);
        $this->afterGuestPresent($id);

        return $link;
    }

    /**
     * The provider answered: the payment follows it. Anything of ours failing
     * now — after the money may have moved — leaves the payment `processing`
     * for the sweeper rather than an error the caller would retry.
     *
     * @return array{0: string, 1: Carbon}|null
     */
    private function apply(string $id, string $account, Money $amount, MerchantIntentReadback $answer): ?array
    {
        if ($answer->accountReference !== $account || $answer->livemode !== $this->tenants->mode()->isLive() || ! $answer->amount->equals($amount)) {
            Log::critical('An off-session merchant charge was answered for another account, world or amount; left processing.', [
                'merchant_payment_id' => $id,
            ]);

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

            return null;
        }

        $this->afterRefusal($id, $answer->state === MerchantIntentState::Failed ? $answer->failure : null);

        return $answer->state === MerchantIntentState::RequiresAction ? $this->openHostedPage($id, $answer->nextActionUrl) : null;
    }

    /**
     * V6b (review, BLOCKING): a cloned platform card's mandate is pending until
     * the first guest-present charge on it succeeded. Success puts it in force (the
     * provider attached the card with `setup_future_usage`); a charge that ended
     * without money takes the card and the mandate away again. In flight, or
     * waiting for the guest (`requires_action`), nothing changes — the sweeper
     * ends what stays pending past its deadline. Never throws: the payment is
     * already recorded.
     */
    private function afterGuestPresent(string $id): void
    {
        try {
            $payment = $this->payments->find($id);

            if ($payment === null || ! $payment->guestPresent || $payment->paymentMethod === null) {
                return;
            }

            $method = $payment->paymentMethod->id;

            match ($payment->status) {
                MerchantPaymentStatus::Succeeded, MerchantPaymentStatus::PartiallyRefunded, MerchantPaymentStatus::Refunded => $this->cards->activate($method),
                MerchantPaymentStatus::Failed, MerchantPaymentStatus::Canceled, MerchantPaymentStatus::Expired => $this->methods->abandonPending($method, 'first_charge_not_succeeded'),
                default => null,
            };
        } catch (Throwable $e) {
            Log::error('A cloned card could not follow its first charge; the sweeper decides.', ['merchant_payment_id' => $id, 'exception' => $e::class]);
        }
    }

    /**
     * A stolen card or a fraudulent charge: zero retries, and the card goes
     * at once (.claude/rules/payments.md; V4b review, B2).
     */
    private function afterRefusal(string $id, ?GatewayFailure $failure): void
    {
        if ($failure === null || ! $failure->mustDetach()) {
            return;
        }

        $method = $this->table('merchant_payments')->where('id', $id)->value('payment_method_id');

        if (! is_string($method)) {
            return;
        }

        try {
            $this->methods->revokeForFraud($method);
        } catch (Throwable $e) {
            Log::critical('A card refused as stolen or fraudulent could not be revoked.', [
                'merchant_payment_id' => $id,
                'exception' => $e::class,
            ]);
        }
    }

    /**
     * The guest the issuer wants back pays on a new hosted page on the
     * merchant's account (ADR 0012 2.), behind ventPay's own link, announced
     * once. The declined intent is canceled first, so only one object can
     * capture (S4); the page, its link and the event are recorded together
     * (S7). A page that does not open is logged and left to the sweeper.
     *
     * @return array{0: string, 1: Carbon}|null the link and when it ends
     */
    private function openHostedPage(string $id, ?string $nextActionUrl = null): ?array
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

            if ($payment->guestPresent) {
                // V6b: the guest is on ventPay's page with a card ventPay just cloned. The
                // challenge is completed on the INTENT'S own page — the one that saves the
                // card on success (`setup_future_usage`) — behind ventPay's `/r/` link; the
                // intent is NOT canceled and no Checkout is opened. The provider's event
                // settles it, and `afterGuestPresent` activates the mandate.
                if ($nextActionUrl === null) {
                    Log::warning('A guest-present charge wants the guest but the provider named no challenge page; the sweeper ends the pending card.', ['merchant_payment_id' => $id]);

                    return null;
                }

                // One live link per challenge: a replay or a repeated event does not mint another.
                if ($this->database->connection()->table('payment_action_links')->where('payment_id', $id)->where('expires_at', '>', Carbon::now())->exists()) {
                    return null;
                }

                // The link lives as long as the pending card does — no longer.
                $minutes = max(1, (int) $this->config->get('ventpay.connect.pending_clone_minutes', 120));

                $url = $this->database->connection()->transaction(function () use ($id, $nextActionUrl, $minutes): string {
                    $url = $this->links->issue($id, $nextActionUrl, false, $minutes);
                    $this->payments->requireAction($id, $url);

                    return $url;
                });

                return [$url, Carbon::now()->addMinutes($minutes)];
            }

            $gateway = $this->gatewayFor((string) $row->provider);

            if ($row->intent_reference !== null) {
                $gateway->cancelMerchantIntent((string) $row->account_reference, (string) $row->intent_reference, "merchant-payment:{$id}:cancel-intent");
            }

            $session = $gateway->createMerchantCheckout(new MerchantCheckoutRequest(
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

            $url = $this->database->connection()->transaction(function () use ($id, $session, $row): string {
                $this->payments->attachCheckout($id, $session->reference, (string) $row->account_reference);
                $url = $this->links->issue($id, $session->url);
                $this->payments->requireAction($id, $url);

                return $url;
            });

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
     * Flags a payment for a person, alerting once. Returns 1 the first time.
     */
    private function attention(string $id, string $why): int
    {
        if (! $this->payments->flagForAttention($id)) {
            return 0;
        }

        Log::critical("{$why}; a person decides.", ['merchant_payment_id' => $id]);

        return 1;
    }

    private function isGuestPresent(string $id): bool
    {
        return (bool) $this->table('merchant_payments')->where('id', $id)->value('guest_present');
    }

    private function cancelNotSent(string $id, Throwable $cause): void
    {
        try {
            $this->payments->moveTo($id, MerchantPaymentStatus::Canceled);
            $this->afterGuestPresent($id);
            // Nothing was sent: the caller's key may make a new attempt.
            $this->table('merchant_payments')->where('id', $id)->update(['request_key' => null, 'updated_at' => Carbon::now()]);
        } catch (Throwable $cancelFailed) {
            Log::critical('A merchant payment whose charge could not be sent could not be canceled.', [
                'merchant_payment_id' => $id,
                'cause' => $cause::class,
                'cancel_failure' => $cancelFailed::class,
            ]);
        }
    }

    private function inFlight(string $provider, string $accountReference): bool
    {
        return $this->table('merchant_payments')
            ->where('provider', $provider)
            ->where('account_reference', $accountReference)
            ->where('off_session', true)
            ->where('status', MerchantPaymentStatus::Processing->value)
            ->whereNull('intent_reference')
            ->where('created_at', '>', Carbon::now()->subMinutes(self::IN_FLIGHT_MINUTES))
            ->exists();
    }

    private function recoveryOwns(string $id): bool
    {
        return $this->table('merchant_payments')->where('id', $id)->whereNotNull('checkout_reference')->exists();
    }

    /**
     * Every refusal, before anything is written (ADR 0012 14. (a)).
     *
     * @return array{provider: string, account: string, customer: string, method: string, mandate: string}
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
                // A card the guest saved here, or a platform card ventPay cloned
                // here and the provider confirmed attached (V6b): never one
                // whose attachment is unknown.
                ->where(fn (Builder $q) => $q->where('scope', 'merchant')->orWhereNotNull('provider_attached_at'))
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

        if ($mandate === null || $mandate->revoked_at !== null || $mandate->pending_since !== null) {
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
            'mandate' => (string) $mandate->id,
        ];
    }

    /**
     * HUMAN-QUEUE #161 (owner decision, 2026-12-12: (b), default 1): a
     * mandate allows so many off-session charges a calendar day — the
     * Europe/Budapest day, the one the guest and the merchant live by. Every
     * charge on the mandate's cards counts unless it ended without taking
     * money (failed, canceled, expired); one still in flight counts. Must run
     * inside a transaction: the mandate's row is locked until the new charge
     * is written, so a concurrent charge waits and then counts this one.
     * Declined attempts have their own cap (#168), counted under the same lock.
     *
     * @param  Closure(): string  $record
     * @return string|MerchantPaymentView the new charge's id, or the one a same-key request recorded
     */
    private function withinDailyLimit(string $mandateId, ?string $requestKey, Closure $record): string|MerchantPaymentView
    {
        $mandate = $this->table('merchant_mandates')->where('id', $mandateId)->whereNull('revoked_at')->lockForUpdate()->first(['id', 'max_charges_per_day'])
            ?? throw MandateRequired::make();

        // Under the lock, once more: a concurrent request with the same key
        // may have recorded its charge while this one waited. Its charge is
        // the answer, never a mandate-exceeded for a charge that exists.
        if ($requestKey !== null && ($existing = $this->payments->findByRequestKey($requestKey)) !== null) {
            return $existing;
        }

        $dayStart = Carbon::now('Europe/Budapest')->startOfDay();

        $today = fn () => $this->table('merchant_payments')
            ->whereIn('payment_method_id', $this->table('merchant_payment_methods')->where('mandate_id', $mandateId)->select('id'))
            ->where('off_session', true)
            // The guest was on ventPay's page (V6b): not an off-session charge.
            ->where('guest_present', false)
            // Bound in UTC: the query binds a bare date-time, without its zone.
            ->where('created_at', '>=', $dayStart->copy()->utc())
            ->where('created_at', '<', $dayStart->copy()->addDay()->utc());

        // #168: declined attempts first — a card that keeps being declined is
        // not tried again today, whatever the success cap still allows. An
        // attempt still in flight counts as one that may yet be declined, so a
        // concurrent burst never takes more than the cap to the provider; it
        // stops blocking once it settles. The day is the attempt's created_at:
        // one started at 23:59 and declined at 00:01 counts for the earlier day.
        $declined = $today()->whereIn('status', [
            MerchantPaymentStatus::Failed->value,
            MerchantPaymentStatus::Processing->value,
            MerchantPaymentStatus::RequiresPaymentMethod->value,
        ])->count();

        if ($declined >= (int) config('ventpay.connect.mandate_failed_attempts_per_day')) {
            throw MandateExceeded::failedAttempts();
        }

        $charged = $today()
            ->whereNotIn('status', [MerchantPaymentStatus::Failed->value, MerchantPaymentStatus::Canceled->value, MerchantPaymentStatus::Expired->value])
            ->count();

        if ($charged >= (int) $mandate->max_charges_per_day) {
            throw MandateExceeded::dailyCharges();
        }

        return $record();
    }

    /**
     * A stranded charge's request, rebuilt from what was stored when it was
     * made — the same parameters, or the provider refuses the key — on the
     * account stored with the payment, not the merchant's current link. Null
     * when the guest's mandate no longer covers a charge (revoked, the card
     * detached) or the merchant can no longer charge: a replay then is not
     * the machine's decision (S3).
     *
     * @return array{provider: string, account: string, customer: string, method: string}|null
     */
    private function replayContext(string $id): ?array
    {
        $row = $this->table('merchant_payments')->where('id', $id)->first() ?? throw MerchantPaymentNotFound::for('payment');
        $method = $row->payment_method_id === null ? null
            : $this->table('merchant_payment_methods')->where('id', $row->payment_method_id)->whereNull('detached_at')
                // A guest-present first charge IS what attaches a cloned card (V6b);
                // any other charge needs the card attached and its mandate in force.
                ->when(! (bool) $row->guest_present, fn (Builder $q) => $q->where(fn (Builder $w) => $w->where('scope', 'merchant')->orWhereNotNull('provider_attached_at')))
                ->first();
        $mandate = $method === null ? null
            : $this->table('merchant_mandates')->where('id', $method->mandate_id)->whereNull('revoked_at')
                ->when(! (bool) $row->guest_present, fn (Builder $q) => $q->whereNull('pending_since'))->first();
        $merchant = $this->merchants->find((string) $row->merchant_id);
        $customer = $this->table('merchant_customers')
            ->where('merchant_id', $row->merchant_id)
            ->where('customer_id', $row->customer_id)
            ->value('provider_reference');

        if ($method === null || $mandate === null || $merchant === null || ! $merchant->chargesEnabled || $merchant->status->isFinal()
            || ! is_string($customer) || $row->account_reference === null) {
            return null;
        }

        return [
            'provider' => (string) $row->provider,
            'account' => (string) $row->account_reference,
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
