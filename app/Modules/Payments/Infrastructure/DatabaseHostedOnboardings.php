<?php

declare(strict_types=1);

namespace App\Modules\Payments\Infrastructure;

use App\Modules\Payments\Domain\Contracts\ConnectGateway;
use App\Modules\Payments\Domain\Contracts\GatewayProviders;
use App\Modules\Payments\Domain\Contracts\HostedOnboardings;
use App\Modules\Payments\Domain\Gateway\AccountSessionRequest;
use App\Modules\Payments\Domain\Merchant\ConnectNotLive;
use App\Modules\Payments\Domain\Merchant\HostedOnboardingGone;
use App\Modules\Payments\Domain\Merchant\HostedOnboardingKinds;
use App\Modules\Payments\Domain\Merchant\HostedOnboardingPage;
use App\Modules\Payments\Domain\Merchant\MerchantClosed;
use App\Modules\Payments\Domain\Merchant\MerchantStatus;
use App\Modules\Payments\Domain\Merchant\OnboardingComponent;
use App\Modules\Payments\Domain\UnsupportedCapability;
use App\Modules\Platform\Domain\Contracts\PublicLinkRoutes;
use App\Modules\Platform\Domain\Contracts\TenantContext;
use App\Modules\Platform\Domain\Contracts\TenantReturnOrigins;
use App\Modules\Platform\Domain\PublicLink\OpaqueToken;
use App\Modules\Platform\Domain\PublicLink\PublicLinkRoute;
use Closure;
use Illuminate\Contracts\Config\Repository;
use Illuminate\Database\DatabaseManager;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Carbon;

/**
 * The hosted onboarding (Connect V5a; ADR 0012 4., 14. (c)). Every refusal
 * comes before anything is written: a link that cannot be opened is not
 * spent, and a refresh that cannot be answered asks the provider nothing.
 */
final readonly class DatabaseHostedOnboardings implements HostedOnboardings
{
    public function __construct(
        private DatabaseManager $database,
        private TenantContext $tenants,
        private PublicLinkRoutes $routes,
        private TenantReturnOrigins $returnOrigins,
        private GatewayProviders $providers,
        private GatewayFactory $gateways,
        private Repository $config,
    ) {}

    public function landing(string $token): ?HostedOnboardingPage
    {
        return $this->within(HostedOnboardingKinds::LANDING, $token, function (PublicLinkRoute $route): ?HostedOnboardingPage {
            $session = $this->session($route->resourceId);

            if ($session === null) {
                return null;
            }

            return $this->openable($session, $route);
        });
    }

    public function start(string $token): ?HostedOnboardingPage
    {
        return $this->within(HostedOnboardingKinds::LANDING, $token, function (PublicLinkRoute $route): ?HostedOnboardingPage {
            $session = $this->session($route->resourceId);

            if ($session === null) {
                return null;
            }

            $page = $this->openable($session, $route);
            $sources = $this->gateway()->embeddedComponentSources();

            // The one request that spends the token; a second, even a
            // concurrent one, finds it spent.
            $spent = $this->table('merchant_onboarding_sessions')
                ->where('id', $session->id)
                ->whereNull('consumed_at')
                ->update(['consumed_at' => Carbon::now(), 'updated_at' => Carbon::now()]);

            if ($spent !== 1) {
                throw HostedOnboardingGone::make();
            }

            $nonce = OpaqueToken::generate();
            $this->routes->register(
                HostedOnboardingKinds::REFRESH,
                $nonce,
                $session->id,
                Carbon::now()->addMinutes((int) $this->config->get('ventpay.connect.hosted_onboarding_nonce_minutes', 60)),
            );

            return new HostedOnboardingPage(
                merchantName: $page->merchantName,
                returnUrl: $page->returnUrl,
                locale: $page->locale,
                livemode: $page->livemode,
                components: $page->components,
                nonce: $nonce->value,
                sources: $sources,
            );
        });
    }

    public function refresh(string $nonce): ?string
    {
        return $this->within(HostedOnboardingKinds::REFRESH, $nonce, function (PublicLinkRoute $route): ?string {
            $session = $this->session($route->resourceId);

            if ($session === null || $session->consumed_at === null) {
                return null;
            }

            $this->assertMerchantOpen((string) $session->merchant_id);

            // The count is taken before the provider is asked: a failed call
            // spends one of the budget, never opens a way round it.
            $count = $this->database->connection()->selectOne(
                'update merchant_onboarding_sessions set refreshes = refreshes + 1, updated_at = ?
                 where id = ? and refreshes < ? returning refreshes',
                [Carbon::now(), $session->id, (int) $this->config->get('ventpay.connect.hosted_onboarding_refresh_limit', 20)],
            );

            if ($count === null) {
                throw HostedOnboardingGone::make();
            }

            $result = $this->gateway()->createAccountSession(new AccountSessionRequest(
                accountReference: (string) $this->table('merchant_gateway_accounts')->where('merchant_id', $session->merchant_id)->value('account_reference'),
                components: $this->components($session),
                // From the record: this session's n-th secret, so a retry of
                // the same refresh never mints a second one at the provider.
                idempotencyKey: 'merchant:'.$session->merchant_id.':hosted:'.$session->id.':'.(int) $count->refreshes,
            ));

            return ClientBootstrap::encode($result, $session->locale === null ? null : (string) $session->locale);
        });
    }

    /**
     * Resolves the token across tenants, then works inside its tenant and
     * world. An expired route is gone; an unknown one is null.
     *
     * @template T
     *
     * @param  Closure(PublicLinkRoute): T  $work
     * @return T|null
     */
    private function within(string $kind, string $token, Closure $work): mixed
    {
        $route = $this->routes->resolve($kind, $token);

        if ($route === null) {
            return null;
        }

        if ($route->expiresAt <= Carbon::now()->toDateTimeImmutable()) {
            throw HostedOnboardingGone::make();
        }

        return $this->tenants->runFor($route->tenantId, fn () => $work($route), $route->mode);
    }

    private function openable(object $session, PublicLinkRoute $route): HostedOnboardingPage
    {
        if ((string) $session->mode !== 'hosted' || $session->consumed_at !== null
            || ! $this->returnOrigins->allows((string) $session->return_url)) {
            throw HostedOnboardingGone::make();
        }

        $name = $this->assertMerchantOpen((string) $session->merchant_id);

        return new HostedOnboardingPage(
            merchantName: $name,
            returnUrl: (string) $session->return_url,
            locale: $session->locale === null ? null : (string) $session->locale,
            livemode: $route->mode->isLive(),
            components: $this->components($session),
        );
    }

    /** The merchant's public name, once it is known to be open to onboarding. */
    private function assertMerchantOpen(string $merchantId): string
    {
        if ($this->tenants->mode()->isLive() && $this->config->get('ventpay.live.connect') !== true) {
            throw ConnectNotLive::of('onboarding');
        }

        $merchant = $this->table('merchants')->where('id', $merchantId)->first(['status', 'display_name']);
        $status = MerchantStatus::from((string) $merchant?->status);

        if ($status->isFinal()) {
            throw MerchantClosed::of($status);
        }

        return (string) $merchant?->display_name;
    }

    /** @return list<OnboardingComponent> */
    private function components(object $session): array
    {
        /** @var list<string> $codes */
        $codes = json_decode((string) $session->components, true, 2, JSON_THROW_ON_ERROR);

        return array_map(fn (string $c): OnboardingComponent => OnboardingComponent::from($c), $codes);
    }

    private function session(string $id): ?object
    {
        return $this->table('merchant_onboarding_sessions')->where('id', $id)->first();
    }

    private function gateway(): ConnectGateway
    {
        $gateway = $this->gateways->make($this->providers->configured());
        $gateway->capabilities()->require('connect');

        if (! $gateway instanceof ConnectGateway) {
            throw UnsupportedCapability::of('connect');
        }

        return $gateway;
    }

    private function table(string $table): Builder
    {
        return $this->database->connection()->table($table)
            ->where('tenant_id', $this->tenants->id())
            ->where('livemode', $this->tenants->mode()->isLive());
    }
}
