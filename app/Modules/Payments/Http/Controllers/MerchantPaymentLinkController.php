<?php

declare(strict_types=1);

namespace App\Modules\Payments\Http\Controllers;

use App\Http\Problem\Problem;
use App\Modules\Customers\Domain\Contracts\Customers;
use App\Modules\Payments\Domain\Contracts\MerchantCheckouts;
use App\Modules\Payments\Domain\Contracts\MerchantPaymentLinks;
use App\Modules\Payments\Domain\Contracts\Merchants;
use App\Modules\Payments\Domain\MerchantPayment\MandateOffer;
use App\Modules\Payments\Domain\MerchantPayment\MerchantPaymentPurpose;
use App\Modules\Payments\Domain\PaymentLink\MerchantPaymentLinkDraft;
use App\Modules\Payments\Domain\PaymentLink\MerchantPaymentLinkNotFound;
use App\Modules\Payments\Domain\PaymentLink\MerchantPaymentLinkView;
use App\Modules\Platform\Domain\Contracts\Currencies;
use App\Modules\Platform\Domain\Contracts\CurrentActor;
use App\Modules\Platform\Domain\Money\Money;
use App\Modules\Platform\Domain\Money\MoneyDisplay;
use App\Modules\Platform\Domain\Money\UnknownCurrency;
use Illuminate\Contracts\Config\Repository;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * `/v1/merchant-payment-links` (Connect V4c, ADR 0012 7.): a link the
 * merchant's staff send a guest — by e-mail, by text — to pay a deposit for
 * a booking made on the phone. The address comes back once; the guest sees
 * the merchant's name, the amount and the purpose, and accepts any mandate
 * on the page themselves.
 *
 * Prefix-filtered like every merchant endpoint (ADR 0012 14. (b)): a foreign
 * merchant is a 404, a foreign guest a 422 `unknown-reference`.
 */
final class MerchantPaymentLinkController
{
    /** `<app-prefix>:<opaque-id>`, the customer_ref rule (`ExternalRef`). */
    private const EXTERNAL_REF = '/^[a-z][a-z0-9-]*:[A-Za-z0-9._-]{1,128}\z/';

    /** Guest PII has no place in what the page shows or the reference (PLAN 5., V4). */
    private const EMAIL = '/[^\s@]+@[^\s@]+\.[^\s@]+/';

    public function __construct(
        private readonly MerchantPaymentLinks $links,
        private readonly MerchantCheckouts $checkouts,
        private readonly Merchants $merchants,
        private readonly Customers $customers,
        private readonly Currencies $currencies,
        private readonly CurrentActor $actors,
        private readonly Repository $config,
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
            'description' => ['sometimes', 'nullable', 'string', 'max:255', 'not_regex:'.self::EMAIL],
            'expires_at' => ['sometimes', 'date'],
            'save_payment_method_for' => ['sometimes', 'string', 'in:off_session,none'],
            // V6b: offer the guest's own saved cards on the page; only with the mandate.
            'offer_saved_cards' => ['sometimes', 'boolean'],
            'mandate' => ['required_if:save_payment_method_for,off_session', 'array'],
            'mandate.text_version' => ['required_with:mandate', 'string', 'max:64'],
            'mandate.text' => ['required_with:mandate', 'string', 'max:'.MandateOffer::PAGE_TEXT_LIMIT, 'not_regex:'.self::EMAIL],
            'mandate.purposes' => ['required_with:mandate', 'array', 'min:1'],
            'mandate.purposes.*' => ['distinct', Rule::enum(MerchantPaymentPurpose::class)],
            'mandate.max_amount' => ['required_with:mandate', 'array'],
            'mandate.max_amount.amount_minor' => ['required_with:mandate', 'integer', 'min:1'],
            'mandate.max_amount.currency' => ['required_with:mandate', 'string', 'size:3'],
            'mandate.max_charges_per_day' => ['sometimes', 'integer', 'min:1', 'max:'.MandateOffer::MAX_CHARGES_PER_DAY],
            'metadata' => ['sometimes', 'array'],
            'metadata.external_ref' => ['sometimes', 'nullable', 'string', 'max:255', 'not_regex:'.self::EMAIL],
        ]);

        $expiresAt = $this->expiresAt($validated['expires_at'] ?? null);

        $merchant = $this->merchants->find($validated['merchant']);

        if ($merchant === null) {
            return Problem::response(404, 'merchant-not-found', 'No such merchant.', 'No merchant with that id is visible to this caller.');
        }

        $amount = $this->money($validated['amount'], 'amount');
        $offer = null;

        if (($validated['save_payment_method_for'] ?? 'none') === 'off_session') {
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

        $offerSavedCards = (bool) ($validated['offer_saved_cards'] ?? false);

        if ($offerSavedCards && $offer === null) {
            // A card is never shared with a merchant without the guest's consent to a mandate.
            throw ValidationException::withMessages(['offer_saved_cards' => 'Saved cards are offered only with save_payment_method_for: off_session and a mandate.']);
        }

        // Before anything of ours is written — the guest included.
        $this->checkouts->assertCanStart($merchant->id);

        // The prefix first: a foreign reference is refused before it is
        // looked up, whether or not it exists.
        $this->customers->assertExternalRefAllowed($validated['customer_ref']);
        $customer = $this->customers->findByExternalRef($validated['customer_ref']);

        if ($customer !== null && ! $this->customers->visibleToCaller($customer->id)) {
            return Problem::response(422, 'unknown-reference', 'Unknown reference.', 'The customer_ref does not name anything this caller may use.');
        }

        $customer ??= $this->customers->create($validated['customer_ref'], null, $validated['customer_ref']);

        $issued = $this->links->create(new MerchantPaymentLinkDraft(
            merchantId: $merchant->id,
            customerId: $customer->id,
            purpose: MerchantPaymentPurpose::from($validated['purpose']),
            amount: $amount,
            description: $validated['description'] ?? null,
            externalRef: $validated['metadata']['external_ref'] ?? null,
            mandateOffer: $offer,
            expiresAt: $expiresAt->toDateTimeImmutable(),
            requestKey: $this->requestKey($request),
            requestHash: $this->requestHash($validated),
            offerSavedCards: $offerSavedCards,
        ));

        return response()->json(['data' => $this->shape($issued->link, $issued->url)], 201);
    }

    public function revoke(string $link): JsonResponse
    {
        try {
            $revoked = $this->links->revoke($link);
        } catch (MerchantPaymentLinkNotFound) {
            return Problem::response(404, 'merchant-payment-link-not-found', 'No such payment link.', 'No payment link with that id is visible to this caller.');
        }

        return response()->json(['data' => $this->shape($revoked, null)]);
    }

    /** In the future, and at most the ceiling away (ADR 0012 7.: 14 days). */
    private function expiresAt(?string $given): Carbon
    {
        $now = Carbon::now();
        $ceiling = $now->copy()->addDays((int) $this->config->get('ventpay.connect.payment_link_max_days', 14));

        if ($given === null) {
            return $now->copy()->addDays((int) $this->config->get('ventpay.connect.payment_link_default_days', 7));
        }

        $at = Carbon::parse($given);

        if (! $at->isAfter($now) || $at->isAfter($ceiling)) {
            throw ValidationException::withMessages(['expires_at' => 'A payment link expires in the future, and within 14 days.']);
        }

        return $at;
    }

    /**
     * The caller's Idempotency-Key, hashed with the caller (HUMAN-QUEUE #157):
     * bound to the link, so a retry gets the same link and never a second.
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
     * The validated body, key order aside (review SHOULD 4): merchant,
     * customer, amount, purpose, text, mandate and expiry as asked.
     *
     * @param  array<string, mixed>  $validated
     */
    private function requestHash(array $validated): string
    {
        $canonical = function (mixed $value) use (&$canonical): mixed {
            if (! is_array($value)) {
                return $value;
            }

            if (! array_is_list($value)) {
                ksort($value);
            }

            return array_map($canonical, $value);
        };

        return hash('sha256', (string) json_encode($canonical($validated), JSON_THROW_ON_ERROR));
    }

    /** @return array<string, mixed> */
    private function shape(MerchantPaymentLinkView $link, ?string $url): array
    {
        return [
            'id' => $link->id,
            'merchant_id' => $link->merchantId,
            'status' => $link->status->value,
            'amount' => $link->amount->toArrayLocalized(MoneyDisplay::requestLocale()),
            'purpose' => $link->purpose->value,
            'merchant_payment_id' => $link->merchantPaymentId,
            'expires_at' => Carbon::instance($link->expiresAt)->toIso8601ZuluString(),
            'url' => $url,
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
}
