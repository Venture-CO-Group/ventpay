<?php

declare(strict_types=1);

namespace App\Modules\Payments\Infrastructure\Elavon;

use App\Modules\Payments\Domain\Contracts\CaptureReadback;
use App\Modules\Payments\Domain\Contracts\HostedCheckoutGateway;
use App\Modules\Payments\Domain\Contracts\NotificationFeed;
use App\Modules\Payments\Domain\Contracts\PaymentGateway;
use App\Modules\Payments\Domain\Gateway\BalanceTransactionPage;
use App\Modules\Payments\Domain\Gateway\CancelResult;
use App\Modules\Payments\Domain\Gateway\CaptureReading;
use App\Modules\Payments\Domain\Gateway\CheckoutSessionRequest;
use App\Modules\Payments\Domain\Gateway\CheckoutSessionResult;
use App\Modules\Payments\Domain\Gateway\CheckoutStatus;
use App\Modules\Payments\Domain\Gateway\ConfirmedSetup;
use App\Modules\Payments\Domain\Gateway\DisputeResult;
use App\Modules\Payments\Domain\Gateway\GatewayCallFailed;
use App\Modules\Payments\Domain\Gateway\GatewayCapabilities;
use App\Modules\Payments\Domain\Gateway\GatewayContradiction;
use App\Modules\Payments\Domain\Gateway\GatewayCustomerRequest;
use App\Modules\Payments\Domain\Gateway\GatewayEvent;
use App\Modules\Payments\Domain\Gateway\GatewayFailure;
use App\Modules\Payments\Domain\Gateway\NotificationBatch;
use App\Modules\Payments\Domain\Gateway\OffSessionRequest;
use App\Modules\Payments\Domain\Gateway\PaymentIntentRequest;
use App\Modules\Payments\Domain\Gateway\PaymentIntentResult;
use App\Modules\Payments\Domain\Gateway\PaymentIntentStatus;
use App\Modules\Payments\Domain\Gateway\PolledNotification;
use App\Modules\Payments\Domain\Gateway\RefundRequest;
use App\Modules\Payments\Domain\Gateway\RefundResult;
use App\Modules\Payments\Domain\Gateway\SetupIntentRequest;
use App\Modules\Payments\Domain\Gateway\SetupIntentResult;
use App\Modules\Payments\Domain\Gateway\WebhookVerification;
use App\Modules\Payments\Infrastructure\GatewayAccounts;
use App\Modules\Payments\Infrastructure\TestModeCapable;
use App\Modules\Platform\Domain\ConnectionOutcome;
use App\Modules\Platform\Domain\Contracts\TenantContext;
use App\Modules\Platform\Domain\Money\Money;
use App\Modules\Platform\Domain\ReadsPayloadDepth;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\Log;
use InvalidArgumentException;
use JsonException;
use RuntimeException;

/**
 * The third gateway: Elavon Payment Gateway (EPG), owner decision 2026-11-01 —
 * choosable per tenant, the Vemoa subscription's gateway.
 *
 * HOW IT MAPS ONTO THE CONTRACT
 *
 * - A card is saved on Elavon's hosted page (`payment-method-sessions`,
 *   full-page redirect, 3-D Secure) — never on ours: SAQ-A stays SAQ-A. The
 *   checkout's reference is the session; the session's stored card is the
 *   token; the session is also the "setup" `findSetup()` reads back.
 * - A renewal is a merchant-initiated sale on the stored card
 *   (`shopperInteraction: merchantInitiated` + a credential-on-file type). No
 *   Elavon plan or subscription: they have no events and no dunning, and the
 *   subscription engine is ventPay.
 * - Elavon has NO idempotency header. Every write carries a `customReference`
 *   derived from our own operation key (and the tenant), and before writing —
 *   and after any answer we did not hear — the adapter asks Elavon whether an
 *   object with that reference already exists. A key, not a guess.
 * - A refund is a `refund` transaction on a SETTLED sale; before settlement
 *   the whole amount is given back by voiding the sale instead. A partial
 *   refund of an unsettled sale is refused as temporarily unavailable — the
 *   caller retries after settlement.
 * - Notifications are thin (`{id, eventType, resourceType, resource}`), come
 *   pushed (signed, `ElavonWebhookVerifier`) or pulled (`notificationsSince`),
 *   and are only ever a reason to ask: every sync GETs the resource.
 *
 * WHAT IS REFUSED, honestly: a zero-amount setup outside the hosted page
 * (`createSetupIntent`), an on-session payment (`createPaymentIntent`: an
 * `authentication_required` renewal is answered by the customer saving the
 * card again on the card page), disputes and the provider ledger
 * (`payout_reporting`) — Elavon's API exposes neither in a shape this adapter
 * can read.
 *
 * WHAT IS NOT VERIFIED: the wire format is from Elavon's OpenAPI and guides
 * (2026-07-21), not a sandbox. Every assumption that a sandbox has to confirm
 * is listed in HUMAN-QUEUE #142, and the live switch waits for it.
 */
final class ElavonGateway implements CaptureReadback, HostedCheckoutGateway, NotificationFeed, PaymentGateway, TestModeCapable
{
    use ReadsPayloadDepth;

    /** Sale states in which the money is committed. */
    private const SETTLED = ['captured', 'settled', 'settlementDelayed'];

    private const PENDING = ['authorized', 'authorizationPending', 'heldForReview'];

    private const REFUSED = ['declined', 'rejected', 'expired'];

    /** States a void can still reach (Elavon: authorized, captured, held). */
    private const VOIDABLE = ['authorized', 'captured', 'heldForReview'];

    /** Per call: a bounded read, the rest on the next run. */
    private const PAGE_LIMIT = 200;

    private const MAX_PAGES = 10;

    public static function configuredForTestMode(): bool
    {
        return ElavonCredentials::configuredForTestMode();
    }

    public static function assertBootable(bool $live): void
    {
        ElavonCredentials::assertBootable($live);
    }

    public function __construct(
        private readonly ElavonClient $client,
        private readonly ElavonAmounts $amounts,
        private readonly ElavonWebhookVerifier $webhooks,
        private readonly GatewayAccounts $accounts,
        private readonly TenantContext $tenants,
    ) {}

    public function capabilities(): GatewayCapabilities
    {
        // What THIS adapter implements. `delayed_capture` is not here: the
        // contract has no capture operation, and every sale is captured at
        // once (`doCapture: true`). `multi_currency` neither: a processor
        // account settles in one currency (VERIFY: #142).
        return new GatewayCapabilities([
            'recurring', 'mit', 'three_ds', 'partial_refund', 'hosted_checkout',
        ]);
    }

    public function assertUsable(): void
    {
        $this->accounts->assertUsable('elavon', $this->client->world()->isLive());
    }

    public function createSetupIntent(SetupIntentRequest $request): SetupIntentResult
    {
        throw GatewayCallFailed::because(
            'store a card outside the hosted page — Elavon saves cards on its own page (the checkout)',
            GatewayFailure::RequestRejected,
        );
    }

    public function createPaymentIntent(PaymentIntentRequest $request): PaymentIntentResult
    {
        // Refused, not faked: a customer-present sale needs 3-D Secure, which
        // only Elavon's hosted payment page performs, and this adapter does
        // not open one. A renewal refused with `authentication_required` is
        // answered by the customer saving the card again (the card page).
        throw GatewayCallFailed::because(
            'take an on-session payment — the Elavon adapter charges stored cards merchant-initiated only',
            GatewayFailure::RequestRejected,
        );
    }

    public function confirmOffSession(OffSessionRequest $request): PaymentIntentResult
    {
        $this->assertUsable();
        $this->capabilities()->require('mit');

        $reference = $this->reference('sale', $request->idempotencyKey);

        $body = $this->createOnce('transactions', $reference, [
            'type' => 'sale',
            'total' => $this->amounts->toProvider($request->amount),
            'storedCard' => $this->assertId($request->paymentMethodToken),
            'shopper' => $this->assertId($request->customerReference),
            // Merchant-initiated on a credential on file: the customer is not
            // here, and saying so is what the issuer's exemption needs.
            // Sandbox-verified (2026-11-05, #142 d): merchantInitiated with unscheduled, recurring or subscription → 201.
            'shopperInteraction' => 'merchantInitiated',
            'credentialOnFileType' => (string) Config::get('ventpay.payments.elavon.mit_credential_on_file_type', 'recurring'),
            'doCapture' => true,
            'customReference' => $reference,
        ], 'charge the stored card');

        // The mandate stays on our side: Elavon has no field for it — the
        // consent rides on the stored card, saved on its page.
        return $this->saleResult($body, $request->amount);
    }

    public function refund(RefundRequest $request): RefundResult
    {
        $this->assertUsable();

        $reference = $this->reference('refund', $request->idempotencyKey);
        $existing = $this->findByReference('transactions', $reference);

        if ($existing !== null) {
            return $this->refundResult($existing, $request->amount, $request->paymentReference);
        }

        $sale = $this->transaction($request->paymentReference);

        if ($sale === null) {
            throw GatewayCallFailed::unanswered("what payment {$request->paymentReference} is");
        }

        $state = is_string($sale['state'] ?? null) ? $sale['state'] : '';
        $paid = $this->amounts->fromProvider($sale['total'] ?? null, $request->amount->currency);

        if ($paid === null) {
            // In another currency, or no readable amount: not a question a
            // retry answers differently.
            throw GatewayCallFailed::because("refund payment {$request->paymentReference} — its amount is not in {$request->amount->currency->code}", GatewayFailure::RequestRejected);
        }

        if ($state === 'settled') {
            $body = $this->createOnce('transactions', $reference, [
                'type' => 'refund',
                'parentTransaction' => $request->paymentReference,
                'total' => $this->amounts->toProvider($request->amount),
                'customReference' => $reference,
            ], 'refund the payment');

            return $this->refundResult($body, $request->amount, $request->paymentReference);
        }

        if (in_array($state, self::VOIDABLE, true) && $paid->equals($request->amount)) {
            // Not settled yet: the whole amount is given back by voiding the
            // sale — a refund on an unsettled sale is refused by Elavon.
            $body = $this->createOnce('transactions', $reference, [
                'type' => 'void',
                'parentTransaction' => $request->paymentReference,
                'customReference' => $reference,
            ], 'void the payment');

            return $this->refundResult($body, $request->amount, $request->paymentReference);
        }

        if (in_array($state, self::VOIDABLE, true)) {
            throw GatewayCallFailed::because(
                'refund part of a payment that has not settled yet — Elavon refunds settled sales only; ask again after settlement',
                GatewayFailure::TemporarilyUnavailable,
            );
        }

        // Final states refuse for good; anything else (`settlementDelayed`,
        // a word not taught yet) is asked again later.
        throw GatewayCallFailed::because(
            "refund a payment in state '{$state}'",
            in_array($state, [...self::REFUSED, 'voided'], true) ? GatewayFailure::RequestRejected : GatewayFailure::TemporarilyUnavailable,
        );
    }

    public function cancelPaymentIntent(string $reference, string $idempotencyKey): CancelResult
    {
        $this->assertUsable();

        $sale = $this->transaction($reference);

        if ($sale === null) {
            throw GatewayCallFailed::unanswered("what payment {$reference} is");
        }

        $state = is_string($sale['state'] ?? null) ? $sale['state'] : '';

        if ($state === 'voided') {
            return new CancelResult($reference, PaymentIntentStatus::Canceled);
        }

        if (in_array($state, self::REFUSED, true)) {
            return new CancelResult($reference, PaymentIntentStatus::Canceled, $this->failureCode($sale));
        }

        if ($state === 'settled' || $state === 'settlementDelayed') {
            // Paid, and past cancelling: the caller's answer to a refusal of
            // exactly this kind is to keep the money and say so.
            return new CancelResult($reference, PaymentIntentStatus::Succeeded);
        }

        if (! in_array($state, self::VOIDABLE, true)) {
            throw GatewayCallFailed::because("cancel a payment in state '{$state}'", GatewayFailure::RequestRejected);
        }

        $void = $this->createOnce('transactions', $this->reference('cancel', $idempotencyKey), [
            'type' => 'void',
            'parentTransaction' => $reference,
            'customReference' => $this->reference('cancel', $idempotencyKey),
        ], 'cancel the payment');

        return ($void['isAuthorized'] ?? null) === true
            ? new CancelResult($reference, PaymentIntentStatus::Canceled)
            : new CancelResult($reference, PaymentIntentStatus::Processing, $this->failureCode($void));
    }

    public function findRefund(string $paymentReference, string $ourReference, Money $expected): ?RefundResult
    {
        $this->assertUsable();

        try {
            $found = $this->findByReference('transactions', $this->reference('refund', $ourReference));
        } catch (GatewayCallFailed) {
            // Could not ask: no evidence, never a guess.
            return null;
        }

        if ($found === null) {
            return null;
        }

        try {
            return $this->refundResult($found, $expected, $paymentReference);
        } catch (GatewayContradiction|GatewayCallFailed) {
            // Not the refund we asked about — no evidence, never a guess.
            return null;
        }
    }

    public function findPaymentIntent(string $reference, Money $expected): ?PaymentIntentResult
    {
        $this->assertUsable();

        $sale = $this->transaction($reference);

        if ($sale === null || ($sale['type'] ?? null) !== 'sale') {
            return null;
        }

        try {
            return $this->saleResult($sale, $expected);
        } catch (GatewayContradiction|GatewayCallFailed) {
            // A different amount or currency is not the payment we asked about.
            return null;
        }
    }

    /**
     * The capture watchdog's read (owner decision, Tamás 2026-11-05, option A)
     * of a merchant-initiated sale this adapter took as paid: taken (captured,
     * settled), uncaptured (still authorized, or a word not final), lost
     * (voided, expired, declined, rejected), or contradicted (no such sale, not
     * a sale, another amount). Elavon's own state word goes with it, for the
     * operator's alarm. Only a GET.
     */
    public function captureReading(string $reference, Money $expected): CaptureReading
    {
        $this->assertUsable();

        $sale = $this->transaction($reference);

        if ($sale === null) {
            return new CaptureReading(CaptureReading::CONTRADICTED, 'not_found');
        }

        if (($sale['type'] ?? null) !== 'sale') {
            return new CaptureReading(CaptureReading::CONTRADICTED, 'not_a_sale');
        }

        $answered = $this->amounts->fromProvider($sale['total'] ?? null, $expected->currency);

        if ($answered === null || ! $answered->equals($expected)) {
            return new CaptureReading(CaptureReading::CONTRADICTED, 'amount_mismatch');
        }

        $state = is_string($sale['state'] ?? null) && preg_match('/^[A-Za-z]{1,32}$/', $sale['state']) === 1 ? $sale['state'] : 'unknown';

        return new CaptureReading(match (true) {
            in_array($state, self::SETTLED, true) => CaptureReading::TAKEN,
            $state === 'voided' || in_array($state, self::REFUSED, true) => CaptureReading::LOST,
            default => CaptureReading::UNCAPTURED,
        }, $state);
    }

    public function findDispute(string $reference): ?DisputeResult
    {
        // No dispute object in Elavon's API this adapter can read (#142 g).
        $this->capabilities()->require('disputes');

        return null;
    }

    public function balanceTransactions(Carbon $from, Carbon $until, ?string $currency = null, ?string $cursor = null): BalanceTransactionPage
    {
        // The load-bearing absence: an empty page would read as "nothing
        // happened" and every settled payment would become a discrepancy.
        $this->capabilities()->require('payout_reporting');

        return new BalanceTransactionPage([]);
    }

    public function checkConnection(): ConnectionOutcome
    {
        try {
            $answer = $this->client->get('merchants');
        } catch (RuntimeException) {
            // No account on record, no credential for this world, or no
            // answer: nothing the credential can be judged by.
            return ConnectionOutcome::NotConfigured;
        }

        return match (true) {
            $answer['status'] === 200 && is_array($answer['body']['items'] ?? null) => ConnectionOutcome::Ok,
            in_array($answer['status'], [401, 403], true) => ConnectionOutcome::AuthFailed,
            default => ConnectionOutcome::Unavailable,
        };
    }

    public function detachPaymentMethod(string $token): void
    {
        $this->assertUsable();

        $answer = $this->client->delete('stored-cards/'.$this->assertId($token));

        // Gone already is the outcome we wanted.
        if ($answer['status'] >= 300 && $answer['status'] !== 404) {
            throw GatewayCallFailed::because('remove the stored card', $this->failureOf($answer));
        }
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
            $decoded = json_decode($payload, true, self::maxPayloadDepth(), JSON_THROW_ON_ERROR);
        } catch (JsonException $e) {
            throw new InvalidArgumentException('The Elavon notification is not readable JSON.', previous: $e);
        }

        if (! is_array($decoded)) {
            throw new InvalidArgumentException('The Elavon notification is not an object.');
        }

        $id = $decoded['id'] ?? null;
        $eventType = $decoded['eventType'] ?? null;
        $resourceType = $decoded['resourceType'] ?? null;
        $resource = $this->idOf($decoded['resource'] ?? null);

        if (! is_string($id) || preg_match('/^[A-Za-z0-9]{1,64}$/', $id) !== 1
            || ! is_string($eventType) || preg_match('/^[A-Za-z0-9]{1,64}$/', $eventType) !== 1
            || ! is_string($resourceType) || preg_match('/^[A-Za-z0-9]{1,64}$/', $resourceType) !== 1
            || $resource === null) {
            throw new InvalidArgumentException('The Elavon notification names no id, event type or resource.');
        }

        // Prefixed so it can never be mistaken for another provider's type in
        // the shared events table. A card page completing has no Elavon event
        // of its own; the feed reports it in this shape (`notificationsSince`).
        $type = match ($resourceType) {
            'transaction' => 'elavon.'.$eventType,
            'paymentMethodSession' => $eventType === 'checkoutCompleted' ? 'elavon.checkout.completed' : 'elavon.card.saved',
            default => 'elavon.'.$resourceType.'.'.$eventType,
        };

        return new GatewayEvent(
            id: $id,
            type: $type,
            objectReference: $resource,
            // Elavon's own moment, or the epoch — never our clock, which would
            // make an undated notification look newer than every real one.
            occurredAt: ($this->moment($decoded['createdAt'] ?? null) ?? Carbon::createFromTimestampUTC(0))->toIso8601String(),
            // A saved card is vouched for by the customer it hangs from.
            relatedReference: $resourceType === 'paymentMethodSession' ? $this->idOf($decoded['shopper'] ?? null) : null,
        );
    }

    public function notificationsSince(Carbon $since): NotificationBatch
    {
        $this->assertUsable();

        $from = 'ge_'.$since->copy()->utc()->format('Y-m-d\TH:i:s.v\Z');
        $out = [];

        [$items, $complete] = $this->pages('notifications', ['createdAt_'.$from]);

        foreach ($items as $item) {
            $payload = (string) json_encode($item, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);

            try {
                $out[] = new PolledNotification($this->parseEvent($payload), $payload);
            } catch (InvalidArgumentException) {
                Log::warning('An Elavon notification in the feed could not be read; skipped.', [
                    'notification' => is_string($item['id'] ?? null) ? $item['id'] : null,
                ]);
            }
        }

        // Card pages have no notification of their own: a completed one is
        // reported in the notification's shape. VERIFY IN SANDBOX (#142 e)
        // that the list filters on `modifiedAt`; unreadable, the batch says
        // it is incomplete and the cursor does not move past it.
        [$sessions, $sessionsComplete] = $this->pages('payment-method-sessions', ['modifiedAt_'.$from], optional: true);

        foreach ($sessions as $session) {
            $id = $this->idOf($session['id'] ?? null);
            $custom = is_string($session['customReference'] ?? null) ? $session['customReference'] : '';
            $card = $this->idOf($session['storedCard'] ?? null);

            if ($id === null || $card === null || ! str_starts_with($custom, 'vp')) {
                continue;
            }

            $payload = (string) json_encode([
                'id' => 'pms'.$id,
                'eventType' => str_starts_with($custom, 'vpcheckout') ? 'checkoutCompleted' : 'cardSaved',
                'resourceType' => 'paymentMethodSession',
                'resource' => $id,
                'shopper' => $this->idOf($session['shopper'] ?? null),
                'createdAt' => is_string($session['modifiedAt'] ?? null) ? $session['modifiedAt'] : null,
            ], JSON_UNESCAPED_SLASHES);

            try {
                $out[] = new PolledNotification($this->parseEvent($payload), $payload);
            } catch (InvalidArgumentException) {
                // One odd session must not stop the feed.
                Log::warning('An Elavon card page in the feed could not be read; skipped.', ['session' => $id]);
            }
        }

        usort($out, fn (PolledNotification $a, PolledNotification $b): int => strcmp($a->event->occurredAt, $b->event->occurredAt));

        return new NotificationBatch($out, $complete && $sessionsComplete);
    }

    public function createCustomer(GatewayCustomerRequest $request): string
    {
        $this->assertUsable();

        $reference = $this->reference('shopper', $request->idempotencyKey);
        $existing = $this->findByReference('shoppers', $reference);

        if ($existing !== null) {
            return $this->required($existing, 'which shopper it made');
        }

        $payload = [
            // Required by Elavon; our customer's id, never a person's name:
            // the cardholder names themselves on the hosted page (#142 f).
            'fullName' => 'ventPay '.$request->customerId,
            'customReference' => $reference,
        ];

        if ($request->email !== null) {
            // 3-D Secure 2 needs the shopper's e-mail address.
            $payload['email'] = $request->email;
        }

        $body = $this->createOnce('shoppers', $reference, $payload, 'create a shopper');

        return $this->required($body, 'which shopper it made');
    }

    public function createCheckoutSession(CheckoutSessionRequest $request): CheckoutSessionResult
    {
        $this->assertUsable();

        // `vpcheckout…`: the feed tells a checkout's page from the card page.
        $reference = $this->reference('checkout', $request->checkoutId);

        $body = $this->createOnce('payment-method-sessions', $reference, [
            'shopper' => $this->assertId($request->customerReference),
            'hppType' => 'fullPageRedirect',
            'returnUrl' => $request->successUrl,
            'cancelUrl' => $request->cancelUrl,
            // 3-D Secure on the page that saves the card: the authenticated
            // first use later renewals rely on.
            'doThreeDSecure' => true,
            'customReference' => $reference,
            'expiresAt' => Carbon::now()->utc()->addHours((int) Config::get('ventpay.payments.elavon.checkout_hours', 23))->format('Y-m-d\TH:i:s.v\Z'),
        ], 'open the card page');

        // The consent text and the terms cannot be put on Elavon's page: the
        // calling app shows them before the redirect (#143).
        $result = $this->checkoutResult($body);

        if ($result === null || $result->url === null) {
            throw GatewayCallFailed::because('open the card page', GatewayFailure::TemporarilyUnavailable);
        }

        return $result;
    }

    public function findCheckoutSession(string $reference): ?CheckoutSessionResult
    {
        $this->assertUsable();

        $answer = $this->client->get('payment-method-sessions/'.$this->assertId($reference));

        if ($answer['status'] !== 200 || $answer['body'] === null) {
            return null;
        }

        $result = $this->checkoutResult($answer['body']);

        if ($result !== null && $result->reference !== $reference) {
            throw GatewayContradiction::differentObject($reference, $result->reference);
        }

        return $result;
    }

    public function findSetup(string $reference): ?ConfirmedSetup
    {
        $this->assertUsable();

        $answer = $this->client->get('payment-method-sessions/'.$this->assertId($reference));

        if ($answer['status'] !== 200 || $answer['body'] === null) {
            return null;
        }

        $session = $answer['body'];
        $answered = $this->idOf($session['id'] ?? null);

        if ($answered === null) {
            return null;
        }

        if ($answered !== $reference) {
            throw GatewayContradiction::differentObject($reference, $answered);
        }

        $cardId = $this->idOf($session['storedCard'] ?? null);
        $shopper = $this->idOf($session['shopper'] ?? null);

        if ($cardId === null) {
            return new ConfirmedSetup($answered, false, false, $shopper, null, null, null, null);
        }

        $stored = $this->client->get('stored-cards/'.$cardId);

        if ($stored['status'] !== 200 || $stored['body'] === null) {
            return null;
        }

        $body = $stored['body'];
        $card = is_array($body['card'] ?? null) ? $body['card'] : [];
        $deleted = ($body['deletedAt'] ?? null) !== null;
        $lastFour = is_string($card['last4'] ?? null) && preg_match('/^\d{4}$/', $card['last4']) === 1 ? $card['last4'] : null;
        $expMonth = is_int($card['expirationMonth'] ?? null) && $card['expirationMonth'] >= 1 && $card['expirationMonth'] <= 12 ? $card['expirationMonth'] : null;
        $expYear = is_int($card['expirationYear'] ?? null) && $card['expirationYear'] >= 1000 && $card['expirationYear'] <= 9999 ? $card['expirationYear'] : null;

        if ($expMonth === null || $expYear === null) {
            $expMonth = $expYear = null;
        }

        return new ConfirmedSetup(
            reference: $answered,
            succeeded: ! $deleted,
            // A card saved on the card page is saved for later use: that is
            // the only thing the page does.
            offSession: true,
            customerReference: $this->idOf($body['shopper'] ?? null) ?? $shopper,
            paymentMethodToken: $deleted ? null : $cardId,
            brand: $this->brand($card),
            lastFour: $lastFour,
            mandateReference: null,
            // Elavon names the issuing country in ISO alpha-3; the core keeps
            // alpha-2 and does not guess a conversion (#142 f).
            country: null,
            expMonth: $expMonth,
            expYear: $expYear,
        );
    }

    public function createPortalSession(string $customerReference, string $returnUrl, string $idempotencyKey): string
    {
        $this->assertUsable();

        // `vpportal…`: a card saved here reaches us through the feed as a
        // saved card of that customer.
        $reference = $this->reference('portal', $idempotencyKey);

        $body = $this->createOnce('payment-method-sessions', $reference, [
            'shopper' => $this->assertId($customerReference),
            'hppType' => 'fullPageRedirect',
            'returnUrl' => $returnUrl,
            'cancelUrl' => $returnUrl,
            'doThreeDSecure' => true,
            'customReference' => $reference,
            'expiresAt' => Carbon::now()->utc()->addHour()->format('Y-m-d\TH:i:s.v\Z'),
        ], 'open the card page');

        $url = $this->pageUrl($body['url'] ?? null);

        if ($url === null) {
            throw GatewayCallFailed::because('open the card page', GatewayFailure::TemporarilyUnavailable);
        }

        return $url;
    }

    /**
     * Our customReference for one operation: derived, never random — the
     * same operation gets the same reference, which is what the lookup
     * before every write finds. Scoped by tenant (one merchant account may
     * serve several tenants) and by kind; hex only, because the list filter's
     * own syntax is `field_op_value`.
     */
    private function reference(string $kind, string $key): string
    {
        // Always a bound tenant: one merchant account may serve several, and
        // an unscoped reference would be shared between them.
        $tenant = $this->tenants->id();

        return 'vp'.$kind.substr(hash('sha256', $tenant.'|'.$kind.'|'.$key), 0, 40);
    }

    /**
     * Writes once: an object already carrying this reference is the answer;
     * an answer we did not hear (timeout, 409, 5xx) is followed by the same
     * question before anything is said to have failed.
     *
     * @param  array<string, mixed>  $payload
     * @return array<string, mixed>
     */
    private function createOnce(string $collection, string $reference, array $payload, string $operation): array
    {
        $existing = $this->findByReference($collection, $reference);

        if ($existing !== null) {
            return $existing;
        }

        try {
            $answer = $this->client->post($collection, $payload);
        } catch (GatewayCallFailed $e) {
            return $this->findByReference($collection, $reference) ?? throw $e;
        }

        if ($answer['status'] === 201 || $answer['status'] === 200) {
            if ($answer['body'] === null) {
                return $this->findByReference($collection, $reference)
                    ?? throw GatewayCallFailed::unanswered("what the {$collection} answer said");
            }

            return $answer['body'];
        }

        if ($answer['status'] === 409 || $answer['status'] >= 500 || $answer['status'] === 429) {
            // Conflict ("still processing" or "does not match the original")
            // or an error after which the write may have happened: ask.
            $found = $this->findByReference($collection, $reference);

            if ($found !== null) {
                return $found;
            }

            throw GatewayCallFailed::because($operation, GatewayFailure::TemporarilyUnavailable);
        }

        Log::warning('Elavon refused a request.', [
            'collection' => $collection,
            'status' => $answer['status'],
            'codes' => ElavonErrors::codes($answer['body']['failures'] ?? null),
        ]);

        throw GatewayCallFailed::because($operation, $this->failureOf($answer));
    }

    /**
     * @return array<string, mixed>|null
     */
    private function findByReference(string $collection, string $reference): ?array
    {
        $answer = $this->client->get($collection, ['customReference_eq_'.$reference], 10);

        // FAIL CLOSED. This lookup is the only thing between a retried write
        // and a second charge (Elavon has no idempotency header): "no such
        // object" is said only by a 200 whose list honours the filter. Any
        // other answer — a 4xx, a 5xx, an unreadable body, a list that
        // ignored the filter — is "could not tell", and nothing is written.
        if ($answer['status'] !== 200 || ! is_array($answer['body']['items'] ?? null)) {
            throw GatewayCallFailed::unanswered("whether {$collection} already holds {$reference}");
        }

        $found = null;

        foreach ($answer['body']['items'] as $item) {
            if (! is_array($item) || ($item['customReference'] ?? null) !== $reference) {
                // An item that is not ours means the filter was not applied:
                // the list proves nothing about our reference.
                throw GatewayCallFailed::unanswered("whether {$collection} already holds {$reference} — the filter was not honoured");
            }

            /** @var array<string, mixed> $item */
            $found = $item;
        }

        return $found;
    }

    /**
     * @return array<string, mixed>|null
     */
    private function transaction(string $reference): ?array
    {
        $answer = $this->client->get('transactions/'.$this->assertId($reference));

        if ($answer['status'] === 404) {
            return null;
        }

        if ($answer['status'] !== 200 || $answer['body'] === null) {
            throw GatewayCallFailed::unanswered("what transaction {$reference} is");
        }

        if ($this->idOf($answer['body']['id'] ?? null) !== $reference) {
            throw GatewayContradiction::differentObject($reference, (string) $this->idOf($answer['body']['id'] ?? null));
        }

        return $answer['body'];
    }

    /**
     * Every item of a list, a bounded number of pages — and whether that was
     * all of it. A list cut short or unreadable is said to be incomplete, so
     * the poller's cursor never moves past what it did not read.
     *
     * @param  list<string>  $filters
     * @return array{0: list<array<string, mixed>>, 1: bool}
     */
    private function pages(string $collection, array $filters, bool $optional = false): array
    {
        $items = [];
        $token = null;

        for ($page = 0; $page < self::MAX_PAGES; $page++) {
            $answer = $this->client->get($collection, $filters, self::PAGE_LIMIT, $token);

            if ($answer['status'] !== 200 || ! is_array($answer['body']['items'] ?? null)) {
                if ($optional) {
                    Log::warning('An Elavon list could not be read this run.', ['collection' => $collection, 'status' => $answer['status']]);

                    return [$items, false];
                }

                throw GatewayCallFailed::unanswered("what {$collection} holds");
            }

            foreach ($answer['body']['items'] as $item) {
                if (is_array($item)) {
                    /** @var array<string, mixed> $item */
                    $items[] = $item;
                }
            }

            $token = is_string($answer['body']['nextPageToken'] ?? null) && $answer['body']['nextPageToken'] !== '' ? $answer['body']['nextPageToken'] : null;

            if ($token === null) {
                return [$items, true];
            }
        }

        return [$items, false];
    }

    /**
     * @param  array<string, mixed>  $sale
     */
    private function saleResult(array $sale, Money $asked): PaymentIntentResult
    {
        $reference = $this->required($sale, 'which transaction it means');
        $answered = $this->amounts->fromProvider($sale['total'] ?? null, $asked->currency);

        if ($answered === null) {
            throw GatewayContradiction::missingAmount($asked);
        }

        if (! $answered->equals($asked)) {
            throw GatewayContradiction::amount($asked, $answered);
        }

        $status = $this->status($sale);

        return new PaymentIntentResult(
            reference: $reference,
            status: $status,
            amount: $asked,
            failureCode: $status === PaymentIntentStatus::Failed ? $this->failureCode($sale) : null,
            settledAt: $status === PaymentIntentStatus::Succeeded ? ($this->moment($sale['modifiedAt'] ?? null) ?? $this->moment($sale['createdAt'] ?? null)) : null,
        );
    }

    /**
     * @param  array<string, mixed>  $body
     */
    private function refundResult(array $body, Money $asked, string $paymentReference): RefundResult
    {
        $reference = $this->required($body, 'which refund it made');
        $type = $body['type'] ?? null;

        if ($this->idOf($body['parentTransaction'] ?? null) !== $paymentReference) {
            throw GatewayContradiction::differentObject($paymentReference, (string) $this->idOf($body['parentTransaction'] ?? null));
        }

        $state = is_string($body['state'] ?? null) ? $body['state'] : '';

        if ($type === 'void') {
            // The whole sale given back before settlement; a void carries no
            // amount of its own, and was only ever made for the whole one.
            $status = ($body['isAuthorized'] ?? null) === true || $state === 'authorized'
                ? PaymentIntentStatus::Succeeded
                : (in_array($state, self::REFUSED, true) ? PaymentIntentStatus::Failed : PaymentIntentStatus::Unknown);

            return new RefundResult(
                reference: $reference,
                amount: $asked,
                status: $status,
                failureCode: $status === PaymentIntentStatus::Failed ? $this->failureCode($body) : null,
                settledAt: $status === PaymentIntentStatus::Succeeded ? $this->moment($body['createdAt'] ?? null) : null,
            );
        }

        if ($type !== 'refund') {
            throw GatewayContradiction::differentObject('a refund', is_string($type) ? $type : 'unknown');
        }

        $answered = $this->amounts->fromProvider($body['total'] ?? null, $asked->currency);

        if ($answered === null) {
            throw GatewayContradiction::missingAmount($asked);
        }

        if (! $answered->equals($asked)) {
            throw GatewayContradiction::amount($asked, $answered);
        }

        // A refund is money back only once it settles; authorised and
        // captured are on their way (the `refundSettled` notification asks
        // again).
        $status = match (true) {
            $state === 'settled' => PaymentIntentStatus::Succeeded,
            in_array($state, ['authorized', 'captured', 'settlementDelayed', 'authorizationPending', 'heldForReview'], true) => PaymentIntentStatus::Processing,
            in_array($state, self::REFUSED, true) || $state === 'voided' => PaymentIntentStatus::Failed,
            default => PaymentIntentStatus::Unknown,
        };

        return new RefundResult(
            reference: $reference,
            amount: $asked,
            status: $status,
            failureCode: $status === PaymentIntentStatus::Failed ? $this->failureCode($body) : null,
            settledAt: $status === PaymentIntentStatus::Succeeded ? ($this->moment($body['modifiedAt'] ?? null) ?? $this->moment($body['createdAt'] ?? null)) : null,
        );
    }

    /**
     * @param  array<string, mixed>  $sale
     */
    private function status(array $sale): PaymentIntentStatus
    {
        $state = $sale['state'] ?? null;

        return match (true) {
            in_array($state, self::SETTLED, true) => PaymentIntentStatus::Succeeded,
            // Sandbox (2026-11-05): every sale of this adapter is merchant-initiated with `doCapture: true`, and Elavon
            // answers it `authorized` + `isAuthorized: true` (issuer `00`) — never `captured` at once, for unscheduled,
            // recurring and subscription alike. The issuer approved it and the merchant's auto-settle captures it (a
            // `saleCaptured` is expected, not yet observed): paid. Without `isAuthorized` it stays in progress. An
            // authorization never captured is caught by the daily watchdog (owner decision 2026-11-05, option A:
            // `ventpay:check-captures` → `payment.mit_uncaptured` / `payment.mit_charge_lost`).
            // cancelPaymentIntent still voids such a sale on purpose: it is only asked for a payment not final on our
            // side, and a void releases the hold — never a second charge.
            $state === 'authorized' && ($sale['isAuthorized'] ?? null) === true => PaymentIntentStatus::Succeeded,
            in_array($state, self::PENDING, true) => PaymentIntentStatus::Processing,
            in_array($state, self::REFUSED, true) => PaymentIntentStatus::Failed,
            $state === 'voided' => PaymentIntentStatus::Canceled,
            // A word this adapter has not been taught is not a failure: a
            // payment called failed on a guess is a double charge waiting.
            default => PaymentIntentStatus::Unknown,
        };
    }

    /**
     * @param  array<string, mixed>  $body
     */
    private function failureCode(array $body): string
    {
        return ElavonErrors::map($body['failures'] ?? null, declined: true)->value;
    }

    /**
     * @param  array{status: int, body: array<string, mixed>|null}  $answer
     */
    private function failureOf(array $answer): GatewayFailure
    {
        if ($answer['status'] === 429 || $answer['status'] >= 500) {
            return GatewayFailure::TemporarilyUnavailable;
        }

        $mapped = ElavonErrors::map($answer['body']['failures'] ?? null);

        return $mapped === GatewayFailure::Unknown ? GatewayFailure::RequestRejected : $mapped;
    }

    /**
     * @param  array<string, mixed>  $body
     */
    private function checkoutResult(array $body): ?CheckoutSessionResult
    {
        $id = $this->idOf($body['id'] ?? null);

        if ($id === null) {
            return null;
        }

        $expiresAt = $this->moment($body['expiresAt'] ?? null);
        $saved = $this->idOf($body['storedCard'] ?? null) !== null;

        $status = match (true) {
            $saved => CheckoutStatus::Complete,
            $expiresAt !== null && $expiresAt->isPast() => CheckoutStatus::Expired,
            default => CheckoutStatus::Open,
        };

        return new CheckoutSessionResult(
            reference: $id,
            status: $status,
            url: $status === CheckoutStatus::Open ? $this->pageUrl($body['url'] ?? null) : null,
            customerReference: $this->idOf($body['shopper'] ?? null),
            // The session is its own "setup": findSetup() reads the card off it.
            setupReference: $saved ? $id : null,
            expiresAt: $expiresAt,
            // The terms cannot be ticked on Elavon's page (#143).
            termsAccepted: false,
        );
    }

    /**
     * Elavon's hosted page, only on its configured hosts and never a
     * sandbox/UAT one in the production world. VERIFY IN SANDBOX (#142 a)
     * which host the page lives on (`ELAVON_HOSTED_HOSTS`).
     */
    private function pageUrl(mixed $url): ?string
    {
        return ElavonCredentials::hostedPage($url, $this->client->world());
    }

    /**
     * @param  array<string, mixed>  $card
     */
    private function brand(array $card): ?string
    {
        $scheme = strtolower((string) ($card['scheme'] ?? $card['brand'] ?? ''));

        return match (true) {
            $scheme === '' => null,
            str_contains($scheme, 'visa') => 'visa',
            str_contains($scheme, 'mastercard') => 'mastercard',
            str_contains($scheme, 'maestro') => 'maestro',
            str_contains($scheme, 'american express') || str_contains($scheme, 'amex') => 'amex',
            str_contains($scheme, 'discover') => 'discover',
            str_contains($scheme, 'diners') => 'diners',
            str_contains($scheme, 'jcb') => 'jcb',
            str_contains($scheme, 'unionpay') => 'unionpay',
            default => 'unknown',
        };
    }

    /**
     * @param  array<string, mixed>  $body
     */
    private function required(array $body, string $question): string
    {
        return $this->idOf($body['id'] ?? null) ?? throw GatewayCallFailed::unanswered($question.' — the answer named none');
    }

    /**
     * An id, or the last segment of one of Elavon's resource URLs.
     */
    private function idOf(mixed $value): ?string
    {
        if (! is_string($value) || $value === '') {
            return null;
        }

        $path = str_contains($value, '/') ? (string) parse_url($value, PHP_URL_PATH) : $value;
        $last = basename($path);

        return preg_match('/^[A-Za-z0-9]{1,64}$/', $last) === 1 ? $last : null;
    }

    /**
     * A reference about to go into a request path or body: Elavon's shape
     * and nothing that changes a path.
     */
    private function assertId(string $reference): string
    {
        if (preg_match('/^[A-Za-z0-9]{1,64}$/', $reference) !== 1) {
            throw new InvalidArgumentException("'{$reference}' is not an Elavon id.");
        }

        return $reference;
    }

    private function moment(mixed $value): ?Carbon
    {
        if (! is_string($value) || $value === '') {
            return null;
        }

        // Strict, never `Carbon::parse` — which reads `tomorrow` as a date.
        foreach (['Y-m-d\TH:i:s.vP', 'Y-m-d\TH:i:s.v\Z', 'Y-m-d\TH:i:sP', 'Y-m-d\TH:i:s\Z'] as $format) {
            if (Carbon::canBeCreatedFromFormat($value, $format)) {
                $parsed = Carbon::createFromFormat($format, $value, 'UTC');

                if ($parsed !== null) {
                    return $parsed->utc();
                }
            }
        }

        return null;
    }
}
