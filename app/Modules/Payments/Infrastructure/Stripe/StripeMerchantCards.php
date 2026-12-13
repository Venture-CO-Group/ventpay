<?php

declare(strict_types=1);

namespace App\Modules\Payments\Infrastructure\Stripe;

use App\Modules\Payments\Domain\Gateway\ClonedPaymentMethod;
use App\Modules\Payments\Domain\Gateway\ClonePaymentMethodRequest;
use App\Modules\Payments\Domain\Gateway\GatewayCallFailed;
use App\Modules\Payments\Domain\Gateway\GatewayFailure;
use App\Modules\Payments\Domain\Gateway\GatewayRequestNotSent;
use Throwable;

/**
 * A guest's PLATFORM saved card on a MERCHANT'S connected account (Connect
 * V6b, ADR 0012 14. (a), HUMAN-QUEUE #169 (b)): the guest's customer there,
 * the clone of the platform's PaymentMethod, and its attachment — each the
 * platform's key with the `Stripe-Account` header.
 *
 * A clone is made with `POST /v1/payment_methods` carrying the PLATFORM's
 * `customer` and `payment_method` ([Share payment methods across accounts]);
 * the answer is a new PaymentMethod on the merchant's account, unattached, good
 * for one use at most. What a person recognises the card by (brand, last four,
 * expiry — UI v2 D1) is read from THAT answer: the provider's own object at the
 * moment of the call, never a webhook payload, and never written to a log.
 *
 * Every call separates "the provider refused" (`because`) from "no readable
 * answer" (`unanswered`): the page flow records nothing on the first and may
 * not assume anything on the second.
 *
 * ⚠️ Documentation-derived until the sandbox (#150) shows it
 * (`tests/Fixtures/stripe/connect/README.md`).
 */
final class StripeMerchantCards
{
    private const CUSTOMER = '/^cus_[A-Za-z0-9]{1,200}\z/';

    private const METHOD = '/^pm_[A-Za-z0-9]{1,200}\z/';

    public function __construct(
        private readonly StripeClient $client,
        private readonly StripeErrorMapper $errors,
    ) {}

    public function createCustomer(string $accountReference, string $customerId, string $idempotencyKey): string
    {
        // The client's own checks (the tenant's account on record, the key's
        // world, the account's shape) run before anything leaves.
        $this->notSent(fn () => $this->client->assertSendable($accountReference));

        $body = $this->client->post(
            'customers',
            // Only our own id, as a label for the merchant's dashboard: no name,
            // no e-mail, no address.
            ['metadata' => ['ventpay_customer' => $customerId]],
            'merchant-customer',
            $idempotencyKey,
            $accountReference,
        );

        $this->refuse($body, 'create a customer on a merchant account');
        $id = $body['id'] ?? null;

        if (! is_string($id) || preg_match(self::CUSTOMER, $id) !== 1) {
            throw GatewayCallFailed::unanswered('say which customer was created');
        }

        return $id;
    }

    public function clone(ClonePaymentMethodRequest $request): ClonedPaymentMethod
    {
        if (preg_match(self::CUSTOMER, $request->platformCustomerReference) !== 1 || preg_match(self::METHOD, $request->platformPaymentMethodReference) !== 1) {
            throw new GatewayRequestNotSent('Not a customer and saved-card reference of this provider.');
        }

        $this->notSent(fn () => $this->client->assertSendable($request->accountReference));

        $body = $this->client->post(
            'payment_methods',
            ['customer' => $request->platformCustomerReference, 'payment_method' => $request->platformPaymentMethodReference],
            'merchant-card-clone',
            $request->idempotencyKey,
            $request->accountReference,
        );

        $this->refuse($body, 'clone a saved card');

        $card = is_array($body['card'] ?? null) ? $body['card'] : null;
        $id = $body['id'] ?? null;

        if (! is_string($id) || preg_match(self::METHOD, $id) !== 1 || ($body['type'] ?? null) !== 'card' || $card === null
            || ! is_string($card['brand'] ?? null) || ! is_string($card['last4'] ?? null) || preg_match('/^[0-9]{4}\z/', $card['last4']) !== 1
            || ! is_int($card['exp_month'] ?? null) || $card['exp_month'] < 1 || $card['exp_month'] > 12
            || ! is_int($card['exp_year'] ?? null) || $card['exp_year'] < 2000 || $card['exp_year'] > 2200
            || ! is_bool($body['livemode'] ?? null)) {
            throw GatewayCallFailed::unanswered('say what card was cloned');
        }

        return new ClonedPaymentMethod(
            reference: $id,
            brand: $card['brand'],
            lastFour: $card['last4'],
            expMonth: $card['exp_month'],
            expYear: $card['exp_year'],
            livemode: $body['livemode'],
        );
    }

    public function attach(string $accountReference, string $reference, string $customerReference, string $idempotencyKey): void
    {
        if (preg_match(self::METHOD, $reference) !== 1 || preg_match(self::CUSTOMER, $customerReference) !== 1) {
            throw new GatewayRequestNotSent('Not a saved-card and customer reference of this provider.');
        }

        $this->notSent(fn () => $this->client->assertSendable($accountReference));

        $body = $this->client->post(
            "payment_methods/{$reference}/attach",
            ['customer' => $customerReference],
            'merchant-card-attach',
            $idempotencyKey,
            $accountReference,
        );

        $this->refuse($body, 'attach a saved card');
    }

    /**
     * A refusal is the provider's word; an idempotency conflict — the key in
     * use by a request still running, or used with other parameters — and a
     * transient failure are not: the first request's outcome still counts.
     *
     * @param  array<string, mixed>  $body
     */
    private function refuse(array $body, string $operation): void
    {
        $failure = $this->client->failureIn($body, $this->errors);

        if ($failure === null) {
            return;
        }

        $error = is_array($body['error'] ?? null) ? $body['error'] : [];

        if (($error['type'] ?? null) === 'idempotency_error' || ($error['code'] ?? null) === 'idempotency_key_in_use'
            || in_array($failure, [GatewayFailure::TemporarilyUnavailable, GatewayFailure::Unknown], true)) {
            throw GatewayCallFailed::unanswered($operation);
        }

        throw GatewayCallFailed::because($operation, $failure);
    }

    /**
     * Building the request: a failure here means nothing left.
     *
     * @template T
     *
     * @param  callable(): T  $build
     * @return T
     */
    private function notSent(callable $build): mixed
    {
        try {
            return $build();
        } catch (Throwable $e) {
            throw new GatewayRequestNotSent($e->getMessage(), 0, $e);
        }
    }
}
