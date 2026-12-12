<?php

declare(strict_types=1);

namespace App\Modules\Payments\Infrastructure;

use App\Modules\Payments\Domain\Contracts\ConnectGateway;
use App\Modules\Payments\Domain\Contracts\MerchantPaymentMethods;
use App\Modules\Payments\Domain\Merchant\ConnectNotLive;
use App\Modules\Payments\Domain\MerchantPayment\CardBrand;
use App\Modules\Payments\Domain\MerchantPayment\MerchantPaymentMethodView;
use App\Modules\Payments\Domain\UnsupportedCapability;
use App\Modules\Platform\Domain\Contracts\AuditLog;
use App\Modules\Platform\Domain\Contracts\CurrentActor;
use App\Modules\Platform\Domain\Contracts\TenantContext;
use DateTimeImmutable;
use Illuminate\Contracts\Config\Repository;
use Illuminate\Database\DatabaseManager;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Throwable;

/**
 * A guest's cards saved at a merchant (Connect V4b, ADR 0012 12.3).
 *
 * Detaching is the guest's way out of the mandate: it is revoked HERE first,
 * in one transaction with the card — from then on nothing of ventPay's
 * charges it, whatever the provider says — and the card is detached at the
 * provider after, with its own key. A provider that does not answer leaves a
 * card nobody can charge through ventPay; the failure is logged for a
 * person, not swallowed and not undone.
 */
final readonly class GatewayMerchantPaymentMethods implements MerchantPaymentMethods
{
    public function __construct(
        private DatabaseManager $database,
        private GatewayFactory $gateways,
        private TenantContext $tenants,
        private AuditLog $audit,
        private CurrentActor $actors,
        private Repository $config,
    ) {}

    public function forCustomer(string $merchantId, string $customerId): array
    {
        if (! Str::isUuid($merchantId) || ! Str::isUuid($customerId)) {
            return [];
        }

        // One query: the card and its mandate together (no N+1).
        $rows = $this->table('merchant_payment_methods as m')
            ->join('merchant_mandates as d', 'd.id', '=', 'm.mandate_id')
            ->where('m.merchant_id', $merchantId)
            ->where('m.customer_id', $customerId)
            ->whereNull('m.detached_at')
            ->whereNull('d.revoked_at')
            ->orderBy('m.created_at')
            ->orderBy('m.id')
            ->get(['m.id', 'm.scope', 'm.brand', 'm.last4', 'm.exp_month', 'm.exp_year', 'd.accepted_at']);

        return array_values(array_map(fn (object $row): MerchantPaymentMethodView => new MerchantPaymentMethodView(
            id: (string) $row->id,
            scope: (string) $row->scope,
            brand: CardBrand::from((string) $row->brand),
            last4: (string) $row->last4,
            expMonth: (int) $row->exp_month,
            expYear: (int) $row->exp_year,
            mandateRecordedAt: new DateTimeImmutable((string) $row->accepted_at),
        ), $rows->all()));
    }

    public function detach(string $merchantId, string $customerId, string $paymentMethodId): bool
    {
        if (! Str::isUuid($merchantId) || ! Str::isUuid($customerId) || ! Str::isUuid($paymentMethodId)) {
            return false;
        }

        if ($this->tenants->mode()->isLive() && $this->config->get('ventpay.live.connect') !== true) {
            throw ConnectNotLive::of('saved-card detach');
        }

        $card = $this->database->connection()->transaction(function () use ($merchantId, $customerId, $paymentMethodId): ?object {
            $card = $this->table('merchant_payment_methods')
                ->where('id', $paymentMethodId)
                ->where('merchant_id', $merchantId)
                ->where('customer_id', $customerId)
                ->whereNull('detached_at')
                ->lockForUpdate()
                ->first();

            if ($card === null) {
                return null;
            }

            $now = Carbon::now();
            $this->table('merchant_payment_methods')->where('id', $card->id)->update(['detached_at' => $now, 'updated_at' => $now]);
            $this->table('merchant_mandates')->where('id', $card->mandate_id)->whereNull('revoked_at')
                ->update(['revoked_at' => $now, 'updated_at' => $now]);

            $this->audit->record(
                action: 'merchant_payment_method.detached',
                resourceType: 'merchant_payment_method',
                resourceId: (string) $card->id,
                actor: $this->actors->actor(),
                changes: ['merchant_id' => $merchantId, 'mandate_revoked' => true],
            );

            return $card;
        });

        if ($card === null) {
            return false;
        }

        $link = $this->table('merchant_gateway_accounts')->where('merchant_id', $merchantId)->first(['provider', 'account_reference']);

        if ($link === null) {
            Log::critical('A saved card was detached here, but its merchant has no provider account to detach it from.', ['merchant_payment_method_id' => $paymentMethodId]);

            return true;
        }

        try {
            $this->gatewayFor((string) $link->provider)->detachMerchantPaymentMethod(
                (string) $link->account_reference,
                (string) $card->provider_reference,
                "merchant-payment-method:{$paymentMethodId}:detach",
            );
        } catch (Throwable $e) {
            // Revoked here already: ventPay cannot charge it. The provider
            // copy needs a person (or a retry of the same DELETE is a 404 —
            // the card is no longer ours to show).
            Log::error('A saved card was revoked here but not detached at the provider.', [
                'merchant_payment_method_id' => $paymentMethodId,
                'exception' => $e::class,
            ]);
        }

        return true;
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
