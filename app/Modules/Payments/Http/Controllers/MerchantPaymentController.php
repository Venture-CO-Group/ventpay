<?php

declare(strict_types=1);

namespace App\Modules\Payments\Http\Controllers;

use App\Http\Problem\Problem;
use App\Modules\Customers\Domain\Contracts\Customers;
use App\Modules\Payments\Domain\Contracts\MerchantCharges;
use App\Modules\Payments\Domain\Contracts\MerchantCheckouts;
use App\Modules\Payments\Domain\Contracts\MerchantPayments;
use App\Modules\Payments\Domain\Contracts\MerchantRefunds;
use App\Modules\Payments\Domain\Contracts\Merchants;
use App\Modules\Payments\Domain\MerchantPayment\MandateOffer;
use App\Modules\Payments\Domain\MerchantPayment\MerchantChargeStart;
use App\Modules\Payments\Domain\MerchantPayment\MerchantCheckoutStart;
use App\Modules\Payments\Domain\MerchantPayment\MerchantPaymentPurpose;
use App\Modules\Payments\Domain\MerchantPayment\MerchantPaymentStatus;
use App\Modules\Payments\Domain\MerchantPayment\MerchantPaymentView;
use App\Modules\Payments\Domain\MerchantPayment\MerchantRefundReason;
use App\Modules\Payments\Domain\MerchantPayment\MerchantRefundView;
use App\Modules\Platform\Domain\Contracts\Currencies;
use App\Modules\Platform\Domain\Contracts\CurrentActor;
use App\Modules\Platform\Domain\Contracts\TenantReturnOrigins;
use App\Modules\Platform\Domain\Money\Money;
use App\Modules\Platform\Domain\Money\MoneyDisplay;
use App\Modules\Platform\Domain\Money\UnknownCurrency;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use InvalidArgumentException;

/**
 * `/v1/merchant-payments` (Connect V4a, ADR 0012 2., 7.): a guest pays a
 * merchant on the provider's hosted page, on the merchant's own account —
 * or, since V4b, is charged off-session on a card saved at that merchant
 * (`off_session`, `payment_method`; ADR 0012 14. (a)).
 *
 * The platform fee is never the caller's (ADR 0012 2.). A merchant another
 * app owns, or a foreign tenant's, is a 404 — the same answer as one that
 * does not exist.
 */
final class MerchantPaymentController
{
    /** `<app-prefix>:<opaque-id>`, the customer_ref rule (`ExternalRef`). */
    private const EXTERNAL_REF = '/^[a-z][a-z0-9-]*:[A-Za-z0-9._-]{1,128}\z/';

    /** Guest PII has no place in the mandate text or the external_ref (PLAN 5., V4). */
    private const EMAIL = '/[^\s@]+@[^\s@]+\.[^\s@]+/';

    public function __construct(
        private readonly MerchantCheckouts $checkouts,
        private readonly MerchantCharges $charges,
        private readonly MerchantPayments $payments,
        private readonly MerchantRefunds $refunds,
        private readonly Merchants $merchants,
        private readonly Customers $customers,
        private readonly Currencies $currencies,
        private readonly CurrentActor $actors,
        private readonly TenantReturnOrigins $returnOrigins,
    ) {}

    public function store(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'merchant' => ['required', 'string', 'uuid'],
            'customer_ref' => ['required', 'string', 'max:140', 'regex:'.self::EXTERNAL_REF],
            'amount' => ['required', 'array'],
            'amount.amount_minor' => ['required', 'integer', 'min:1'],
            'amount.currency' => ['required', 'string', 'size:3'],
            'purpose' => ['required', Rule::enum(MerchantPaymentPurpose::class)],
            'description' => ['sometimes', 'nullable', 'string', 'max:255'],
            // V4b: off-session charges to a card saved at this merchant.
            'off_session' => ['sometimes', 'boolean'],
            'payment_method' => ['sometimes', 'nullable', 'string', 'uuid'],
            'save_payment_method_for' => ['sometimes', 'string', 'in:off_session,none'],
            'mandate' => ['required_if:save_payment_method_for,off_session', 'array'],
            'mandate.text_version' => ['required_with:mandate', 'string', 'max:64'],
            'mandate.text' => ['required_with:mandate', 'string', 'max:'.MandateOffer::TEXT_LIMIT, 'not_regex:'.self::EMAIL],
            'mandate.purposes' => ['required_with:mandate', 'array', 'min:1'],
            'mandate.purposes.*' => ['distinct', Rule::enum(MerchantPaymentPurpose::class)],
            'mandate.max_amount' => ['required_with:mandate', 'array'],
            'mandate.max_amount.amount_minor' => ['required_with:mandate', 'integer', 'min:1'],
            'mandate.max_amount.currency' => ['required_with:mandate', 'string', 'size:3'],
            'mandate.max_charges_per_day' => ['sometimes', 'integer', 'min:1', 'max:'.MandateOffer::MAX_CHARGES_PER_DAY],
            'success_url' => ['required', 'string', 'url:https', 'max:2048'],
            'cancel_url' => ['required', 'string', 'url:https', 'max:2048'],
            'metadata' => ['sometimes', 'array'],
            'metadata.external_ref' => ['sometimes', 'nullable', 'string', 'max:255', 'not_regex:'.self::EMAIL],
        ]);

        $offSession = (bool) ($validated['off_session'] ?? false);
        $this->assertOffSessionFields($offSession, $validated);

        $merchant = $this->merchants->find($validated['merchant']);

        if ($merchant === null) {
            return self::merchantNotFound();
        }

        $this->assertReturnAllowed($validated);

        $amount = $this->money($validated['amount'], 'amount');

        if ($offSession) {
            return $this->charge($request, $validated, $merchant->id, $merchant->displayName, $amount);
        }

        $saving = ($validated['save_payment_method_for'] ?? 'none') === 'off_session';
        $offer = null;

        if ($saving) {
            $ceiling = $this->money($validated['mandate']['max_amount'], 'mandate.max_amount');

            if (! $ceiling->currency->is($amount->currency)) {
                throw ValidationException::withMessages(['mandate.max_amount.currency' => 'The ceiling is in the payment\'s currency.']);
            }

            $offer = new MandateOffer(
                textVersion: $validated['mandate']['text_version'],
                text: $validated['mandate']['text'],
                purposes: array_values(array_map(fn (string $p): MerchantPaymentPurpose => MerchantPaymentPurpose::from($p), $validated['mandate']['purposes'])),
                maxAmount: $ceiling,
                maxChargesPerDay: (int) ($validated['mandate']['max_charges_per_day'] ?? MandateOffer::DEFAULT_CHARGES_PER_DAY),
            );
        } elseif (isset($validated['mandate'])) {
            throw ValidationException::withMessages(['mandate' => 'A mandate is given only with save_payment_method_for: off_session.']);
        }

        // Before anything of ours is written — the guest included: a refused
        // payment leaves no customer behind.
        $this->checkouts->assertCanStart($merchant->id);

        // The guest is a platform customer known by the app's own reference;
        // a new one is named by that reference — no guest PII (PLAN 5., V4).
        $customer = $this->customers->findByExternalRef($validated['customer_ref']);

        if ($customer !== null && ! $this->customers->visibleToCaller($customer->id)) {
            return self::unknownReference('customer_ref');
        }

        $customer ??= $this->customers->create($validated['customer_ref'], null, $validated['customer_ref']);

        $started = $this->checkouts->start(new MerchantCheckoutStart(
            merchantId: $merchant->id,
            customerId: $customer->id,
            purpose: MerchantPaymentPurpose::from($validated['purpose']),
            amount: $amount,
            description: (string) ($validated['description'] ?? $merchant->displayName),
            successUrl: $validated['success_url'],
            cancelUrl: $validated['cancel_url'],
            externalRef: $validated['metadata']['external_ref'] ?? null,
            mandateOffer: $offer,
        ));

        return response()->json(['data' => $this->shape($started->payment, [
            'type' => 'redirect',
            'redirect_url' => $started->redirectUrl,
            'action_url' => null,
            'expires_at' => $started->expiresAt->toIso8601ZuluString(),
        ])], 201);
    }

    /**
     * An off-session charge (V4b). The guest must already be known — and
     * visible to this caller — with a card saved at this merchant: nothing is
     * created for an unknown one.
     *
     * @param  array<string, mixed>  $validated
     */
    private function charge(Request $request, array $validated, string $merchantId, string $merchantName, Money $amount): JsonResponse
    {
        $customer = $this->customers->findByExternalRef($validated['customer_ref']);

        if ($customer === null || ! $this->customers->visibleToCaller($customer->id)) {
            return self::unknownReference('customer_ref');
        }

        $charged = $this->charges->charge(new MerchantChargeStart(
            merchantId: $merchantId,
            customerId: $customer->id,
            paymentMethodId: (string) $validated['payment_method'],
            purpose: MerchantPaymentPurpose::from($validated['purpose']),
            amount: $amount,
            description: (string) ($validated['description'] ?? $merchantName),
            successUrl: $validated['success_url'],
            cancelUrl: $validated['cancel_url'],
            externalRef: $validated['metadata']['external_ref'] ?? null,
            requestKey: $this->requestKey($request),
        ));

        $payment = $charged->payment;

        if ($payment->status === MerchantPaymentStatus::Failed) {
            // The payment exists, failed; the caller finds it by `instance`.
            return Problem::response(402, 'payment-declined', 'Payment declined.', 'The off-session charge was refused.', [
                'instance' => '/v1/merchant-payments/'.$payment->id,
                'failure_code' => $payment->failureCode?->value,
            ]);
        }

        return response()->json(['data' => $this->shape($payment, $charged->actionUrl === null ? null : [
            'type' => 'authenticate',
            'redirect_url' => null,
            'action_url' => $charged->actionUrl,
            'expires_at' => $charged->actionExpiresAt?->toIso8601ZuluString(),
        ])], 201);
    }

    /**
     * V5a (ADR 0012 7.; V4a security review S2): the provider's page sends the
     * guest back only to an origin on the tenant's allow-list for this world.
     * An empty list allows nothing. Refused before anything is written.
     *
     * @param  array<string, mixed>  $validated
     */
    private function assertReturnAllowed(array $validated): void
    {
        $refused = [];

        foreach (['success_url', 'cancel_url'] as $field) {
            if (! $this->returnOrigins->allows((string) $validated[$field])) {
                $refused[$field] = 'The address\'s origin is not on the tenant\'s allowed return origins.';
            }
        }

        if ($refused !== []) {
            throw ValidationException::withMessages($refused);
        }
    }

    /**
     * `off_session` and `payment_method` go together, and an off-session
     * charge saves nothing.
     *
     * @param  array<string, mixed>  $validated
     */
    private function assertOffSessionFields(bool $offSession, array $validated): void
    {
        $card = $validated['payment_method'] ?? null;

        if ($offSession && ($card === null || $card === '')) {
            throw ValidationException::withMessages(['payment_method' => 'An off-session charge names the saved card.']);
        }

        if (! $offSession && $card !== null) {
            throw ValidationException::withMessages(['payment_method' => 'A saved card is charged off-session only.']);
        }

        if ($offSession && ($validated['save_payment_method_for'] ?? 'none') !== 'none') {
            throw ValidationException::withMessages(['save_payment_method_for' => 'An off-session charge saves no card.']);
        }

        if ($offSession && isset($validated['mandate'])) {
            throw ValidationException::withMessages(['mandate' => 'An off-session charge carries no new mandate.']);
        }
    }

    public function index(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'merchant' => ['sometimes', 'string', 'uuid'],
            'external_ref' => ['sometimes', 'string', 'max:255'],
            'customer_ref' => ['sometimes', 'string', 'max:255'],
            'limit' => ['sometimes', 'integer', 'min:1', 'max:200'],
            'cursor' => ['sometimes', 'string', 'max:256'],
        ]);

        $limit = (int) ($validated['limit'] ?? 50);
        $customerId = null;

        if (isset($validated['customer_ref'])) {
            // The same answer as `store`: a reference this caller may not use,
            // or one that names nobody, is not a filter (ADR 0012 14. (b)).
            $customer = $this->customers->findByExternalRef($validated['customer_ref']);

            if ($customer === null || ! $this->customers->visibleToCaller($customer->id)) {
                return self::unknownReference('customer_ref');
            }

            $customerId = $customer->id;
        }

        try {
            $page = $this->payments->page(
                merchantId: $validated['merchant'] ?? null,
                externalRef: $validated['external_ref'] ?? null,
                customerId: $customerId,
                cursor: $validated['cursor'] ?? null,
                limit: $limit,
            );
        } catch (InvalidArgumentException) {
            throw ValidationException::withMessages(['cursor' => 'The cursor is not usable.']);
        }

        return response()->json([
            'data' => array_map(fn (MerchantPaymentView $p): array => $this->shape($p, null), $page->payments),
            'meta' => ['next_cursor' => $page->nextCursor, 'limit' => $limit],
        ]);
    }

    public function show(string $payment): JsonResponse
    {
        $found = $this->payments->findVisible($payment);

        return $found === null
            ? Problem::response(404, 'merchant-payment-not-found', 'No such merchant payment.', 'No merchant payment with that id is visible to this caller.')
            : response()->json(['data' => $this->shape($found, null)]);
    }

    /**
     * `POST /v1/merchant-payments/{id}/refunds` (V4b): all of what is left,
     * or part of it. No limit and no step-up on the machine path (#133): the
     * scope is the grant. Pending — the provider did not answer — is a 201
     * like any other; the provider's event or the sweeper settles it.
     */
    public function refund(Request $request, string $payment): JsonResponse
    {
        $found = $this->payments->findVisible($payment);

        if ($found === null) {
            return Problem::response(404, 'merchant-payment-not-found', 'No such merchant payment.', 'No merchant payment with that id is visible to this caller.');
        }

        $validated = $request->validate([
            'amount' => ['sometimes', 'array:amount_minor,currency'],
            'amount.amount_minor' => ['required_with:amount', 'integer', 'min:1'],
            'amount.currency' => ['required_with:amount', 'string', 'size:3'],
            'reason' => ['sometimes', 'nullable', Rule::enum(MerchantRefundReason::class)],
        ]);

        /** @var array{amount_minor: int, currency: string}|null $amount */
        $amount = $validated['amount'] ?? null;
        $reason = isset($validated['reason']) ? MerchantRefundReason::from((string) $validated['reason']) : null;

        $refund = $this->refunds->refund($found->id, $amount === null ? null : $this->money($amount, 'amount'), $reason, $this->requestKey($request));

        return response()->json(['data' => $this->refundShape($refund)], 201);
    }

    /**
     * A payment's refunds, every status — a refused one too, which no event
     * announces (V4b review, S12).
     */
    public function refunds(string $payment): JsonResponse
    {
        $found = $this->payments->findVisible($payment);

        if ($found === null) {
            return Problem::response(404, 'merchant-payment-not-found', 'No such merchant payment.', 'No merchant payment with that id is visible to this caller.');
        }

        return response()->json([
            'data' => array_map(fn (MerchantRefundView $r): array => $this->refundShape($r), $this->payments->refundsOf($found->id)),
        ]);
    }

    /**
     * The caller's Idempotency-Key, bound to the record it made, so a retry
     * after a crash finds that record (V4b review, B1). Hashed with the
     * caller, as the idempotency store's fingerprint is (HUMAN-QUEUE #157):
     * two apps of one tenant sending the same deterministic key each get
     * their own record, never the other's. The middleware has already
     * required the key on every write.
     */
    private function requestKey(Request $request): ?string
    {
        $key = $request->header('Idempotency-Key');

        if (! is_string($key) || $key === '') {
            return null;
        }

        $actor = $this->actors->actor();

        return hash('sha256', $actor->type.':'.($actor->id ?? '').'|'.$key);
    }

    /**
     * @return array<string, mixed>
     */
    private function refundShape(MerchantRefundView $refund): array
    {
        $locale = MoneyDisplay::requestLocale();

        return [
            'id' => $refund->id,
            'merchant_payment_id' => $refund->paymentId,
            'amount' => $refund->amount->toArrayLocalized($locale),
            'platform_fee_refunded' => $refund->platformFeeRefunded->toArrayLocalized($locale),
            'status' => $refund->status->value,
            'origin' => $refund->origin->value,
            'reason' => $refund->reason?->value,
            'created_at' => Carbon::instance($refund->createdAt)->toIso8601ZuluString(),
        ];
    }

    /**
     * @param  array<string, mixed>|null  $nextAction  only in the first answer
     * @return array<string, mixed>
     */
    private function shape(MerchantPaymentView $payment, ?array $nextAction): array
    {
        $locale = MoneyDisplay::requestLocale();
        $method = $payment->paymentMethod;

        return [
            'id' => $payment->id,
            'merchant_id' => $payment->merchantId,
            'customer_id' => $payment->customerId,
            'purpose' => $payment->purpose->value,
            'status' => $payment->status->value,
            'amount' => $payment->amount->toArrayLocalized($locale),
            'amount_refunded' => $payment->amountRefunded->toArrayLocalized($locale),
            'platform_fee' => $payment->platformFee->toArrayLocalized($locale),
            'provider_fee' => null,
            'off_session' => $payment->offSession,
            'next_action' => $nextAction,
            'payment_method' => $method === null ? null : [
                'id' => $method->id,
                'type' => 'card',
                'brand' => $method->brand->value,
                'last4' => $method->last4,
                'exp_month' => $method->expMonth,
                'exp_year' => $method->expYear,
                'scope' => $method->scope,
                'mandate_recorded_at' => Carbon::instance($method->mandateRecordedAt)->toIso8601ZuluString(),
            ],
            'failure_code' => $payment->failureCode?->value,
            'disputed' => $payment->disputed,
            'external_ref' => $payment->externalRef,
            'created_at' => Carbon::instance($payment->createdAt)->toIso8601ZuluString(),
            'succeeded_at' => $payment->succeededAt === null ? null : Carbon::instance($payment->succeededAt)->toIso8601ZuluString(),
        ];
    }

    /**
     * @param  array{amount_minor: int, currency: string}  $input
     */
    private function money(array $input, string $field): Money
    {
        try {
            return Money::of((int) $input['amount_minor'], $this->currencies->get(strtoupper((string) $input['currency'])));
        } catch (UnknownCurrency) {
            throw ValidationException::withMessages(["{$field}.currency" => 'Not a supported currency.']);
        }
    }

    private static function merchantNotFound(): JsonResponse
    {
        return Problem::response(404, 'merchant-not-found', 'No such merchant.', 'No merchant with that id is visible to this caller.');
    }

    private static function unknownReference(string $field): JsonResponse
    {
        return Problem::response(422, 'unknown-reference', 'Unknown reference.', "The {$field} does not name anything this caller may use.");
    }
}
