<?php

declare(strict_types=1);

namespace App\Modules\Webhooks\Infrastructure;

use App\Modules\Payments\Domain\Contracts\Checkouts;
use App\Modules\Payments\Domain\Contracts\GatewayObjectOwners;
use App\Modules\Payments\Domain\Contracts\MerchantCharges;
use App\Modules\Payments\Domain\Contracts\MerchantCheckouts;
use App\Modules\Payments\Domain\Contracts\MerchantDisputes;
use App\Modules\Payments\Domain\Contracts\MerchantRefunds;
use App\Modules\Payments\Domain\Contracts\Merchants;
use App\Modules\Payments\Domain\Contracts\Payments;
use App\Modules\Payments\Domain\Gateway\ConnectedAccountUnreachable;
use App\Modules\Payments\Domain\Gateway\GatewayCallFailed;
use App\Modules\Payments\Domain\Gateway\GatewayFailure;
use App\Modules\Payments\Domain\Gateway\GatewayObjectKind;
use App\Modules\Payments\Domain\Gateway\GatewayObjectOwner;
use App\Modules\Payments\Domain\MerchantPayment\CheckoutSettlement;
use App\Modules\Platform\Domain\Contracts\TenantContext;
use App\Modules\Platform\Domain\Tenancy\Mode;
use App\Modules\Webhooks\Domain\Contracts\GatewayEventProcessor;
use App\Modules\Webhooks\Domain\Contracts\GatewayEvents;
use App\Modules\Webhooks\Domain\StoredEvent;
use App\Modules\Webhooks\Domain\UnresolvedGatewayObject;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\Log;
use RuntimeException;

/**
 * A router, and deliberately nothing more (specifikáció 12.5, point 4).
 *
 * It decides three things and hands the rest away: which object the event is
 * about, whose that object is, and whether we have already applied something
 * newer. It never reads a figure, a status or an amount out of the payload —
 * the module that owns the object asks the provider and believes the answer.
 * That is the whole of the fourth prohibition, and it is the reason this class
 * has no idea what a payment is.
 */
final readonly class RoutingEventProcessor implements GatewayEventProcessor
{
    /**
     * Which event types we act on, and what kind of object each one names.
     *
     * A closed list on purpose. An open one — "anything starting with
     * payment_intent" — would have us asking the provider about objects we
     * have no handling for, and would quietly start acting on a type Stripe
     * adds next year without anybody deciding to.
     *
     * @var array<string, GatewayObjectKind>
     */
    private const HANDLED = [
        'payment_intent.succeeded' => GatewayObjectKind::PaymentIntent,
        'payment_intent.payment_failed' => GatewayObjectKind::PaymentIntent,
        'payment_intent.requires_action' => GatewayObjectKind::PaymentIntent,
        'payment_intent.processing' => GatewayObjectKind::PaymentIntent,
        'payment_intent.canceled' => GatewayObjectKind::PaymentIntent,
        'payment_intent.partially_funded' => GatewayObjectKind::PaymentIntent,
        'charge.refund.updated' => GatewayObjectKind::Refund,
        'refund.updated' => GatewayObjectKind::Refund,
        'refund.failed' => GatewayObjectKind::Refund,
        // Chargebacks (HUMAN-QUEUE #28). Every step of the dispute's life, so
        // a won or lost outcome and the provider's money movements arrive —
        // each one only a reason to ask the provider what the dispute is now.
        'charge.dispute.created' => GatewayObjectKind::Dispute,
        'charge.dispute.updated' => GatewayObjectKind::Dispute,
        'charge.dispute.closed' => GatewayObjectKind::Dispute,
        'charge.dispute.funds_withdrawn' => GatewayObjectKind::Dispute,
        'charge.dispute.funds_reinstated' => GatewayObjectKind::Dispute,
        // Card collection (HUMAN-QUEUE #119): the hosted checkout finishing or
        // timing out, and a card saved on the provider's card page.
        'checkout.session.completed' => GatewayObjectKind::CheckoutSession,
        'checkout.session.expired' => GatewayObjectKind::CheckoutSession,
        'setup_intent.succeeded' => GatewayObjectKind::SetupIntent,

        // The second provider. Its notification is the ONLY one it sends —
        // the payment finishes on a hosted page, and with no ledger export
        // there is no reconciliation to find what this list misses. An
        // unlisted type is stored and ignored WITHOUT an alarm, which is right
        // for the types nobody subscribed to and was silently wrong here: a
        // SimplePay invoice would simply never have been settled.
        'simplepay.finished' => GatewayObjectKind::PaymentIntent,
        'simplepay.authorized' => GatewayObjectKind::PaymentIntent,
        'simplepay.notauthorized' => GatewayObjectKind::PaymentIntent,
        'simplepay.fraud' => GatewayObjectKind::PaymentIntent,
        'simplepay.cancelled' => GatewayObjectKind::PaymentIntent,
        'simplepay.timeout' => GatewayObjectKind::PaymentIntent,
        'simplepay.init' => GatewayObjectKind::PaymentIntent,
        // `refund` and `reversed` are NOT here. Two entries stood for two
        // status words whose existence this adapter cannot establish — the
        // status constants do not carry them, and nothing has been measured
        // against a live provider. A routed type nobody can produce is not a
        // capability, it is a guess with a `Refund` label on it; HUMAN-QUEUE
        // #61 (g) asks whether those words exist, and they come back here with
        // a test when the answer does.
        'simplepay.inprogress' => GatewayObjectKind::PaymentIntent,

        // The third provider (owner decision, 2026-11-01). Its notifications
        // name a transaction and nothing else, pushed or pulled; each is a
        // reason to GET it back. Voids are not here: a void is answered
        // synchronously (Elavon authorises voids itself), and the one that
        // gives a payment back is already final when it is written.
        'elavon.saleAuthorized' => GatewayObjectKind::PaymentIntent,
        'elavon.saleCaptured' => GatewayObjectKind::PaymentIntent,
        'elavon.saleSettled' => GatewayObjectKind::PaymentIntent,
        'elavon.saleDeclined' => GatewayObjectKind::PaymentIntent,
        'elavon.saleHeldForReview' => GatewayObjectKind::PaymentIntent,
        'elavon.refundAuthorized' => GatewayObjectKind::Refund,
        'elavon.refundCaptured' => GatewayObjectKind::Refund,
        'elavon.refundSettled' => GatewayObjectKind::Refund,
        'elavon.refundDeclined' => GatewayObjectKind::Refund,
        // A card page completing: no Elavon event of its own — the feed
        // reports it (ElavonGateway::notificationsSince()).
        'elavon.checkout.completed' => GatewayObjectKind::CheckoutSession,
        'elavon.card.saved' => GatewayObjectKind::SetupIntent,
    ];

    /**
     * Connect events (ADR 0012 11.) are stored as `<provider>-connect`.
     */
    private const CONNECT_SUFFIX = '-connect';

    /**
     * The Connect events V3b acts on: each is about the account, and each is
     * answered the same way — the account is read back. The checkout events
     * are V4a's, the charge and refund events V4b's (below); every other
     * Connect type (V4c's disputes) is stored and ignored for now.
     */
    private const CONNECT_ACCOUNT_EVENTS = [
        'account.updated',
        'account.application.deauthorized',
        'capability.updated',
    ];

    /**
     * The Connect payment events V4a acts on (ADR 0012 7.): each names a
     * hosted checkout ventPay opened on a merchant's account, and each is
     * answered the same way — the checkout is read back from that account.
     */
    private const CONNECT_CHECKOUT_EVENTS = [
        'checkout.session.completed',
        'checkout.session.expired',
        'checkout.session.async_payment_succeeded',
        'checkout.session.async_payment_failed',
    ];

    /**
     * V4b: an off-session charge on a merchant's account. Each is answered by
     * reading the charge back from that account.
     */
    private const CONNECT_INTENT_EVENTS = [
        'payment_intent.succeeded',
        'payment_intent.payment_failed',
        'payment_intent.requires_action',
        'payment_intent.processing',
    ];

    /**
     * V4b: refunds on a merchant's account — ventPay's own, or one the
     * merchant gave on the provider's dashboard on a charge of ours.
     * `charge.refunded` names the charge; the others name the refund.
     */
    private const CONNECT_REFUND_EVENTS = [
        'charge.refunded',
        'charge.refund.updated',
        'refund.created',
        'refund.updated',
        'refund.failed',
    ];

    /**
     * V4c: disputes on a merchant's account. Each names the dispute, read
     * back from that account and tied to a payment only through the charge
     * ventPay stored (ADR 0012 11.).
     */
    private const CONNECT_DISPUTE_EVENTS = [
        'charge.dispute.created',
        'charge.dispute.updated',
        'charge.dispute.closed',
        'charge.dispute.funds_withdrawn',
        'charge.dispute.funds_reinstated',
    ];

    private const DEAUTHORIZED = 'account.application.deauthorized';

    private const UNKNOWN_ACCOUNT_WINDOW_MINUTES = 15;

    public function __construct(
        private GatewayEvents $events,
        private GatewayObjectOwners $owners,
        private Payments $payments,
        private TenantContext $tenants,
        private Checkouts $checkouts,
        private Merchants $merchants,
        private MerchantCheckouts $merchantCheckouts,
        private MerchantCharges $merchantCharges,
        private MerchantRefunds $merchantRefunds,
        private MerchantDisputes $merchantDisputes,
    ) {}

    /**
     * The Connect event types this processor acts on, for the endpoint script
     * and its contract test.
     *
     * @return list<string>
     */
    public static function connectEvents(): array
    {
        return [...self::CONNECT_ACCOUNT_EVENTS, ...self::CONNECT_CHECKOUT_EVENTS, ...self::CONNECT_INTENT_EVENTS, ...self::CONNECT_REFUND_EVENTS, ...self::CONNECT_DISPUTE_EVENTS];
    }

    /**
     * Which kind of object a type names, from the same closed list
     * `process()` routes by — the one place this repo maps a provider's
     * event type to a `GatewayObjectKind` (PR #91 review NIT). Part of the
     * `GatewayEventProcessor` contract, so a caller that needs to know "is
     * this a dispute event" (the dead-letter alarm in `ProcessGatewayEvent::
     * failed()`) asks through the Domain interface rather than reaching into
     * this Infrastructure class directly, or pattern-matching the type
     * string — which would silently drift from this list the day a type is
     * added or renamed here and not there.
     */
    public function kindFor(string $type): ?GatewayObjectKind
    {
        return self::HANDLED[$type] ?? null;
    }

    public function process(string $gatewayEventId): void
    {
        $event = $this->events->find($gatewayEventId);

        if ($event === null) {
            throw new RuntimeException("No stored gateway event {$gatewayEventId}.");
        }

        if (! $event->isPending()) {
            // Already dealt with. The second delivery of an event that raced
            // past the unique index gets here, and doing the round trip again
            // would be harmless and pointless.
            return;
        }

        if ($event->livemode && Config::get('ventpay.live.payments') !== true) {
            // Held (HUMAN-QUEUE #136 (b)): a live event is not acted on while
            // live payments are off — a second line behind the controller,
            // which does not queue it. It stays pending, and
            // `ventpay:process-held-live-events` queues it once the switch is on.
            return;
        }

        if (self::isConnectProvider($event->provider)) {
            $this->processConnect($event);

            return;
        }

        $kind = $this->kindFor($event->type);

        // On the PROVIDER, not on the type's prefix: the type is built from the
        // provider's own status word, and a future adapter that spells one
        // without the prefix would silently fall back to the quiet branch.
        if ($kind === null && $event->provider === 'simplepay') {
            // NOT the silent branch, for this provider. The quiet "stored and
            // ignored" is right where a provider sends dozens of types nobody
            // subscribed to — that is Stripe. Here the type is built from the
            // provider's own status word, the IPN is the ONLY notification
            // there is, and with no ledger export there is no reconciliation
            // behind it. So an unlisted `simplepay.*` type is by definition
            // something we did not expect, and the one thing it must not do is
            // disappear. Measured: `REFUND` and `REVERSED` came back 200,
            // stored, `ignored`, with no alarm — where the same event under a
            // listed type raises and reaches the dead letter, visibly.
            throw new RuntimeException(
                "A SimplePay notification of type {$event->type} reached the processor and nothing "
                .'handles it. The provider sends one notification per payment and there is no '
                .'reconciliation behind it, so this cannot be ignored quietly.'
            );
        }

        if ($kind === null) {
            // Stored, unprocessed, no alarm. Stripe sends types nobody
            // subscribed to, and an alarm for each would train whoever reads
            // the alarms to ignore them.
            $this->events->markIgnored($event->id);

            return;
        }

        $reference = $event->objectReference;

        if ($reference === null) {
            // Verified, of a type we handle, and naming nothing. That is our
            // parser disagreeing with the provider, not noise — it goes to the
            // dead letter where somebody sees it.
            $this->events->markFailed($event->id, "A {$event->type} event names no object.");

            return;
        }

        $owner = $this->owners->find($event->provider, $reference);

        if ($owner === null && in_array($kind, [GatewayObjectKind::Dispute, GatewayObjectKind::SetupIntent], true) && $event->relatedReference !== null) {
            // The first word of a dispute names an object nobody has seen; the
            // payment it disputes is ours, and it says whose tenant this is.
            // A card saved on the provider's own page is the same: new to us,
            // for a customer who is not. Only the TENANT is taken from it —
            // the object is still synced by its own reference, and the owning
            // module checks that the provider's answer is about that tenant.
            $related = $this->owners->find($event->provider, $event->relatedReference);
            // And only through the kind of object that can vouch for it: a
            // dispute through a payment, a saved card through a customer.
            $vouches = $kind === GatewayObjectKind::Dispute ? GatewayObjectKind::PaymentIntent : GatewayObjectKind::Customer;
            $owner = $related === null || $related->kind !== $vouches ? null : new GatewayObjectOwner($related->tenantId, $kind);
        }

        if ($owner === null) {
            // Usually the notification overtaking our own commit: Stripe fires
            // while the transaction that recorded the reference is still open.
            // Thrown, so the queue backs off and asks again.
            throw UnresolvedGatewayObject::reference($event->provider, $reference);
        }

        if ($this->events->newerProcessedExists($event->id, $event->provider, $reference, $event->providerCreatedAt)) {
            // An event about this object, at least as new, has already been
            // applied. Asking again would read the same current state and
            // change nothing — but it would also make a replay of an old
            // event look like fresh news in the audit trail.
            $this->settle($event, $owner->tenantId, superseded: true);

            return;
        }

        // The world of the secret that verified it (ADR 0004 §7), so the
        // query-back goes with that world's key and lands in that world's rows.
        $this->tenants->runFor(
            $owner->tenantId,
            fn () => in_array($owner->kind, [GatewayObjectKind::CheckoutSession, GatewayObjectKind::SetupIntent], true)
                ? $this->checkouts->syncFromProvider($reference, $owner->kind, $event->provider)
                : $this->payments->syncFromProvider($reference, $owner->kind, $event->provider),
            Mode::fromLivemode($event->livemode),
        );

        $this->settle($event, $owner->tenantId, superseded: false);
    }

    /**
     * A Connect event: the tenant is found only through the account ventPay
     * itself created and claimed (B1) — never through the event's metadata —
     * and the merchant is brought to the read-back account. A live event waits
     * for CONNECT_LIVE as well as for live payments.
     */
    private function processConnect(StoredEvent $event): void
    {
        if ($event->livemode && Config::get('ventpay.live.connect') !== true) {
            return;
        }

        if (in_array($event->type, [...self::CONNECT_INTENT_EVENTS, ...self::CONNECT_REFUND_EVENTS, ...self::CONNECT_DISPUTE_EVENTS], true)) {
            $this->processConnectMoney($event);

            return;
        }

        $checkout = in_array($event->type, self::CONNECT_CHECKOUT_EVENTS, true);

        if (! $checkout && ! in_array($event->type, self::CONNECT_ACCOUNT_EVENTS, true)) {
            $this->events->markIgnored($event->id);

            return;
        }

        if ($checkout) {
            $this->processConnectCheckout($event);

            return;
        }

        $reference = $event->objectReference;

        if ($reference === null) {
            $this->events->markFailed($event->id, "A {$event->type} event names no account.");

            return;
        }

        $provider = substr($event->provider, 0, -strlen(self::CONNECT_SUFFIX));
        $owner = $this->owners->find($provider, $reference);

        if ($owner === null) {
            // Not an account ventPay created — or one whose claim is still
            // being committed (the creation race). Retried briefly for that
            // race; past the window, or on the last attempt
            // (ProcessGatewayEvent::failed), stored and ignored — never a dead
            // letter, never an alert (ADR 0012 11.).
            if ($this->pastUnknownAccountWindow($event)) {
                Log::warning('A Connect event names an account no merchant holds; ignored.', [
                    'gateway_event_id' => $event->id,
                    'type' => $event->type,
                ]);
                $this->events->markIgnored($event->id);

                return;
            }

            throw UnresolvedGatewayObject::reference($event->provider, $reference);
        }

        if ($owner->kind !== GatewayObjectKind::ConnectedAccount) {
            $this->events->markFailed($event->id, "A {$event->type} event names a reference that is not a connected account.");

            return;
        }

        $deauthorized = $event->type === self::DEAUTHORIZED;

        // Every account event is answered by reading the account now, so an
        // older one arriving late changes nothing a newer read did not — but
        // the disconnection is never skipped as "superseded".
        if (! $deauthorized && $this->events->newerProcessedExists($event->id, $event->provider, $reference, $event->providerCreatedAt)) {
            $this->settle($event, $owner->tenantId, superseded: true);

            return;
        }

        try {
            $found = $this->tenants->runFor(
                $owner->tenantId,
                fn (): bool => $this->merchants->syncAccount($provider, $reference, $deauthorized),
                Mode::fromLivemode($event->livemode),
            );
        } catch (GatewayCallFailed $e) {
            if ($e->failure === GatewayFailure::TemporarilyUnavailable) {
                throw $e;
            }

            $this->events->markFailed($event->id, "The provider refused the account read-back ({$e->failure->value}).");

            return;
        } catch (ConnectedAccountUnreachable) {
            $this->events->markFailed($event->id, 'The provider no longer shows the platform this account, and the event was not a disconnection.');

            return;
        }

        if ($found !== true) {
            $this->events->markFailed($event->id, 'No merchant in this world holds the account.');

            return;
        }

        $this->settle($event, $owner->tenantId, superseded: false);
    }

    /**
     * A Connect checkout event (V4a): the tenant is found only through the
     * checkout reference ventPay itself stored and claimed — never the
     * event's metadata (ADR 0012 14., B1) — and the settlement holds the
     * event's account, the world and the amount against what was stored.
     */
    private function processConnectCheckout(StoredEvent $event): void
    {
        $reference = $event->objectReference;
        $account = $event->relatedReference;

        if ($reference === null || $account === null) {
            $this->events->markFailed($event->id, "A {$event->type} event names no checkout or no account.");

            return;
        }

        $provider = substr($event->provider, 0, -strlen(self::CONNECT_SUFFIX));
        $owner = $this->owners->find($provider, $reference);

        if ($owner === null) {
            // Not a checkout ventPay opened — another platform's, or a merchant's
            // own Dashboard sale — or one whose claim is still being committed.
            // The same window as an unknown account, then stored and ignored.
            if ($this->pastUnknownAccountWindow($event)) {
                Log::warning('A Connect checkout event names a checkout no merchant payment holds; ignored.', [
                    'gateway_event_id' => $event->id,
                    'type' => $event->type,
                ]);
                $this->events->markIgnored($event->id);

                return;
            }

            throw UnresolvedGatewayObject::reference($event->provider, $reference);
        }

        if ($owner->kind !== GatewayObjectKind::CheckoutSession) {
            $this->events->markFailed($event->id, "A {$event->type} event names a reference that is not a checkout.");

            return;
        }

        try {
            $outcome = $this->tenants->runFor(
                $owner->tenantId,
                fn (): CheckoutSettlement => $this->merchantCheckouts->settle($provider, $account, $reference, $event->livemode),
                Mode::fromLivemode($event->livemode),
            );
        } catch (GatewayCallFailed $e) {
            if ($e->failure === GatewayFailure::TemporarilyUnavailable) {
                throw $e;
            }

            $this->events->markFailed($event->id, "The provider refused the checkout read-back ({$e->failure->value}).");

            return;
        }

        match ($outcome) {
            CheckoutSettlement::Settled => $this->settle($event, $owner->tenantId, superseded: false),
            CheckoutSettlement::Unknown => $this->events->markFailed($event->id, 'No merchant payment in this world holds the checkout.'),
            CheckoutSettlement::Mismatch => $this->events->markFailed($event->id, 'The checkout\'s account, world or amount does not match the merchant payment.'),
            // Only an off-session charge answers NotYet; a checkout never does.
            CheckoutSettlement::NotYet => $this->events->markFailed($event->id, 'No merchant payment in this world holds the checkout.'),
        };
    }

    /**
     * A Connect charge or refund event (V4b). The tenant is found through the
     * merchant ACCOUNT ventPay created and claimed — the charge or refund it
     * names may be new to us (a refund given on the provider's dashboard) —
     * and the object is then resolved, inside that tenant and world, only
     * through a charge ventPay stored on that account (B1). One that is not
     * ours is the merchant's own business: stored and ignored, never
     * imported, never an alarm.
     */
    private function processConnectMoney(StoredEvent $event): void
    {
        $reference = $event->objectReference;
        $account = $event->relatedReference;

        if ($reference === null || $account === null) {
            $this->events->markFailed($event->id, "A {$event->type} event names no object or no account.");

            return;
        }

        $provider = substr($event->provider, 0, -strlen(self::CONNECT_SUFFIX));
        $owner = $this->owners->find($provider, $account);

        if ($owner === null) {
            if ($this->pastUnknownAccountWindow($event)) {
                Log::warning('A Connect payment event names an account no merchant holds; ignored.', [
                    'gateway_event_id' => $event->id,
                    'type' => $event->type,
                ]);
                $this->events->markIgnored($event->id);

                return;
            }

            throw UnresolvedGatewayObject::reference($event->provider, $account);
        }

        if ($owner->kind !== GatewayObjectKind::ConnectedAccount) {
            $this->events->markFailed($event->id, "A {$event->type} event names an account reference that is not a connected account.");

            return;
        }

        try {
            $outcome = $this->tenants->runFor(
                $owner->tenantId,
                fn (): CheckoutSettlement => match (true) {
                    in_array($event->type, self::CONNECT_INTENT_EVENTS, true) => $this->merchantCharges->settleIntent($provider, $account, $reference, $event->livemode),
                    in_array($event->type, self::CONNECT_DISPUTE_EVENTS, true) => $this->merchantDisputes->sync($provider, $account, $reference, $event->livemode),
                    $event->type === 'charge.refunded' => $this->merchantRefunds->syncChargeRefunds($provider, $account, $reference, $event->livemode),
                    default => $this->merchantRefunds->syncRefund($provider, $account, $reference, $event->livemode),
                },
                Mode::fromLivemode($event->livemode),
            );
        } catch (GatewayCallFailed $e) {
            if ($e->failure === GatewayFailure::TemporarilyUnavailable) {
                throw $e;
            }

            $this->events->markFailed($event->id, "The provider refused the read-back ({$e->failure->value}).");

            return;
        }

        if ($outcome === CheckoutSettlement::NotYet) {
            // An off-session charge on this account is in flight and its
            // answer not yet recorded: this may be its intent. Retried, like
            // an account not yet claimed (V3b), until the window passes.
            if (! $this->pastUnknownAccountWindow($event)) {
                throw UnresolvedGatewayObject::reference($event->provider, $reference);
            }

            $outcome = CheckoutSettlement::Unknown;
        }

        match ($outcome) {
            CheckoutSettlement::Settled => $this->settle($event, $owner->tenantId, superseded: false),
            CheckoutSettlement::Unknown => $this->events->markIgnored($event->id),
            CheckoutSettlement::Mismatch => $this->events->markFailed($event->id, 'The object\'s account, world or amount does not match the merchant payment.'),
        };
    }

    /**
     * The creation race lasts as long as one transaction; fifteen minutes of
     * the provider's own clock is generous for it.
     */
    private function pastUnknownAccountWindow(StoredEvent $event): bool
    {
        return $event->providerCreatedAt !== null
            && Carbon::parse($event->providerCreatedAt)->lt(Carbon::now()->subMinutes(self::UNKNOWN_ACCOUNT_WINDOW_MINUTES));
    }

    public static function isConnectProvider(string $provider): bool
    {
        return str_ends_with($provider, self::CONNECT_SUFFIX);
    }

    private function settle(StoredEvent $event, string $tenantId, bool $superseded): void
    {
        if ($superseded) {
            Log::info('A gateway event was superseded by a newer one.', [
                'gateway_event_id' => $event->id,
                'type' => $event->type,
            ]);
        }

        // The provider's own moment, not ours: it is what the next event out
        // of order will be compared against, and our clock would make every
        // replay the newest thing that ever happened.
        $this->events->markProcessed($event->id, $tenantId, $event->providerCreatedAt);
    }
}
