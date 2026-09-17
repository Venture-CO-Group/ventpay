<?php

declare(strict_types=1);

namespace App\Modules\Payments\Infrastructure\SimplePay;

use App\Modules\Payments\Domain\Contracts\PaymentGateway;
use App\Modules\Payments\Domain\Gateway\BalanceTransactionPage;
use App\Modules\Payments\Domain\Gateway\CancelResult;
use App\Modules\Payments\Domain\Gateway\GatewayCallFailed;
use App\Modules\Payments\Domain\Gateway\GatewayCapabilities;
use App\Modules\Payments\Domain\Gateway\GatewayContradiction;
use App\Modules\Payments\Domain\Gateway\GatewayEvent;
use App\Modules\Payments\Domain\Gateway\GatewayFailure;
use App\Modules\Payments\Domain\Gateway\OffSessionRequest;
use App\Modules\Payments\Domain\Gateway\PaymentIntentRequest;
use App\Modules\Payments\Domain\Gateway\PaymentIntentResult;
use App\Modules\Payments\Domain\Gateway\PaymentIntentStatus;
use App\Modules\Payments\Domain\Gateway\RefundRequest;
use App\Modules\Payments\Domain\Gateway\RefundResult;
use App\Modules\Payments\Domain\Gateway\SetupIntentRequest;
use App\Modules\Payments\Domain\Gateway\SetupIntentResult;
use App\Modules\Payments\Domain\Gateway\WebhookVerification;
use App\Modules\Payments\Infrastructure\GatewayAccounts;
use App\Modules\Platform\Domain\Money\Currency;
use App\Modules\Platform\Domain\Money\Money;
use App\Modules\Platform\Domain\ReadsPayloadDepth;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Config;
use InvalidArgumentException;
use JsonException;

/**
 * The second gateway — and the reason the plan calls it this phase's litmus
 * test.
 *
 * Nothing under `Payments/Domain` changed to make room for it. What did change,
 * before a line of this file existed, is that the capability list became
 * something the application READS (M6.0): this provider has no Stripe-shaped
 * ledger export, and the difference has to be a fact the core can act on rather
 * than a comment.
 *
 * WHERE IT GENUINELY DIFFERS, and what each difference costs:
 *
 * - NO LEDGER EXPORT. `payout_reporting` is not claimed, so the reconciliation
 *   refuses rather than reading an empty answer as "nothing happened" — see the
 *   `ReconciliationNeedsAReportingProviderTest`. The month cannot be closed
 *   from the provider's own books with this adapter, and BACKLOG says so.
 * - NO ZERO-AMOUNT SETUP. Stripe can store a card without charging it; here a
 *   card becomes reusable as a side effect of a real payment. `createSetupIntent`
 *   therefore refuses instead of returning a reference that names nothing.
 * - NO SERVER-SIDE CANCEL of a payment the customer abandoned: the hosted page
 *   times out on the provider's own clock. `cancelPaymentIntent` says so rather
 *   than reporting a cancellation that did not happen — the one thing that
 *   would let a customer pay an invoice somebody has already written off.
 * - THE SIGNATURE HAS NO TIMESTAMP, so replay is defended by the event id's
 *   uniqueness rather than by a tolerance window. `SimplePayWebhookVerifier`
 *   states it.
 *
 * WHAT IS NOT VERIFIED. The wire format — field names, status spellings, error
 * numbers — is from the integration guide as understood when this was written,
 * and has not been checked against a live sandbox. HUMAN-QUEUE #61 holds the
 * live switch closed until it is. The structure above does not depend on those
 * details; the details decide whether it works.
 */
final class SimplePayGateway implements PaymentGateway
{
    use ReadsPayloadDepth;

    /**
     * The provider's own statuses, in its spelling.
     */
    private const SETTLED = ['FINISHED', 'AUTHORIZED'];

    private const REFUSED = ['NOTAUTHORIZED', 'FRAUD'];

    private const ABANDONED = ['CANCELLED', 'TIMEOUT'];

    private const PENDING = ['INIT', 'INPROGRESS'];

    public function __construct(
        private readonly SimplePayClient $client,
        private readonly SimplePayAmounts $amounts,
        private readonly SimplePayWebhookVerifier $webhooks,
        private readonly GatewayAccounts $accounts,
    ) {}

    public function capabilities(): GatewayCapabilities
    {
        // What THIS ADAPTER implements, not what the provider sells.
        //
        // `payout_reporting` is the load-bearing absence: the provider has no
        // balance-transaction endpoint of the shape the reconciliation reads,
        // and claiming it would make every settled payment of ours look like a
        // movement the provider denies. `delayed_capture` has no operation in
        // the contract at all, so no adapter can claim it callably.
        return new GatewayCapabilities([
            'recurring', 'mit', 'three_ds', 'partial_refund', 'multi_currency',
        ]);
    }

    public function assertUsable(): void
    {
        $this->accounts->assertUsable('simplepay', $this->credentialIsLive());
    }

    public function createSetupIntent(SetupIntentRequest $request): SetupIntentResult
    {
        // Refused, not faked. This provider makes a card reusable as a side
        // effect of a real payment; there is no zero-amount setup to start.
        // Returning a made-up reference here would put a row in our tables
        // naming an object the provider has never heard of, and the first
        // thing to notice would be a renewal that cannot be charged.
        throw GatewayCallFailed::because(
            'store a card without charging it — SimplePay has no zero-amount setup; '
            .'a card becomes reusable through its first real payment',
            GatewayFailure::RequestRejected,
        );
    }

    public function createPaymentIntent(PaymentIntentRequest $request): PaymentIntentResult
    {
        $this->assertUsable();

        $response = $this->client->post('start', [
            'orderRef' => $request->idempotencyKey,
            'currency' => $request->amount->currency->code,
            'total' => $this->amounts->toProvider($request->amount),
            'customer' => $request->customerReference,
            // Reusable for later merchant-initiated charges. Asked for at the
            // first payment because there is no other moment to ask.
            'recurring' => ['times' => 12, 'until' => Carbon::now()->addYear()->toIso8601String()],
            'methods' => ['CARD'],
        ]);

        $reference = $this->reference($response);

        return new PaymentIntentResult(
            reference: $reference,
            // The customer has not paid yet: the provider answers with a page
            // to send them to. Reporting `Processing` would tell the caller
            // that money is on its way when nothing has happened at all.
            status: $this->status($response, PaymentIntentStatus::RequiresAction),
            amount: $request->amount,
            requiresActionUrl: $this->url($response),
            settledAt: $this->timestamp($response),
        );
    }

    public function confirmOffSession(OffSessionRequest $request): PaymentIntentResult
    {
        $this->assertUsable();
        $this->capabilities()->require('mit');

        $response = $this->client->post('dorecurring', [
            'orderRef' => $request->idempotencyKey,
            'currency' => $request->amount->currency->code,
            'total' => $this->amounts->toProvider($request->amount),
            'customer' => $request->customerReference,
            'token' => $request->paymentMethodToken,
            'type' => 'MIT',
        ]);

        return new PaymentIntentResult(
            reference: $this->reference($response),
            // No hosted page this time: the answer is the outcome.
            status: $this->status($response, PaymentIntentStatus::Processing),
            amount: $request->amount,
            failureCode: $this->failureCode($response),
            settledAt: $this->timestamp($response),
        );
    }

    public function refund(RefundRequest $request): RefundResult
    {
        $this->assertUsable();

        $response = $this->client->post('refund', [
            'orderRef' => $request->paymentReference,
            'currency' => $request->amount->currency->code,
            'refundTotal' => $this->amounts->toProvider($request->amount),
        ]);

        $returned = $this->amountFrom($response, 'refundTotal', $request->amount->currency);

        if ($returned !== null && ! $returned->equals($request->amount)) {
            // The heaviest thing this adapter can learn: we asked for one
            // amount and the provider says it returned another. Not reported
            // as a success with a different number — the caller would write
            // our number into the ledger and the difference would surface as a
            // reconciliation finding months later.
            throw new GatewayContradiction(
                'SimplePay refunded a different amount than was asked for.'
            );
        }

        return new RefundResult(
            reference: $this->reference($response),
            amount: $request->amount,
            status: $this->status($response, PaymentIntentStatus::Processing),
            failureCode: $this->failureCode($response),
            settledAt: $this->timestamp($response),
        );
    }

    public function cancelPaymentIntent(string $reference, string $idempotencyKey): CancelResult
    {
        // The hosted page expires on the provider's clock and there is no call
        // to bring that forward. Saying so is the only honest answer: a
        // reported cancellation that did not happen leaves a live challenge
        // the customer can still finish, against an invoice we have released.
        throw GatewayCallFailed::because(
            'cancel a payment — SimplePay expires its own hosted page and offers no cancel call; '
            .'the challenge stays live until it times out',
            GatewayFailure::RequestRejected,
        );
    }

    public function findRefund(string $paymentReference, string $ourReference, Money $expected): ?RefundResult
    {
        $transaction = $this->query($ourReference);

        if ($transaction === null) {
            return null;
        }

        $amount = $this->amountFrom($transaction, 'refundTotal', $expected->currency)
            ?? $this->amountFrom($transaction, 'total', $expected->currency);

        if ($amount === null || ! $amount->equals($expected)) {
            // No evidence rather than a guess. A refund of a different amount
            // is not the refund we are asking about, and answering "yes" here
            // is how a second refund gets sent.
            return null;
        }

        return new RefundResult(
            reference: $this->reference($transaction),
            amount: $expected,
            status: $this->status($transaction, PaymentIntentStatus::Unknown),
            settledAt: $this->timestamp($transaction),
        );
    }

    public function findPaymentIntent(string $reference, Money $expected): ?PaymentIntentResult
    {
        $transaction = $this->query($reference);

        if ($transaction === null) {
            return null;
        }

        $amount = $this->amountFrom($transaction, 'total', $expected->currency);

        if ($amount === null || ! $amount->equals($expected)) {
            // The adapter is the only layer that sees the question and the
            // answer together, and a read that skips the check is the weaker
            // proof of the two.
            return null;
        }

        return new PaymentIntentResult(
            reference: $this->reference($transaction),
            status: $this->status($transaction, PaymentIntentStatus::Unknown),
            amount: $expected,
            failureCode: $this->failureCode($transaction),
            settledAt: $this->timestamp($transaction),
        );
    }

    public function balanceTransactions(
        Carbon $from,
        Carbon $until,
        ?string $currency = null,
        ?string $cursor = null,
    ): BalanceTransactionPage {
        // The load-bearing absence. An empty page would read as "the provider
        // says nothing happened", and every settled payment of ours would
        // become a discrepancy nobody can explain.
        $this->capabilities()->require('payout_reporting');

        return new BalanceTransactionPage([]);
    }

    public function detachPaymentMethod(string $token): void
    {
        $this->assertUsable();

        // Stops the stored token being chargeable again. The rule this serves
        // is `stolen_card` / `fraudulent`: zero retries AND the method off,
        // because a token left behind tries again at the next renewal.
        $this->client->post('cardcancel', ['cardId' => $token]);
    }

    /**
     * @param  array<string, string>  $headers
     */
    public function verifyWebhook(string $payload, array $headers): WebhookVerification
    {
        return $this->webhooks->verify($payload, $headers);
    }

    public function parseEvent(string $payload): GatewayEvent
    {
        try {
            /** @var array<string, mixed> $decoded */
            $decoded = json_decode($payload, true, self::maxPayloadDepth(), JSON_THROW_ON_ERROR);
        } catch (JsonException $e) {
            throw new InvalidArgumentException('The SimplePay payload is not readable JSON.', previous: $e);
        }

        $transactionId = $decoded['transactionId'] ?? null;
        $status = $decoded['status'] ?? null;
        $orderRef = $decoded['orderRef'] ?? null;

        if (! is_scalar($transactionId) || ! is_string($status) || ! is_string($orderRef)) {
            throw new InvalidArgumentException('The SimplePay payload names no transaction, status or order.');
        }

        return new GatewayEvent(
            id: (string) $transactionId,
            // The provider's own status becomes the event type, lowercased and
            // prefixed so it can never be mistaken for another provider's:
            // this string reaches the gateway_events table, which is shared.
            type: 'simplepay.'.strtolower($status),
            objectReference: $orderRef,
            occurredAt: $this->timestamp($decoded)?->toIso8601String() ?? Carbon::now()->toIso8601String(),
        );
    }

    /**
     * One transaction, as the provider sees it right now.
     *
     * @return array<string, mixed>|null
     */
    private function query(string $reference): ?array
    {
        $this->assertUsable();

        $response = $this->client->post('query', ['orderRefs' => [$reference]]);

        $transactions = $response['transactions'] ?? null;

        if (! is_array($transactions) || $transactions === []) {
            return null;
        }

        $first = $transactions[0] ?? null;

        return is_array($first) ? $first : null;
    }

    /**
     * @param  array<string, mixed>  $response
     */
    private function reference(array $response): string
    {
        foreach (['transactionId', 'orderRef'] as $key) {
            $value = $response[$key] ?? null;

            if (is_scalar($value) && (string) $value !== '') {
                return (string) $value;
            }
        }

        throw GatewayCallFailed::unanswered('which transaction it means — the answer named none');
    }

    /**
     * Where the customer finishes the payment.
     *
     * Only ever the provider's own https URL. A redirect the adapter passes on
     * without looking is a link WE put in front of a paying customer, and a
     * response that named somewhere else would make this system the last hop
     * of a phishing chain.
     *
     * @param  array<string, mixed>  $response
     */
    private function url(array $response): ?string
    {
        $url = $response['paymentUrl'] ?? null;

        if (! is_string($url) || $url === '') {
            return null;
        }

        $host = parse_url($url, PHP_URL_HOST);
        $expected = parse_url((string) Config::get('ventpay.payments.simplepay.endpoint'), PHP_URL_HOST);

        if (parse_url($url, PHP_URL_SCHEME) !== 'https' || ! is_string($host) || $host !== $expected) {
            throw GatewayCallFailed::unanswered(
                'where to send the customer — the answer named a payment page that is not its own'
            );
        }

        return $url;
    }

    /**
     * @param  array<string, mixed>  $response
     */
    private function status(array $response, PaymentIntentStatus $whenUnstated): PaymentIntentStatus
    {
        $status = $response['status'] ?? null;

        if (! is_string($status)) {
            return $whenUnstated;
        }

        $status = strtoupper($status);

        return match (true) {
            in_array($status, self::SETTLED, true) => PaymentIntentStatus::Succeeded,
            in_array($status, self::REFUSED, true) => PaymentIntentStatus::Failed,
            in_array($status, self::ABANDONED, true) => PaymentIntentStatus::Canceled,
            in_array($status, self::PENDING, true) => PaymentIntentStatus::Processing,
            // A status this adapter has not been taught is NOT a failure. A
            // payment reported as failed because of an unfamiliar word is a
            // double charge waiting for the dunning ladder.
            default => PaymentIntentStatus::Unknown,
        };
    }

    /**
     * @param  array<string, mixed>  $response
     */
    private function failureCode(array $response): ?string
    {
        $status = $response['status'] ?? null;

        if (! is_string($status) || ! in_array(strtoupper($status), self::REFUSED, true)) {
            return null;
        }

        return strtoupper($status) === 'FRAUD'
            ? GatewayFailure::Fraudulent->value
            : GatewayFailure::Declined->value;
    }

    /**
     * @param  array<string, mixed>  $response
     */
    private function amountFrom(array $response, string $key, Currency $currency): ?Money
    {
        $value = $response[$key] ?? null;

        if (! is_string($value) && ! is_int($value) && ! is_float($value)) {
            return null;
        }

        $stated = $response['currency'] ?? null;

        if (is_string($stated) && strtoupper($stated) !== $currency->code) {
            // A different currency is not a smaller problem than a different
            // number. Refused rather than turned into a Money somebody
            // compares against an invoice.
            return null;
        }

        return $this->amounts->fromProvider($value, $currency);
    }

    /**
     * @param  array<string, mixed>  $response
     */
    private function timestamp(array $response): ?Carbon
    {
        foreach (['finishDate', 'transactionDate', 'date'] as $key) {
            $value = $response[$key] ?? null;

            if (is_string($value) && $value !== '') {
                $parsed = Carbon::parse($value);

                return $parsed->setTimezone('UTC');
            }
        }

        return null;
    }

    private function credentialIsLive(): bool
    {
        // The endpoint decides, not a boolean somebody can set independently
        // of it: a live secret against the sandbox URL and a sandbox secret
        // against the live URL are both configuration mistakes, and only the
        // URL says which world the call lands in.
        return ! str_contains((string) Config::get('ventpay.payments.simplepay.endpoint'), 'sandbox');
    }
}
