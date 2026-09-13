<?php

declare(strict_types=1);

namespace App\Modules\Payments\Infrastructure\Stripe;

use App\Modules\Payments\Domain\Contracts\PaymentGateway;
use App\Modules\Payments\Domain\Gateway\GatewayCallFailed;
use App\Modules\Payments\Domain\Gateway\GatewayCapabilities;
use App\Modules\Payments\Domain\Gateway\GatewayContradiction;
use App\Modules\Payments\Domain\Gateway\GatewayEvent;
use App\Modules\Payments\Domain\Gateway\OffSessionRequest;
use App\Modules\Payments\Domain\Gateway\PaymentIntentRequest;
use App\Modules\Payments\Domain\Gateway\PaymentIntentResult;
use App\Modules\Payments\Domain\Gateway\PaymentIntentStatus;
use App\Modules\Payments\Domain\Gateway\RefundRequest;
use App\Modules\Payments\Domain\Gateway\RefundResult;
use App\Modules\Payments\Domain\Gateway\SetupIntentRequest;
use App\Modules\Payments\Domain\Gateway\SetupIntentResult;
use App\Modules\Payments\Domain\Gateway\WebhookVerification;
use App\Modules\Platform\Domain\Money\Money;
use Illuminate\Support\Carbon;
use InvalidArgumentException;
use JsonException;

/**
 * Stripe, behind the core's own interface.
 *
 * Nothing Stripe-shaped crosses back out: not a field name, not a status
 * string, not an error code. That is the seventh prohibition, and it is also
 * the only reason a second provider is an adapter rather than a rewrite.
 *
 * The HUF conversion (specifikáció 6.2) lives in {@see StripeAmountMapper} and
 * the refusal vocabulary in {@see StripeErrorMapper}; this class is the shape
 * of the conversation.
 */
final class StripeGateway implements PaymentGateway
{
    public function __construct(
        private readonly StripeClient $client,
        private readonly StripeAmountMapper $amounts,
        private readonly StripeErrorMapper $errors,
        private readonly StripeWebhookVerifier $webhooks,
    ) {}

    public function capabilities(): GatewayCapabilities
    {
        // What this adapter actually implements, not what Stripe can do.
        // `payout_reporting` and `delayed_capture` are Stripe features with no
        // code here, and a capability claimed without an implementation is a
        // caller finding out at the worst moment.
        return new GatewayCapabilities([
            'recurring', 'mit', 'three_ds', 'partial_refund', 'multi_currency',
        ]);
    }

    public function createSetupIntent(SetupIntentRequest $request): SetupIntentResult
    {
        $payload = [
            'customer' => $request->customerReference,
            'usage' => 'off_session',
            'payment_method_types' => ['card'],
        ];

        if ($request->returnUrl !== null) {
            $payload['return_url'] = $request->returnUrl;
        }

        $body = $this->client->post('setup_intents', $payload, 'setup_intent', $request->idempotencyKey);

        return new SetupIntentResult(
            reference: $this->reference($body, 'setup_intent'),
            status: $this->status($body),
            clientSecret: $this->string($body, 'client_secret'),
        );
    }

    public function createPaymentIntent(PaymentIntentRequest $request): PaymentIntentResult
    {
        $payload = [
            'amount' => $this->amounts->toStripe($request->amount),
            'currency' => $this->amounts->currencyFor($request->amount),
            'customer' => $request->customerReference,
            'payment_method_types' => ['card'],
        ];

        if ($request->paymentMethodToken !== null) {
            $payload['payment_method'] = $request->paymentMethodToken;
            $payload['confirm'] = 'true';
        }

        if ($request->description !== null) {
            $payload['description'] = $request->description;
        }

        $body = $this->client->post('payment_intents', $payload, 'payment_intent', $request->idempotencyKey);

        return $this->intentResult($body, $request->amount);
    }

    public function confirmOffSession(OffSessionRequest $request): PaymentIntentResult
    {
        // One call, not create-then-confirm: two calls mean two idempotency
        // keys and a window where the first succeeded and the second did not,
        // which is a charge nobody can find.
        $body = $this->client->post('payment_intents', [
            'amount' => $this->amounts->toStripe($request->amount),
            'currency' => $this->amounts->currencyFor($request->amount),
            'customer' => $request->customerReference,
            'payment_method' => $request->paymentMethodToken,
            'confirm' => 'true',
            // Merchant-initiated: the customer is not here to answer a
            // challenge, and saying so is what lets the issuer apply the
            // exemption the mandate was taken for.
            'off_session' => 'true',
            'mandate' => $request->mandateReference,
        ], 'payment_intent', $request->idempotencyKey);

        return $this->intentResult($body, $request->amount);
    }

    public function refund(RefundRequest $request): RefundResult
    {
        $body = $this->client->post('refunds', [
            'payment_intent' => $request->paymentReference,
            'amount' => $this->amounts->toStripe($request->amount),
        ] + ($request->reason === null ? [] : ['metadata' => ['reason' => $request->reason]]),
            'refund', $request->idempotencyKey);

        $failure = $this->client->failureIn($body, $this->errors);

        if ($failure !== null) {
            return new RefundResult(
                reference: '',
                amount: $request->amount,
                status: PaymentIntentStatus::Failed,
                failureCode: $failure->value,
            );
        }

        return new RefundResult(
            reference: $this->reference($body, 'refund'),
            amount: $this->settledAmount($body, $request->amount),
            status: $this->refundStatus($body),
        );
    }

    public function detachPaymentMethod(string $token): void
    {
        // The token comes from the browser in the normal Stripe.js flow, and
        // it is about to become part of a URL path. A `../` in it resolves,
        // per RFC 3986, to a different endpoint entirely — `/v1/charges/ch_x
        // /detach` — and a `?` pushes `/detach` into the query string, so the
        // request reaches the payment method's *read* endpoint instead.
        //
        // Underscores are allowed: `pm_card_visa` is Stripe's own sandbox
        // token, and an alphanumeric-only rule would refuse exactly the
        // tokens somebody uses to check this path works. `_` is unreserved in
        // RFC 3986, so it changes no path.
        if (preg_match('/^pm_[A-Za-z0-9_]+$/', $token) !== 1) {
            throw new InvalidArgumentException(
                'A payment method token has the shape pm_… and nothing else. This one does not, and it '
                .'was about to be interpolated into a request path.'
            );
        }

        // Idempotent at the provider: detaching a detached method is a no-op,
        // so the key is derived from the token rather than from an operation
        // that may not exist by the time this is called.
        $body = $this->client->post("payment_methods/{$token}/detach", [], 'payment_method_detach', $token);

        $failure = $this->client->failureIn($body, $this->errors);

        if ($failure !== null) {
            // A void return would read as "the token is gone". It is not, and
            // the caller with a stolen card in hand needs to know that so the
            // removal can be retried — mustDetach() promises the method is off
            // file, and silence here breaks that promise a month later, at the
            // next renewal.
            throw GatewayCallFailed::because('detach a payment method', $failure);
        }
    }

    public function verifyWebhook(string $payload, array $headers): WebhookVerification
    {
        return $this->webhooks->verify($payload, $headers);
    }

    public function parseEvent(string $payload): GatewayEvent
    {
        try {
            /** @var array<string, mixed> $decoded */
            $decoded = json_decode($payload, true, 16, JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            throw new InvalidArgumentException('The webhook payload is not JSON.');
        }

        foreach (['id', 'type'] as $field) {
            if (! isset($decoded[$field]) || ! is_string($decoded[$field])) {
                throw new InvalidArgumentException("The webhook payload has no '{$field}'.");
            }
        }

        $object = $decoded['data']['object'] ?? null;

        if (! is_array($object) || ! isset($object['id']) || ! is_string($object['id'])) {
            throw new InvalidArgumentException('The webhook payload names no object.');
        }

        return new GatewayEvent(
            id: (string) $decoded['id'],
            type: (string) $decoded['type'],
            objectReference: (string) $object['id'],
            // The event's own moment, not ours: ordering is decided from the
            // provider's clock, and reading it here would make every replay
            // look newer than everything before it.
            occurredAt: Carbon::createFromTimestampUTC((int) ($decoded['created'] ?? 0))->toIso8601String(),
        );
    }

    /**
     * @param  array<string, mixed>  $body
     */
    private function intentResult(array $body, Money $requested): PaymentIntentResult
    {
        $failure = $this->client->failureIn($body, $this->errors);

        if ($failure !== null) {
            /** @var array<string, mixed> $error */
            $error = $body['error'];
            $intent = is_array($error['payment_intent'] ?? null) ? $error['payment_intent'] : [];

            return new PaymentIntentResult(
                reference: is_string($intent['id'] ?? null) ? $intent['id'] : '',
                // What the intent is now, from the provider — not "failed"
                // assumed from the error. An authentication_required refusal
                // leaves a *live* intent in requires_action, and calling it
                // failed would throw away a payment the customer can still
                // complete.
                status: $this->statusAfterFailure($intent, $error),
                amount: $requested,
                failureCode: $failure->value,
            );
        }

        return new PaymentIntentResult(
            reference: $this->reference($body, 'payment_intent'),
            status: $this->status($body),
            amount: $this->settledAmount($body, $requested),
            clientSecret: $this->string($body, 'client_secret'),
            requiresActionUrl: $this->redirectUrl($body),
        );
    }

    /**
     * @param  array<string, mixed>  $intent
     */
    /**
     * @param  array<string, mixed>  $intent
     * @param  array<string, mixed>  $error
     */
    private function statusAfterFailure(array $intent, array $error): PaymentIntentStatus
    {
        $status = is_string($intent['status'] ?? null) ? $intent['status'] : null;

        if ($status !== null) {
            return PaymentIntentStatus::tryFrom($status) ?? PaymentIntentStatus::Failed;
        }

        // No intent in the error body. Two situations look identical from the
        // status line and are opposite in what they cost: the provider refused
        // the request and charged nothing, or we never learned the outcome and
        // the charge may have gone through.
        //
        // Only one code tells them apart, and it is ours: StripeClient marks a
        // response it could not read. Calling that `failed` is the expensive
        // mistake — the caller treats the document as unpaid, tries again, and
        // the customer pays twice. Asking the provider is what resolves it
        // (specifikáció 12.5).
        return ($error['code'] ?? null) === StripeClient::UNREADABLE
            ? PaymentIntentStatus::Unknown
            : PaymentIntentStatus::Failed;
    }

    /**
     * A refund's status, which is not a payment intent's.
     *
     * Stripe's refund object has its own small state machine — `pending`,
     * `requires_action`, `succeeded`, `failed`, `canceled` — and `pending` is
     * not in the intent enum. Read through the intent's vocabulary it was an
     * unmapped status and an exception: the money had left, the `re_…`
     * reference was never recorded, and the caller got a stack trace.
     *
     * @param  array<string, mixed>  $body
     */
    private function refundStatus(array $body): PaymentIntentStatus
    {
        $status = $this->string($body, 'status');

        return match ($status) {
            // In flight at the provider. `Processing` is the core's word for
            // the same thing, and it is not final, so nothing settles on it.
            'pending' => PaymentIntentStatus::Processing,
            null => throw new InvalidArgumentException('The refund response carries no status.'),
            default => $this->status($body),
        };
    }

    /**
     * @param  array<string, mixed>  $body
     */
    private function status(array $body): PaymentIntentStatus
    {
        $status = $this->string($body, 'status');

        if ($status === null) {
            throw new InvalidArgumentException('The gateway response carries no status.');
        }

        $mapped = PaymentIntentStatus::tryFrom($status);

        if ($mapped === null) {
            // A status we have never seen. Guessing would put a payment in a
            // state the core has rules for, on no evidence.
            throw new InvalidArgumentException(
                "The gateway returned a status this adapter does not map: '{$status}'."
            );
        }

        return $mapped;
    }

    /**
     * The settled amount, held to the one we asked for.
     *
     * This is the only layer that sees the request and the response together.
     * After it, the core has a number and no way to tell whether the provider
     * agreed to it: a refund of 99 000 HUF looks exactly like a refund of
     * 99 000 HUF somebody asked for.
     *
     * @param  array<string, mixed>  $body
     */
    private function settledAmount(array $body, Money $asked): Money
    {
        $amount = $body['amount'] ?? null;
        $currency = $body['currency'] ?? null;

        if (! is_int($amount) || ! is_string($currency)) {
            // Not a fallback to the requested figure: that records as settled
            // a number nobody confirmed.
            throw GatewayContradiction::missingAmount($asked);
        }

        if (strtoupper($currency) !== $asked->currency->code) {
            // Minor units are not interchangeable between currencies. Taken on
            // trust, 3 100 000 "eur" reads as 31 000,00 EUR against a request
            // for 31 000 Ft.
            throw GatewayContradiction::currency($asked->currency->code, strtoupper($currency));
        }

        $settled = $this->amounts->fromStripe($amount, $currency);

        if ($settled->amountMinor !== $asked->amountMinor) {
            throw GatewayContradiction::amount($asked, $settled);
        }

        return $settled;
    }

    /**
     * @param  array<string, mixed>  $body
     */
    private function reference(array $body, string $kind): string
    {
        $id = $this->string($body, 'id');

        if ($id === null) {
            throw new InvalidArgumentException("The gateway returned a {$kind} with no id.");
        }

        return $id;
    }

    /**
     * @param  array<string, mixed>  $body
     */
    private function redirectUrl(array $body): ?string
    {
        $action = $body['next_action'] ?? null;

        if (! is_array($action)) {
            return null;
        }

        $redirect = $action['redirect_to_url'] ?? null;

        return is_array($redirect) && is_string($redirect['url'] ?? null) ? $redirect['url'] : null;
    }

    /**
     * @param  array<string, mixed>  $body
     */
    private function string(array $body, string $key): ?string
    {
        return is_string($body[$key] ?? null) ? $body[$key] : null;
    }
}
