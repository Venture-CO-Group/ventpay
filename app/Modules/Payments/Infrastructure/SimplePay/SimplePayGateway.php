<?php

declare(strict_types=1);

namespace App\Modules\Payments\Infrastructure\SimplePay;

use App\Modules\Payments\Domain\Contracts\PaymentGateway;
use App\Modules\Payments\Domain\Gateway\BalanceTransactionPage;
use App\Modules\Payments\Domain\Gateway\CancelResult;
use App\Modules\Payments\Domain\Gateway\DisputeResult;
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
use App\Modules\Platform\Domain\ConnectionOutcome;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Config;
use InvalidArgumentException;
use JsonException;
use RuntimeException;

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
     * Money that has ARRIVED. `AUTHORIZED` is deliberately not here.
     *
     * An authorisation is a hold, not a settlement, and this adapter has no
     * capture call — it does not claim `delayed_capture` and there is nothing
     * to claim it with. Counting a hold as settled would mark the document
     * paid, post revenue to the ledger, and then the hold would expire days
     * later with nothing to notice it: `payout_reporting` is absent, so no
     * reconciliation would ever find the gap. Everywhere else this file
     * refuses to guess; this was the one place it guessed in the expensive
     * direction.
     */
    private const SETTLED = ['FINISHED'];

    private const REFUSED = ['NOTAUTHORIZED', 'FRAUD'];

    private const ABANDONED = ['CANCELLED', 'TIMEOUT'];

    private const PENDING = ['INIT', 'INPROGRESS', 'AUTHORIZED'];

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

    public function findDispute(string $reference): ?DisputeResult
    {
        // No dispute object this adapter can read; the provider handles chargebacks outside its API (HUMAN-QUEUE #61).
        $this->capabilities()->require('disputes');

        return null;
    }

    public function checkConnection(): ConnectionOutcome
    {
        // SimplePay has no read that is harmless and authenticated; a start
        // request creates a payment. Refused honestly rather than guessed.
        return ConnectionOutcome::NotConfigured;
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

        // WHAT IS NOT SENT, said out loud. `OffSessionRequest` makes the
        // mandate reference required, and its docblock says why: a recurring
        // charge with no record of what the customer agreed to is the
        // disputable kind. This provider has no field for it — the agreement
        // rides on the token, which was created by the `recurring` block of
        // the first payment — so the reference stays on our side only. If the
        // provider does take one, this is where it goes; HUMAN-QUEUE #61.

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
            // The REFUND's own reference, derived from the internal operation
            // (specifikáció 12.4, `payments.md`). Sending the payment's
            // reference instead meant `findRefund()` later asked the provider
            // about an id it had never been given: a refund whose call timed
            // out would stay `unknown` for ever, with no reconciliation to
            // find it either.
            'orderRef' => $request->idempotencyKey,
            // Which payment it is against, in its own field.
            'originalOrderRef' => $request->paymentReference,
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
        // OUR reference, so the field that means ours. The refund was created
        // with `orderRef: $ourReference` (specifikáció 12.4), which is the
        // only name the provider has for it.
        $transaction = $this->query($ourReference, 'orderRefs');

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
        // THE PROVIDER'S reference: `reference()` returns the `transactionId`,
        // the core stores that, and it comes back here.
        $transaction = $this->query($reference, 'transactionIds');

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
        // With a key derived from the token, per `payments.md`: every outgoing
        // call carries one, derived from the internal operation and never
        // random. Detaching twice is very likely a no-op at the provider —
        // but "very likely" is not something to leave unwritten on a call that
        // runs when a card has been reported stolen.
        $this->client->post('cardcancel', [
            'cardId' => $token,
            'orderRef' => 'detach-'.substr(hash('sha256', $token), 0, 24),
        ]);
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
            // NOT the transaction id on its own. The id has two jobs that pull
            // apart: it has to be STABLE so a resent notification is a
            // duplicate, and UNIQUE PER NOTIFICATION so the second real one —
            // the money arriving after an authorisation — is not swallowed as
            // one. The provider sends several notifications about one
            // transaction, and the unique index on (provider, event id) drops
            // whatever repeats. A digest of the notification's own facts does
            // both: the same bytes resent are the same id, a different status
            // is a different id.
            id: hash('sha256', (string) $transactionId.'|'.$status.'|'.($this->timestamp($decoded)?->toIso8601String() ?? '')),
            // The provider's own status becomes the event type, lowercased and
            // prefixed so it can never be mistaken for another provider's:
            // this string reaches the gateway_events table, which is shared.
            type: 'simplepay.'.strtolower($status),
            // What the CORE claims, which is what `reference()` returns — the
            // transaction id. Handing it the order reference instead left every
            // notification unresolvable: five retries, then a dead letter, on
            // the only notification this provider sends.
            objectReference: (string) $transactionId,
            // OUR clock is the one answer this must never give. The value
            // becomes `provider_created_at`, which orders "is there a newer
            // one already processed" — so a notification we could not date
            // would look NEWER than everything before it, and swallow the
            // real ones. The Stripe adapter says the same thing about the
            // same field and falls back to the epoch; so does this.
            occurredAt: ($this->timestamp($decoded) ?? Carbon::createFromTimestamp(0))->toIso8601String(),
        );
    }

    /**
     * One transaction, as the provider sees it right now.
     *
     * THE FIELD IS A PARAMETER, and that is the whole point. This adapter
     * creates payments under OUR reference (`orderRef`) and reads back the
     * provider's (`transactionId`) — two namespaces, both of its own making —
     * and then asked about the second one in the field that means the first.
     * Measured: `/start` sent `orderRef: vp-1`, the answer named
     * `transactionId: 9912345`, the core stored `9912345`, and the query went
     * out as `orderRefs: ["9912345"]`. The provider knows no such order, so
     * the answer was empty, so the payment could never be confirmed — the
     * webhook reached the processor and died three lines further down, with
     * the same invoice left unsettled.
     *
     * @param  'orderRefs'|'transactionIds'  $field
     * @return array<string, mixed>|null
     */
    private function query(string $reference, string $field): ?array
    {
        $this->assertUsable();

        $response = $this->client->post('query', [$field => [$reference]]);

        $transactions = $response['transactions'] ?? null;

        if (! is_array($transactions) || $transactions === []) {
            return null;
        }

        $first = $transactions[0] ?? null;

        return is_array($first) ? $first : null;
    }

    /**
     * The PROVIDER'S name for the object, and only that.
     *
     * The `orderRef` fallback that used to stand here reintroduced the very
     * mixing that cost a round: our own reference would be stored as the
     * gateway reference, and then `findPaymentIntent()` would ask for it in
     * the `transactionIds` field, and the notification's `objectReference` —
     * always a transaction id — would never find its owner. One namespace
     * leaves this method, or nothing does.
     *
     * @param  array<string, mixed>  $response
     */
    private function reference(array $response): string
    {
        foreach (['transactionId'] as $key) {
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

        if (! is_string($value) && ! is_int($value)) {
            // A float included: `fromProvider` would raise, and an
            // `InvalidArgumentException` escaping through `findPaymentIntent()`
            // is a shape the caller does not expect there. No evidence is the
            // honest answer, and the caller already knows what to do with it.
            return null;
        }

        $stated = $response['currency'] ?? null;

        if (! is_string($stated) || strtoupper($stated) !== $currency->code) {
            // A different currency is not a smaller problem than a different
            // number — and NO stated currency is not agreement either. The
            // mapper's own promise is that echoing is not agreeing; reading an
            // unnamed amount as "the one we asked in" is exactly that.
            return null;
        }

        try {
            return $this->amounts->fromProvider($value, $currency);
        } catch (InvalidArgumentException) {
            // An amount we cannot read is not an amount we can compare.
            return null;
        }
    }

    /**
     * @param  array<string, mixed>  $response
     */
    private function timestamp(array $response): ?Carbon
    {
        foreach (['finishDate', 'transactionDate', 'date'] as $key) {
            $value = $response[$key] ?? null;

            if (! is_string($value) || $value === '') {
                continue;
            }

            // Strict, not `Carbon::parse`. That accepts `tomorrow` and
            // `+10 years` as happily as an ISO date, and the value becomes
            // `provider_created_at` — which orders the "is there a newer one"
            // check. One notification dated into the future would swallow
            // every later one as stale.
            foreach ([
                Carbon::ISO8601,
                'Y-m-d\TH:i:sP',
                // `Z`, which is the spelling half the world uses for UTC.
                'Y-m-d\TH:i:s\Z',
                // Fractional seconds, which a provider adds without warning.
                'Y-m-d\TH:i:s.vP',
                'Y-m-d\TH:i:s.v\Z',
                'Y-m-d H:i:s',
            ] as $format) {
                $parsed = Carbon::canBeCreatedFromFormat($value, $format)
                    ? Carbon::createFromFormat($format, $value)
                    : null;

                if ($parsed !== null) {
                    return $parsed->setTimezone('UTC');
                }
            }
        }

        return null;
    }

    /**
     * Which world this credential belongs to — by HOST, from a closed list.
     *
     * The endpoint decides, not a boolean somebody can set independently of
     * it: a live secret against the sandbox URL and a sandbox secret against
     * the live URL are both configuration mistakes, and only the URL says
     * which world the call lands in.
     *
     * By host and not by substring. Searching the whole URL for `sandbox`
     * meant `https://secure.simplepay.hu/payment/v2?trace=sandbox` counted as a
     * test credential — real money against an account marked test, waved
     * through by the very gate that exists to catch it. An unknown host is
     * refused rather than assumed either way.
     */
    private function credentialIsLive(): bool
    {
        $host = parse_url((string) Config::get('ventpay.payments.simplepay.endpoint'), PHP_URL_HOST);

        return match ($host) {
            'secure.simplepay.hu' => true,
            'sandbox.simplepay.hu' => false,
            default => throw new RuntimeException(
                "The SimplePay endpoint host '".(is_string($host) ? $host : '')."' is neither the live "
                .'nor the sandbox one, so there is no saying whether its credential moves real money.'
            ),
        };
    }
}
