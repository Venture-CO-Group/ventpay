<?php

declare(strict_types=1);

namespace App\Modules\Payments\Infrastructure;

use App\Modules\Customers\Domain\Contracts\Customers;
use App\Modules\Payments\Domain\Checkout\CheckoutRef;
use App\Modules\Payments\Domain\Contracts\Checkouts;
use App\Modules\Payments\Domain\Contracts\GatewayObjectOwners;
use App\Modules\Payments\Domain\Contracts\HostedCheckoutGateway;
use App\Modules\Payments\Domain\Contracts\PaymentGateway;
use App\Modules\Payments\Domain\Contracts\Payments;
use App\Modules\Payments\Domain\Gateway\CheckoutSessionRequest;
use App\Modules\Payments\Domain\Gateway\CheckoutStatus;
use App\Modules\Payments\Domain\Gateway\ConfirmedSetup;
use App\Modules\Payments\Domain\Gateway\GatewayCallFailed;
use App\Modules\Payments\Domain\Gateway\GatewayContradiction;
use App\Modules\Payments\Domain\Gateway\GatewayObjectKind;
use App\Modules\Payments\Domain\GatewayTakesNoNewCharges;
use App\Modules\Payments\Domain\UnknownGatewayObject;
use App\Modules\Payments\Domain\UnsupportedCapability;
use App\Modules\Platform\Domain\Contracts\AuditLog;
use App\Modules\Platform\Domain\Contracts\CurrentActor;
use App\Modules\Platform\Domain\Contracts\Outbox;
use App\Modules\Platform\Domain\Contracts\TenantContext;
use App\Modules\Platform\Domain\Outbox\OutboxEvent;
use Illuminate\Database\DatabaseManager;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\Date;
use Illuminate\Support\Str;
use InvalidArgumentException;

/**
 * Card collection on the provider's hosted page (HUMAN-QUEUE #119).
 *
 * The card never reaches us (SAQ-A): the customer types it into the
 * provider's page, and what we keep is the provider's token, the brand and
 * the last four — and the consent, as the mandate. The page's notification is
 * a reason to ask; what the provider answers is what gets stored.
 */
final readonly class DatabaseCheckouts implements Checkouts
{
    public function __construct(
        private DatabaseManager $database,
        private TenantContext $tenants,
        private GatewayFactory $gateways,
        private GatewayCustomerReferences $gatewayCustomers,
        private GatewayObjectOwners $owners,
        private Payments $payments,
        private Customers $customers,
        private Outbox $outbox,
        private AuditLog $audit,
        private CurrentActor $actors,
    ) {}

    public function start(
        string $customerId,
        string $successUrl,
        string $cancelUrl,
        string $clientReference,
        string $idempotencyKey,
    ): CheckoutRef {
        if ($idempotencyKey === '' || strlen($idempotencyKey) > 191 || $clientReference === '' || strlen($clientReference) > 191) {
            throw new InvalidArgumentException('A checkout needs an idempotency key and a client reference of at most 191 characters.');
        }

        $existing = $this->table()->where('idempotency_key', $idempotencyKey)->first();

        if ($existing !== null && $existing->gateway_reference !== null) {
            // The same request again. Its page cannot be handed out a second
            // time — the URL is not kept — so the caller gets the checkout and
            // starts a new one if the customer lost the page.
            return $this->refFrom($existing);
        }

        $this->customers->assertWritable($customerId);

        if (! $this->payments->takesNewCharges()) {
            // A card saved on an account the owner switched off would be the
            // first thing the next renewal refuses (HUMAN-QUEUE #71 b).
            throw GatewayTakesNoNewCharges::for($this->provider());
        }

        $gateway = $this->hosted();
        $customerReference = $this->gatewayCustomers->for($customerId, $gateway);

        if ($existing !== null) {
            // Written, and the provider never answered: the same page is
            // asked for again under the same provider-side key, so a session
            // the provider did make is the one we get back.
            $id = (string) $existing->id;
            $customerId = (string) $existing->customer_id;
            $clientReference = (string) $existing->client_reference;
        } else {
            $id = (string) Str::uuid();
            $now = Date::now();

            // Our row first, then the provider: a provider session whose row
            // failed to write would be a page that completes into nothing.
            $this->table()->insert([
                'id' => $id,
                'tenant_id' => $this->tenants->id(),
                'customer_id' => $customerId,
                'client_reference' => $clientReference,
                'idempotency_key' => $idempotencyKey,
                'provider' => $this->provider(),
                'status' => CheckoutStatus::Open->value,
                'created_at' => $now,
                'updated_at' => $now,
            ]);
        }

        $session = $gateway->createCheckoutSession(new CheckoutSessionRequest(
            customerReference: $customerReference,
            successUrl: $successUrl,
            cancelUrl: $cancelUrl,
            checkoutId: $id,
            // From our checkout, never random (spec 12.4).
            idempotencyKey: 'checkout:'.$id,
            consentText: (string) Config::get($this->termsText() === null
                ? 'ventpay.payments.checkout_mandate.text'
                : 'ventpay.payments.checkout_mandate.with_terms.text'),
            termsText: $this->termsText(),
        ));

        if ($session->customerReference !== $customerReference) {
            throw GatewayContradiction::differentCustomer($session->reference, $customerReference, $session->customerReference);
        }

        $this->database->connection()->transaction(function () use ($id, $session): void {
            $this->table()->where('id', $id)->update([
                'gateway_reference' => $session->reference,
                'expires_at' => $session->expiresAt,
                'updated_at' => Date::now(),
            ]);
            // Whose page this is, for the notification that will come back
            // naming nothing but the provider's reference.
            $this->owners->claim($session->reference, GatewayObjectKind::CheckoutSession);
        });

        $this->audit->record(
            action: 'checkout.started',
            resourceType: 'checkout_session',
            resourceId: $id,
            actor: $this->actors->actor(),
            changes: ['customer_id' => $customerId, 'client_reference' => $clientReference],
        );

        return new CheckoutRef(
            id: $id,
            customerId: $customerId,
            clientReference: $clientReference,
            status: CheckoutStatus::Open,
            url: $session->url,
            expiresAt: $session->expiresAt,
            completedAt: null,
            paymentMethodId: null,
        );
    }

    public function find(string $checkoutId): ?CheckoutRef
    {
        if (! Str::isUuid($checkoutId)) {
            return null;
        }

        $row = $this->table()->where('id', $checkoutId)->first();

        return $row === null ? null : $this->refFrom($row);
    }

    public function findByIdempotencyKey(string $idempotencyKey): ?CheckoutRef
    {
        $row = $this->table()->where('idempotency_key', $idempotencyKey)->first();

        return $row === null ? null : $this->refFrom($row);
    }

    public function portal(string $customerId, string $returnUrl, string $idempotencyKey): string
    {
        $this->customers->assertWritable($customerId);
        $gateway = $this->hosted();

        $url = $gateway->createPortalSession(
            $this->gatewayCustomers->for($customerId, $gateway),
            $returnUrl,
            'portal:'.$customerId.':'.$idempotencyKey,
        );

        $this->audit->record(
            action: 'checkout.portal_opened',
            resourceType: 'customer',
            resourceId: $customerId,
            actor: $this->actors->actor(),
        );

        return $url;
    }

    public function syncFromProvider(string $gatewayReference, GatewayObjectKind $kind): void
    {
        match ($kind) {
            GatewayObjectKind::CheckoutSession => $this->syncCheckout($gatewayReference),
            GatewayObjectKind::SetupIntent => $this->syncSetup($gatewayReference),
            default => throw new InvalidArgumentException("A {$kind->value} is not a checkout's object."),
        };
    }

    private function syncCheckout(string $reference): void
    {
        $row = $this->table()->where('provider', $this->provider())->where('gateway_reference', $reference)->first();

        if ($row === null) {
            throw UnknownGatewayObject::reference($reference);
        }

        if ((string) $row->status !== CheckoutStatus::Open->value) {
            // Settled already: a repeat notification, or the second of the
            // two the provider sends for one page. Nothing left to ask.
            return;
        }

        $gateway = $this->hosted();
        $session = $gateway->findCheckoutSession($reference);

        if ($session === null) {
            throw GatewayCallFailed::unanswered("what became of checkout {$reference}");
        }

        $customerId = (string) $row->customer_id;
        $customerReference = $this->gatewayCustomers->for($customerId, $gateway);

        if ($session->customerReference !== $customerReference) {
            throw GatewayContradiction::differentCustomer($reference, $customerReference, $session->customerReference);
        }

        if ($session->status === CheckoutStatus::Open) {
            // Notified early, or replayed: the page is still open.
            return;
        }

        if ($session->status === CheckoutStatus::Expired) {
            $expired = $this->table()->where('id', $row->id)->where('status', CheckoutStatus::Open->value)
                ->update(['status' => CheckoutStatus::Expired->value, 'updated_at' => Date::now()]);

            if ($expired === 1) {
                $this->audit->record(
                    action: 'checkout.expired',
                    resourceType: 'checkout_session',
                    resourceId: (string) $row->id,
                    actor: $this->actors->actor(),
                );
            }

            return;
        }

        if ($session->setupReference === null) {
            throw GatewayCallFailed::unanswered("which card checkout {$reference} saved");
        }

        $setup = $gateway->findSetup($session->setupReference);

        if ($setup === null) {
            throw GatewayCallFailed::unanswered("what became of {$session->setupReference}");
        }

        if (! $setup->usable()) {
            // Complete, and no card fit for renewals: the provider and we
            // disagree about what the page was for. Not stored, not shrugged
            // off — the queue retries and the dead letter shows it.
            throw GatewayContradiction::unusableSetup($reference);
        }

        $paymentMethodId = $this->storeConfirmed($setup, $customerId, $customerReference, $session->termsAccepted);

        $this->database->connection()->transaction(function () use ($row, $paymentMethodId, $customerId, $session): void {
            $completed = $this->table()->where('id', $row->id)->where('status', CheckoutStatus::Open->value)->update([
                'status' => CheckoutStatus::Complete->value,
                'completed_at' => Date::now(),
                'payment_method_id' => $paymentMethodId,
                'updated_at' => Date::now(),
            ]);

            if ($completed !== 1) {
                return;
            }

            $this->outbox->recordOnce(new OutboxEvent('checkout.completed', [
                'checkout_id' => (string) $row->id,
                'customer_id' => $customerId,
                'client_reference' => (string) $row->client_reference,
                'payment_method_id' => $paymentMethodId,
            ]), 'checkout.completed:'.$row->id);

            $this->audit->record(
                action: 'checkout.completed',
                resourceType: 'checkout_session',
                resourceId: (string) $row->id,
                actor: $this->actors->actor(),
                changes: [
                    'payment_method_id' => $paymentMethodId,
                    // The acceptance the provider reported, with the version
                    // that was on the page: the evidence a withdrawal dispute
                    // is answered with (ÁSZF 8.2).
                    'terms_accepted' => $session->termsAccepted,
                    'terms_version' => $session->termsAccepted ? (string) Config::get('ventpay.payments.terms.version') : null,
                ],
            );
        });
    }

    /**
     * A card saved outside a checkout of ours — the provider's card page.
     */
    private function syncSetup(string $reference): void
    {
        $gateway = $this->hosted();
        $setup = $gateway->findSetup($reference);

        if ($setup === null) {
            throw GatewayCallFailed::unanswered("what became of {$reference}");
        }

        if (! $setup->usable()) {
            // Abandoned, or saved for one payment only: nothing to keep.
            return;
        }

        $customerId = $setup->customerReference === null ? null : $this->gatewayCustomers->customerOf($setup->customerReference);

        if ($customerId === null) {
            throw UnknownGatewayObject::reference($reference);
        }

        $this->storeConfirmed($setup, $customerId, (string) $setup->customerReference);
    }

    /**
     * The card and the consent, together or not at all. Idempotent: the
     * token is the card's identity, and a card with a live mandate gets no
     * second one — the checkout's two notifications both arrive here.
     */
    private function storeConfirmed(ConfirmedSetup $setup, string $customerId, string $customerReference, bool $termsAccepted = false): string
    {
        if ($setup->customerReference !== $customerReference) {
            throw GatewayContradiction::differentCustomer($setup->reference, $customerReference, $setup->customerReference);
        }

        // The text the page actually showed: the one naming the terms only when
        // the customer accepted them there — a mandate quoting terms nobody
        // was shown would claim a consent that was never given.
        $mandate = $termsAccepted ? 'ventpay.payments.checkout_mandate.with_terms' : 'ventpay.payments.checkout_mandate';

        return $this->database->connection()->transaction(function () use ($setup, $customerId, $mandate): string {
            $method = $this->payments->storePaymentMethod(
                $customerId,
                (string) $setup->paymentMethodToken,
                $setup->brand,
                $setup->lastFour,
                $setup->country,
                $setup->expMonth,
                $setup->expYear,
            );

            if ($method->customerId !== $customerId) {
                throw GatewayContradiction::differentCustomer($setup->reference, $customerId, $method->customerId);
            }

            // Held, so the two notifications of one page cannot both find no
            // mandate and both write one.
            $this->database->connection()->table('payment_methods')->where('id', $method->id)->lockForUpdate()->first();

            $hasMandate = $this->database->connection()->table('mandates')
                ->where('payment_method_id', $method->id)
                ->whereNull('revoked_at')
                ->exists();

            if (! $hasMandate) {
                // The consent the provider's page showed for a card saved for
                // later. No country: the page tells us none, and the twelfth
                // prohibition rules out the address it came from.
                $mandate = $this->payments->acceptMandate(
                    $method->id,
                    (string) Config::get($mandate.'.text_version'),
                    (string) Config::get($mandate.'.text'),
                );

                if ($setup->mandateReference !== null) {
                    $this->database->connection()->table('mandates')->where('id', $mandate->id)
                        ->update(['gateway_reference' => $setup->mandateReference, 'updated_at' => Date::now()]);
                }
            }

            return $method->id;
        });
    }

    /**
     * The terms acceptance shown on the page, or null while no terms URL is
     * configured (HUMAN-QUEUE #113: the ÁSZF has to be published first, and
     * its address set in the provider account's public details too).
     */
    private function termsText(): ?string
    {
        $url = (string) Config::get('ventpay.payments.terms.url', '');

        if ($url === '') {
            return null;
        }

        return str_replace(
            [':url', ':version'],
            [$url, (string) Config::get('ventpay.payments.terms.version')],
            (string) Config::get('ventpay.payments.terms.acceptance_text'),
        );
    }

    private function hosted(): HostedCheckoutGateway&PaymentGateway
    {
        $gateway = $this->gateways->make();
        $gateway->capabilities()->require('hosted_checkout');

        if (! $gateway instanceof HostedCheckoutGateway) {
            throw UnsupportedCapability::of('hosted_checkout');
        }

        return $gateway;
    }

    private function refFrom(object $row): CheckoutRef
    {
        return new CheckoutRef(
            id: (string) $row->id,
            customerId: (string) $row->customer_id,
            clientReference: (string) $row->client_reference,
            status: CheckoutStatus::from((string) $row->status),
            url: null,
            expiresAt: $row->expires_at === null ? null : Carbon::parse((string) $row->expires_at),
            completedAt: $row->completed_at === null ? null : Carbon::parse((string) $row->completed_at),
            paymentMethodId: $row->payment_method_id === null ? null : (string) $row->payment_method_id,
        );
    }

    private function provider(): string
    {
        return (string) Config::get('ventpay.payments.driver', 'null');
    }

    private function table(): Builder
    {
        return $this->database->connection()->table('checkout_sessions');
    }
}
