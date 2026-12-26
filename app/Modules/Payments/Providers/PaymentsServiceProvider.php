<?php

declare(strict_types=1);

namespace App\Modules\Payments\Providers;

use App\Modules\Payments\Domain\Contracts\ActionLinks;
use App\Modules\Payments\Domain\Contracts\CardUpdateLinks;
use App\Modules\Payments\Domain\Contracts\ChargingPolicy;
use App\Modules\Payments\Domain\Contracts\Checkouts;
use App\Modules\Payments\Domain\Contracts\DisputeLosses;
use App\Modules\Payments\Domain\Contracts\ExpectedPayouts;
use App\Modules\Payments\Domain\Contracts\GatewayAccountBrowse;
use App\Modules\Payments\Domain\Contracts\GatewayAccountRegistration;
use App\Modules\Payments\Domain\Contracts\GatewayAccountSwitch;
use App\Modules\Payments\Domain\Contracts\GatewayConnectionTest;
use App\Modules\Payments\Domain\Contracts\GatewayCredentials;
use App\Modules\Payments\Domain\Contracts\GatewayObjectOwners;
use App\Modules\Payments\Domain\Contracts\GatewayProviders;
use App\Modules\Payments\Domain\Contracts\GatewayStopHistory;
use App\Modules\Payments\Domain\Contracts\HostedOnboardings;
use App\Modules\Payments\Domain\Contracts\MerchantCharges;
use App\Modules\Payments\Domain\Contracts\MerchantCheckouts;
use App\Modules\Payments\Domain\Contracts\MerchantDisputes;
use App\Modules\Payments\Domain\Contracts\MerchantOffPlatformCharges;
use App\Modules\Payments\Domain\Contracts\MerchantPaymentLinks;
use App\Modules\Payments\Domain\Contracts\MerchantPaymentMethods;
use App\Modules\Payments\Domain\Contracts\MerchantPayments;
use App\Modules\Payments\Domain\Contracts\MerchantPlatformCards;
use App\Modules\Payments\Domain\Contracts\MerchantRefunds;
use App\Modules\Payments\Domain\Contracts\Merchants;
use App\Modules\Payments\Domain\Contracts\NotificationFeeds;
use App\Modules\Payments\Domain\Contracts\PaymentBrowse;
use App\Modules\Payments\Domain\Contracts\PaymentDetails;
use App\Modules\Payments\Domain\Contracts\PaymentGateway;
use App\Modules\Payments\Domain\Contracts\PaymentMethodDirectory;
use App\Modules\Payments\Domain\Contracts\Payments;
use App\Modules\Payments\Domain\Contracts\Payouts as PayoutsContract;
use App\Modules\Payments\Domain\Contracts\SearchPayments;
use App\Modules\Payments\Domain\Contracts\SettledMovements;
use App\Modules\Payments\Infrastructure\ConfiguredChargingPolicy;
use App\Modules\Payments\Infrastructure\DatabaseActionLinks;
use App\Modules\Payments\Infrastructure\DatabaseCardUpdateLinks;
use App\Modules\Payments\Infrastructure\DatabaseCheckouts;
use App\Modules\Payments\Infrastructure\DatabaseDisputeLosses;
use App\Modules\Payments\Infrastructure\DatabaseGatewayAccountBrowse;
use App\Modules\Payments\Infrastructure\DatabaseGatewayAccountSwitch;
use App\Modules\Payments\Infrastructure\DatabaseGatewayConnectionTest;
use App\Modules\Payments\Infrastructure\DatabaseGatewayCredentials;
use App\Modules\Payments\Infrastructure\DatabaseGatewayObjectOwners;
use App\Modules\Payments\Infrastructure\DatabaseGatewayProviders;
use App\Modules\Payments\Infrastructure\DatabaseGatewayStopHistory;
use App\Modules\Payments\Infrastructure\DatabaseHostedOnboardings;
use App\Modules\Payments\Infrastructure\DatabaseMerchantPayments;
use App\Modules\Payments\Infrastructure\DatabaseMerchants;
use App\Modules\Payments\Infrastructure\DatabasePaymentBrowse;
use App\Modules\Payments\Infrastructure\DatabasePaymentDetails;
use App\Modules\Payments\Infrastructure\DatabasePaymentMethodDirectory;
use App\Modules\Payments\Infrastructure\DatabasePayments;
use App\Modules\Payments\Infrastructure\DatabaseSearchPayments;
use App\Modules\Payments\Infrastructure\DatabaseSettledMovements;
use App\Modules\Payments\Infrastructure\FactoryGatewayAccountRegistration;
use App\Modules\Payments\Infrastructure\FactoryNotificationFeeds;
use App\Modules\Payments\Infrastructure\FactoryWebhookGateways;
use App\Modules\Payments\Infrastructure\GatewayExpectedPayouts;
use App\Modules\Payments\Infrastructure\GatewayFactory;
use App\Modules\Payments\Infrastructure\GatewayMerchantCharges;
use App\Modules\Payments\Infrastructure\GatewayMerchantCheckouts;
use App\Modules\Payments\Infrastructure\GatewayMerchantDisputes;
use App\Modules\Payments\Infrastructure\GatewayMerchantOffPlatformCharges;
use App\Modules\Payments\Infrastructure\GatewayMerchantPaymentLinks;
use App\Modules\Payments\Infrastructure\GatewayMerchantPaymentMethods;
use App\Modules\Payments\Infrastructure\GatewayMerchantPlatformCards;
use App\Modules\Payments\Infrastructure\GatewayMerchantRefunds;
use App\Modules\Payments\Infrastructure\NullGateway;
use App\Modules\Payments\Infrastructure\NullPayouts;
use App\Modules\Payments\Infrastructure\TestModeCapable;
use App\Modules\Platform\Domain\Contracts\TenantContext;
use App\Modules\Platform\Domain\Outbox\OutboxEvent;
use App\Modules\Platform\Domain\Secrets\SealedColumn;
use App\Modules\Platform\Domain\Secrets\SealedColumns;
use App\Modules\Platform\Domain\Secrets\SecretBinding;
use App\Modules\Platform\Domain\Tenancy\Mode;
use App\Modules\Webhooks\Domain\Contracts\WebhookGateways;
use App\Providers\ModuleServiceProvider;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\RateLimiter;
use RuntimeException;

/**
 * Payments module — Gateway abstraction, payment intents, refunds, disputes and mandates.
 */
final class PaymentsServiceProvider extends ModuleServiceProvider
{
    public function register(): void
    {
        parent::register();

        // Through the factory, never directly: which adapter answers is a
        // configuration question with a human gate in front of it, and a
        // direct binding would route around that gate.
        $this->app->scoped(
            PaymentGateway::class,
            fn ($app): PaymentGateway => $app->make(GatewayFactory::class)->make()
        );

        // Which gateway answers, per tenant and world (owner decision,
        // 2026-11-01) — the one reader of the driver setting.
        $this->app->scoped(GatewayProviders::class, DatabaseGatewayProviders::class);

        $this->app->scoped(Payments::class, DatabasePayments::class);
        $this->app->bind(ChargingPolicy::class, ConfiguredChargingPolicy::class);
        $this->app->bind(ActionLinks::class, DatabaseActionLinks::class);
        $this->app->bind(GatewayAccountRegistration::class, FactoryGatewayAccountRegistration::class);

        // The v2 skeleton's seam. Only the Null implementation exists, and it
        // refuses — there is no live one to choose between, and the day there
        // is, this is where the switch reads.
        $this->app->scoped(PayoutsContract::class, NullPayouts::class);
        $this->app->scoped(SettledMovements::class, DatabaseSettledMovements::class);
        $this->app->scoped(GatewayObjectOwners::class, DatabaseGatewayObjectOwners::class);
        $this->app->scoped(PaymentMethodDirectory::class, DatabasePaymentMethodDirectory::class);
        $this->app->scoped(Checkouts::class, DatabaseCheckouts::class);
        // M7.6 (ADR 0007): the hosted card update link, on the checkout above.
        $this->app->scoped(CardUpdateLinks::class, DatabaseCardUpdateLinks::class);
        $this->app->scoped(PaymentBrowse::class, DatabasePaymentBrowse::class);
        $this->app->scoped(PaymentDetails::class, DatabasePaymentDetails::class);
        // M7.12: the expected payout day, read from the gateway's own schedule.
        $this->app->scoped(ExpectedPayouts::class, GatewayExpectedPayouts::class);
        $this->app->scoped(SearchPayments::class, DatabaseSearchPayments::class);
        $this->app->scoped(GatewayAccountBrowse::class, DatabaseGatewayAccountBrowse::class);
        $this->app->scoped(GatewayAccountSwitch::class, DatabaseGatewayAccountSwitch::class);
        $this->app->scoped(GatewayConnectionTest::class, DatabaseGatewayConnectionTest::class);
        $this->app->scoped(GatewayCredentials::class, DatabaseGatewayCredentials::class);
        $this->app->scoped(GatewayStopHistory::class, DatabaseGatewayStopHistory::class);
        $this->app->scoped(DisputeLosses::class, DatabaseDisputeLosses::class);
        // Connect V2a (ADR 0012): merchants, on the deployment's gateway.
        $this->app->scoped(Merchants::class, DatabaseMerchants::class);
        $this->app->scoped(MerchantPayments::class, DatabaseMerchantPayments::class);
        $this->app->scoped(MerchantCheckouts::class, GatewayMerchantCheckouts::class);
        // Connect V4b: off-session charges, refunds, saved cards.
        $this->app->scoped(MerchantCharges::class, GatewayMerchantCharges::class);
        $this->app->scoped(MerchantRefunds::class, GatewayMerchantRefunds::class);
        $this->app->scoped(MerchantDisputes::class, GatewayMerchantDisputes::class);
        $this->app->scoped(MerchantPaymentLinks::class, GatewayMerchantPaymentLinks::class);
        $this->app->scoped(HostedOnboardings::class, DatabaseHostedOnboardings::class);
        $this->app->scoped(MerchantPaymentMethods::class, GatewayMerchantPaymentMethods::class);
        // Connect V6b (#169 (b)): a guest's platform card on a merchant's account, and the
        // charges made on it outside ventPay.
        $this->app->scoped(MerchantPlatformCards::class, GatewayMerchantPlatformCards::class);
        $this->app->scoped(MerchantOffPlatformCharges::class, GatewayMerchantOffPlatformCharges::class);
        // The Null driver remembers the merchant checkouts it opened (V4a):
        // one instance per request or job, like a provider session.
        $this->app->scoped(NullGateway::class);

        // Webhooks asks by name; the factory answers, live switch and all.
        $this->app->scoped(WebhookGateways::class, FactoryWebhookGateways::class);
        $this->app->scoped(NotificationFeeds::class, FactoryNotificationFeeds::class);
    }

    public function boot(): void
    {
        parent::boot();

        // M7.8b (ADR 0014 9.): the rewrap and the key-status walk see this column.
        $this->app->make(SealedColumns::class)->register(new SealedColumn(
            table: 'gateway_account_secrets',
            column: 'sealed',
            binding: fn (object $row): SecretBinding => new SecretBinding(
                (string) $row->tenant_id,
                Mode::fromLivemode((bool) $row->livemode),
                SecretBinding::GATEWAY,
                (string) $row->account_id,
                (string) $row->slot,
            ),
            columns: ['livemode', 'account_id', 'slot'],
            kidColumn: 'kid',
        ));

        RateLimiter::for('ventpay-pay-link', function (Request $request): array {
            // A key of its own, derived for this purpose from the app key.
            $secret = hash_hmac('sha256', 'pay-link-throttle', (string) Config::get('app.key'));
            $perMinute = (int) Config::get('ventpay.connect.payment_link_rate_limit_per_minute', 30);
            $token = $request->route('token');

            return array_values(array_filter([
                is_string($token) ? Limit::perMinute($perMinute)->by('pay-link:'.hash_hmac('sha256', $token, $secret)) : null,
                Limit::perMinute($perMinute * 2)->by('pay-link-address:'.hash_hmac('sha256', (string) $request->ip(), $secret)),
            ]));
        });

        // V5a: the hosted onboarding page and its refresh — per token or nonce
        // and per address, both keyed by an HMAC, never the raw values.
        RateLimiter::for('ventpay-hosted-onboarding', function (Request $request): array {
            $secret = hash_hmac('sha256', 'hosted-onboarding-throttle', (string) Config::get('app.key'));
            $perMinute = (int) Config::get('ventpay.connect.hosted_onboarding_rate_limit_per_minute', 30);
            $credential = $request->route('token') ?? $request->input('nonce');

            return array_values(array_filter([
                is_string($credential) ? Limit::perMinute($perMinute)->by('onboarding:'.hash_hmac('sha256', $credential, $secret)) : null,
                Limit::perMinute($perMinute * 2)->by('onboarding-address:'.hash_hmac('sha256', (string) $request->ip(), $secret)),
            ]));
        });

        // M7.6 (ADR 0007): the hosted card update page — per token and per
        // address, both keyed by an HMAC, never the raw values (12th prohibition).
        RateLimiter::for('ventpay-card-update', function (Request $request): array {
            $secret = hash_hmac('sha256', 'card-update-throttle', (string) Config::get('app.key'));
            $perMinute = (int) Config::get('ventpay.payments.card_update.rate_limit_per_minute', 30);
            $token = $request->route('token');

            return array_values(array_filter([
                is_string($token) ? Limit::perMinute($perMinute)->by('card-update:'.hash_hmac('sha256', $token, $secret)) : null,
                Limit::perMinute($perMinute * 2)->by('card-update-address:'.hash_hmac('sha256', (string) $request->ip(), $secret)),
            ]));
        });

        $this->useCardUpdateLinks();

        // Test mode never boots with live provider credentials
        // (deploy-test-mode, rule 1): the deploy preflight fails instead.
        // A bare container (the provider's own unit test) has no configuration
        // to check; a booted application always has.
        if (! $this->app->bound('config')) {
            return;
        }

        $live = (bool) $this->app['config']->get('ventpay.live.payments');

        foreach (GatewayFactory::ADAPTERS as $adapter) {
            if (is_a($adapter, TestModeCapable::class, true)) {
                $adapter::assertBootable($live);
            }
        }

        // Connect rides on the platform's live key, which only PAYMENTS_LIVE
        // allows (ADR 0012 10.): on without it is a contradiction, not a
        // state to run in. Connect switched OFF is never a boot failure —
        // the live world refuses merchant operations at run time instead.
        if ($this->app['config']->get('ventpay.live.connect') === true && ! $live) {
            throw new RuntimeException(self::CONNECT_WITHOUT_PAYMENTS);
        }
    }

    /**
     * M7.6: a checkout a card update link opened has completed — the
     * read-back done, the card and mandate stored. The link decides whether
     * it is the one bound to it. Synchronous, like the subscription's
     * activation (Billing): a database-only step, idempotent, and a throw
     * leaves the event for the relay to retry.
     */
    private function useCardUpdateLinks(): void
    {
        Event::listen(function (OutboxEvent $event): void {
            if ($event->name !== 'checkout.completed' || ! is_string($event->tenantId)) {
                return;
            }

            $checkoutId = $event->payload['checkout_id'] ?? null;
            $clientReference = $event->payload['client_reference'] ?? null;

            if (! is_string($checkoutId) || ! is_string($clientReference) || ! str_starts_with($clientReference, CardUpdateLinks::CLIENT_REFERENCE_PREFIX)) {
                return;
            }

            $this->app->make(TenantContext::class)->runFor(
                $event->tenantId,
                fn () => $this->app->make(CardUpdateLinks::class)->complete($checkoutId, $clientReference),
                $event->mode ?? $this->app->make(TenantContext::class)->mode(),
            );
        });
    }

    public const CONNECT_WITHOUT_PAYMENTS = 'CONNECT_LIVE is on while PAYMENTS_LIVE is off: Connect uses the platform\'s live key, which only PAYMENTS_LIVE allows. Turn CONNECT_LIVE off, or both on (HUMAN-QUEUE #151).';
}
