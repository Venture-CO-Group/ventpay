<?php

declare(strict_types=1);

namespace App\Modules\Payments\Infrastructure;

use App\Modules\Payments\Domain\Contracts\ConnectGateway;
use App\Modules\Payments\Domain\Contracts\MerchantPaymentMethods;
use App\Modules\Payments\Domain\Contracts\MerchantPlatformCards;
use App\Modules\Payments\Domain\Gateway\ClonePaymentMethodRequest;
use App\Modules\Payments\Domain\Gateway\GatewayCallFailed;
use App\Modules\Payments\Domain\Gateway\GatewayFailure;
use App\Modules\Payments\Domain\Gateway\GatewayRequestNotSent;
use App\Modules\Payments\Domain\MerchantPayment\CardBrand;
use App\Modules\Payments\Domain\MerchantPayment\MandateOffer;
use App\Modules\Payments\Domain\MerchantPayment\MerchantPaymentNotFound;
use App\Modules\Payments\Domain\MerchantPayment\PlatformCardChoice;
use App\Modules\Payments\Domain\MerchantPayment\PlatformCardClone;
use App\Modules\Payments\Domain\MerchantPayment\PlatformCardNotOffered;
use App\Modules\Payments\Domain\MerchantPayment\PlatformCardRequest;
use App\Modules\Payments\Domain\UnsupportedCapability;
use App\Modules\Platform\Domain\Contracts\AuditLog;
use App\Modules\Platform\Domain\Contracts\CurrentActor;
use App\Modules\Platform\Domain\Contracts\TenantContext;
use DateTimeImmutable;
use Illuminate\Database\DatabaseManager;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;
use Throwable;

/**
 * A guest's platform saved card at a merchant (Connect V6b, ADR 0012 14. (a),
 * HUMAN-QUEUE #169 — owner decision (b)). See the contract for the three steps.
 *
 * Only the guest's OWN card is ever cloned: it is found through the guest the
 * payment link names, never through an id alone. Another guest's card, a
 * detached one, one saved without a mandate or at another provider, and one
 * that does not exist are one answer (`PlatformCardNotOffered`).
 *
 * The clone's idempotency key is derived from the guest's acceptance on the
 * page, so a lost answer and a retry clone the SAME card; the card's own keys
 * (`merchant-payment-method:<id>:attach` / `:detach`) come from the record.
 * Nothing here is written to a log or the audit trail that identifies a card:
 * ventPay ids only.
 */
final readonly class GatewayMerchantPlatformCards implements MerchantPlatformCards
{
    public function __construct(
        private DatabaseManager $database,
        private GatewayFactory $gateways,
        private TenantContext $tenants,
        private AuditLog $audit,
        private CurrentActor $actors,
        private MerchantPaymentMethods $methods,
    ) {}

    public function choicesFor(string $merchantId, string $customerId): array
    {
        $provider = $this->providerOf($merchantId);

        if ($provider === null || ! Str::isUuid($customerId)) {
            return [];
        }

        return array_values(array_map(fn (object $row): PlatformCardChoice => new PlatformCardChoice(
            id: (string) $row->id,
            brand: CardBrand::tryFrom((string) $row->brand) ?? CardBrand::Other,
            lastFour: (string) $row->last_four,
            expMonth: $row->exp_month === null ? null : (int) $row->exp_month,
            expYear: $row->exp_year === null ? null : (int) $row->exp_year,
        ), $this->offerable($provider, $customerId)
            ->get(['id', 'brand', 'last_four', 'exp_month', 'exp_year'])->all()));
    }

    public function clone(PlatformCardRequest $request): PlatformCardClone
    {
        $link = $this->table('merchant_gateway_accounts')->where('merchant_id', $request->merchantId)->first(['provider', 'account_reference']);

        if ($link === null || ! Str::isUuid($request->customerId) || ! Str::isUuid($request->platformPaymentMethodId)) {
            throw PlatformCardNotOffered::make();
        }

        $provider = (string) $link->provider;
        $account = (string) $link->account_reference;
        $card = $this->offerable($provider, $request->customerId)->where('id', $request->platformPaymentMethodId)->first();

        if ($card === null) {
            throw PlatformCardNotOffered::make();
        }

        $live = $this->table('merchant_payment_methods')
            ->where('merchant_id', $request->merchantId)
            ->where('customer_id', $request->customerId)
            ->where('cloned_from_payment_method_id', $request->platformPaymentMethodId)
            ->whereNull('detached_at')
            ->first();

        if ($live !== null && $live->provider_attached_at !== null) {
            // The same card already attached here: nothing to clone.
            return new PlatformCardClone(
                merchantId: $request->merchantId,
                customerId: $request->customerId,
                platformPaymentMethodId: $request->platformPaymentMethodId,
                providerReference: (string) $live->provider_reference,
                merchantCustomerReference: (string) $this->table('merchant_customers')
                    ->where('merchant_id', $request->merchantId)->where('customer_id', $request->customerId)->value('provider_reference'),
                brand: (string) $live->brand,
                lastFour: (string) $live->last4,
                expMonth: (int) $live->exp_month,
                expYear: (int) $live->exp_year,
                existingMethodId: (string) $live->id,
            );
        }

        if ($live !== null) {
            // A pending clone an earlier attempt left (its attachment never
            // finished): revoked first, so its slot is free and nothing keeps a
            // consent the guest is about to give again.
            $this->methods->detach($request->merchantId, $request->customerId, (string) $live->id);
        }

        $gateway = $this->gatewayFor($provider);

        $platformCustomer = $this->table('gateway_customers')
            ->where('customer_id', $request->customerId)
            ->where('provider', $provider)
            ->where('livemode', $this->tenants->mode()->isLive())
            ->value('gateway_reference');

        if (! is_string($platformCustomer)) {
            throw PlatformCardNotOffered::make();
        }

        $known = $this->table('merchant_customers')
            ->where('merchant_id', $request->merchantId)->where('customer_id', $request->customerId)->value('provider_reference');

        // The guest at the merchant: derived from the pair, never random, so a
        // retry reaches the customer the first call made. Recorded only when
        // the mandate is (`keep()`): a refused clone leaves nothing of ours.
        $merchantCustomer = is_string($known) ? $known : $gateway->createMerchantCustomer(
            $account,
            $request->customerId,
            "merchant-customer:{$request->merchantId}:{$request->customerId}",
        );

        $cloned = $gateway->cloneMerchantPaymentMethod(new ClonePaymentMethodRequest(
            accountReference: $account,
            platformCustomerReference: $platformCustomer,
            platformPaymentMethodReference: (string) $card->gateway_token,
            idempotencyKey: 'merchant-pm-clone:'.$request->requestKey,
        ));

        if ($cloned->livemode !== $this->tenants->mode()->isLive()) {
            // The provider's own world is not the one asked in: not a card to keep.
            throw GatewayCallFailed::because('clone a saved card', GatewayFailure::RequestRejected);
        }

        return new PlatformCardClone(
            merchantId: $request->merchantId,
            customerId: $request->customerId,
            platformPaymentMethodId: $request->platformPaymentMethodId,
            providerReference: $cloned->reference,
            merchantCustomerReference: $merchantCustomer,
            brand: $cloned->brand,
            lastFour: $cloned->lastFour,
            expMonth: $cloned->expMonth,
            expYear: $cloned->expYear,
            existingMethodId: null,
        );
    }

    public function keep(PlatformCardClone $clone, MandateOffer $offer, DateTimeImmutable $acceptedAt): string
    {
        return $this->database->connection()->transaction(function () use ($clone, $offer, $acceptedAt): string {
            $now = Carbon::now();
            $tenant = $this->tenants->id();
            $live = $this->tenants->mode()->isLive();

            $recorded = $this->table('merchant_customers')->insertOrIgnore([
                'id' => $customerRecord = (string) Str::uuid(),
                'tenant_id' => $tenant,
                'livemode' => $live,
                'merchant_id' => $clone->merchantId,
                'customer_id' => $clone->customerId,
                'provider_reference' => $clone->merchantCustomerReference,
                'created_at' => $now,
                'updated_at' => $now,
            ]);

            if ($recorded === 1) {
                // Who is now known at which merchant — not the provider's id.
                $this->audit->record(
                    action: 'merchant_customer.recorded',
                    resourceType: 'merchant_customer',
                    resourceId: $customerRecord,
                    actor: $this->actors->actor(),
                    changes: ['merchant_id' => $clone->merchantId, 'customer_id' => $clone->customerId],
                );
            }

            $mandateId = (string) Str::uuid();

            $this->table('merchant_mandates')->insert([
                'id' => $mandateId,
                'tenant_id' => $tenant,
                'livemode' => $live,
                'merchant_id' => $clone->merchantId,
                'customer_id' => $clone->customerId,
                'text_version' => $offer->textVersion,
                'text' => $offer->text,
                'purposes' => json_encode($offer->purposeValues(), JSON_THROW_ON_ERROR),
                'max_amount_minor' => $offer->maxAmount->amountMinor,
                'max_charges_per_day' => $offer->maxChargesPerDay,
                'currency' => $offer->maxAmount->currency->code,
                'accepted_at' => $acceptedAt,
                // No geo source, and never from the IP (12th prohibition).
                'accepted_country' => null,
                'created_at' => $now,
                'updated_at' => $now,
            ]);

            if ($clone->existingMethodId !== null) {
                // The same clone again: the newer consent is the one in force.
                $this->table('merchant_payment_methods')->where('id', $clone->existingMethodId)->update([
                    'mandate_id' => $mandateId,
                    'updated_at' => $now,
                ]);
                $methodId = $clone->existingMethodId;
            } else {
                $methodId = (string) Str::uuid();

                $this->table('merchant_payment_methods')->insert([
                    'id' => $methodId,
                    'tenant_id' => $tenant,
                    'livemode' => $live,
                    'merchant_id' => $clone->merchantId,
                    'customer_id' => $clone->customerId,
                    'mandate_id' => $mandateId,
                    'scope' => 'platform',
                    'type' => 'card',
                    'brand' => (CardBrand::tryFrom($clone->brand) ?? CardBrand::Other)->value,
                    'last4' => $clone->lastFour,
                    'exp_month' => $clone->expMonth,
                    'exp_year' => $clone->expYear,
                    'provider_reference' => $clone->providerReference,
                    'cloned_from_payment_method_id' => $clone->platformPaymentMethodId,
                    'created_at' => $now,
                    'updated_at' => $now,
                ]);
            }

            // What was agreed to and for what — no card detail, no reference.
            $this->audit->record(
                action: 'merchant_mandate.recorded',
                resourceType: 'merchant_mandate',
                resourceId: $mandateId,
                actor: $this->actors->actor(),
                changes: [
                    'merchant_id' => $clone->merchantId,
                    'text_version' => $offer->textVersion,
                    'max_amount_minor' => $offer->maxAmount->amountMinor,
                    'max_charges_per_day' => $offer->maxChargesPerDay,
                    'currency' => $offer->maxAmount->currency->code,
                ],
            );

            // The platform card it came from, by ventPay's id; never a reference.
            $this->audit->record(
                action: 'merchant_payment_method.cloned',
                resourceType: 'merchant_payment_method',
                resourceId: $methodId,
                actor: $this->actors->actor(),
                changes: [
                    'merchant_id' => $clone->merchantId,
                    'cloned_from_payment_method_id' => $clone->platformPaymentMethodId,
                    'mandate_id' => $mandateId,
                    'reused' => $clone->existingMethodId !== null,
                ],
            );

            return $methodId;
        });
    }

    public function attach(string $methodId): void
    {
        $card = Str::isUuid($methodId) ? $this->table('merchant_payment_methods')->where('id', $methodId)->first() : null;

        if ($card === null) {
            throw MerchantPaymentNotFound::for('payment_method');
        }

        if ($card->provider_attached_at !== null) {
            return;
        }

        $link = $this->table('merchant_gateway_accounts')->where('merchant_id', $card->merchant_id)->first(['provider', 'account_reference']);
        $customer = $this->table('merchant_customers')
            ->where('merchant_id', $card->merchant_id)->where('customer_id', $card->customer_id)->value('provider_reference');

        try {
            if ($link === null || ! is_string($customer)) {
                throw new GatewayRequestNotSent('The merchant has no provider account, or the guest no customer there.');
            }

            $this->gatewayFor((string) $link->provider)->attachMerchantPaymentMethod(
                (string) $link->account_reference,
                (string) $card->provider_reference,
                $customer,
                "merchant-payment-method:{$methodId}:attach",
            );
        } catch (Throwable $failed) {
            // Refused, or no answer: the card MAY be attached, and no mandate is
            // worth that. Revoked here at once and detached at the provider (with
            // the card's own key; the sweeper finishes it if that does not answer).
            $this->methods->detach((string) $card->merchant_id, (string) $card->customer_id, $methodId);

            throw $failed;
        }

        $now = Carbon::now();

        $this->table('merchant_payment_methods')->where('id', $methodId)->whereNull('provider_attached_at')
            ->update(['provider_attached_at' => $now, 'updated_at' => $now]);

        $this->audit->record(
            action: 'merchant_payment_method.attached',
            resourceType: 'merchant_payment_method',
            resourceId: $methodId,
            actor: $this->actors->actor(),
            changes: ['merchant_id' => (string) $card->merchant_id],
        );
    }

    /**
     * The guest's own platform cards that can be offered at a provider: not
     * detached, with a platform mandate in force, and with what a person
     * recognises them by.
     */
    private function offerable(string $provider, string $customerId): Builder
    {
        return $this->table('payment_methods')
            ->where('customer_id', $customerId)
            ->where('provider', $provider)
            ->whereNull('detached_at')
            ->whereNotNull('brand')
            ->whereNotNull('last_four')
            ->whereExists(fn (Builder $q) => $q->selectRaw('1')->from('mandates')
                ->whereColumn('mandates.payment_method_id', 'payment_methods.id')
                ->whereNull('mandates.revoked_at'))
            ->orderBy('created_at')
            ->orderBy('id');
    }

    private function providerOf(string $merchantId): ?string
    {
        $provider = Str::isUuid($merchantId)
            ? $this->table('merchant_gateway_accounts')->where('merchant_id', $merchantId)->value('provider')
            : null;

        return is_string($provider) ? $provider : null;
    }

    private function gatewayFor(string $provider): ConnectGateway
    {
        $gateway = $this->gateways->make($provider);
        $gateway->capabilities()->require('connect');

        if (! $gateway instanceof ConnectGateway) {
            throw UnsupportedCapability::of('connect');
        }

        return $gateway;
    }

    private function table(string $table): Builder
    {
        return $this->database->connection()->table($table);
    }
}
