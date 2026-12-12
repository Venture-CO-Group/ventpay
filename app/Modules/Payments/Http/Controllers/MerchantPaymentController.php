<?php

declare(strict_types=1);

namespace App\Modules\Payments\Http\Controllers;

use App\Http\Problem\Problem;
use App\Modules\Customers\Domain\Contracts\Customers;
use App\Modules\Payments\Domain\Contracts\MerchantCheckouts;
use App\Modules\Payments\Domain\Contracts\MerchantPayments;
use App\Modules\Payments\Domain\Contracts\Merchants;
use App\Modules\Payments\Domain\MerchantPayment\MandateOffer;
use App\Modules\Payments\Domain\MerchantPayment\MerchantCheckoutStart;
use App\Modules\Payments\Domain\MerchantPayment\MerchantPaymentPurpose;
use App\Modules\Payments\Domain\MerchantPayment\MerchantPaymentView;
use App\Modules\Platform\Domain\Contracts\Currencies;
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
 * merchant on the provider's hosted page, on the merchant's own account.
 *
 * Off-session charges (`off_session`, `payment_method`) are V4b's and are
 * refused here. The platform fee is never the caller's (ADR 0012 2.). A
 * merchant another app owns, or a foreign tenant's, is a 404 — the same
 * answer as one that does not exist.
 */
final class MerchantPaymentController
{
    /** `<app-prefix>:<opaque-id>`, the customer_ref rule (`ExternalRef`). */
    private const EXTERNAL_REF = '/^[a-z][a-z0-9-]*:[A-Za-z0-9._-]{1,128}\z/';

    /** Guest PII has no place in the mandate text or the external_ref (PLAN 5., V4). */
    private const EMAIL = '/[^\s@]+@[^\s@]+\.[^\s@]+/';

    public function __construct(
        private readonly MerchantCheckouts $checkouts,
        private readonly MerchantPayments $payments,
        private readonly Merchants $merchants,
        private readonly Customers $customers,
        private readonly Currencies $currencies,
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
            // V4b: off-session charges to a saved card.
            'off_session' => ['sometimes', 'boolean', 'declined'],
            'payment_method' => ['prohibited'],
            'save_payment_method_for' => ['sometimes', 'string', 'in:off_session,none'],
            'mandate' => ['required_if:save_payment_method_for,off_session', 'array'],
            'mandate.text_version' => ['required_with:mandate', 'string', 'max:64'],
            'mandate.text' => ['required_with:mandate', 'string', 'max:'.MandateOffer::TEXT_LIMIT, 'not_regex:'.self::EMAIL],
            'mandate.purposes' => ['required_with:mandate', 'array', 'min:1'],
            'mandate.purposes.*' => ['distinct', Rule::enum(MerchantPaymentPurpose::class)],
            'mandate.max_amount' => ['required_with:mandate', 'array'],
            'mandate.max_amount.amount_minor' => ['required_with:mandate', 'integer', 'min:1'],
            'mandate.max_amount.currency' => ['required_with:mandate', 'string', 'size:3'],
            'success_url' => ['required', 'string', 'url:https', 'max:2048'],
            'cancel_url' => ['required', 'string', 'url:https', 'max:2048'],
            'metadata' => ['sometimes', 'array'],
            'metadata.external_ref' => ['sometimes', 'nullable', 'string', 'max:255', 'not_regex:'.self::EMAIL],
        ]);

        $merchant = $this->merchants->find($validated['merchant']);

        if ($merchant === null) {
            return self::merchantNotFound();
        }

        $amount = $this->money($validated['amount'], 'amount');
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
