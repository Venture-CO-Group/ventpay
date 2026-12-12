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
use App\Modules\Platform\Domain\Audit\AuditActor;
use App\Modules\Platform\Domain\Contracts\AuditLog;
use App\Modules\Platform\Domain\Contracts\PublicLinkRoutes;
use App\Modules\Platform\Domain\Contracts\TenantContext;
use App\Modules\Platform\Domain\Contracts\TenantReturnOrigins;
use App\Modules\Platform\Domain\PublicLink\OpaqueToken;
use App\Modules\Platform\Domain\PublicLink\PublicLinkRoute;
use App\Modules\Platform\Domain\Tenancy\ReturnOrigin;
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
        private AuditLog $audit,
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

            $nonce = OpaqueToken::generate();

            // One transaction: the token spent, the nonce issued and the audit
            // row — all three or none (a failed audit leaves the link usable).
            $this->database->connection()->transaction(function () use ($session, $route, $nonce): void {
                // The one request that spends the token; a second, even a
                // concurrent one, finds it spent.
                $spent = $this->table('merchant_onboarding_sessions')
                    ->where('id', $session->id)
                    ->whereNull('consumed_at')
                    ->update(['consumed_at' => Carbon::now(), 'updated_at' => Carbon::now()]);

                if ($spent !== 1) {
                    throw HostedOnboardingGone::make();
                }

                $this->routes->register(
                    HostedOnboardingKinds::REFRESH,
                    $nonce,
                    (string) $session->id,
                    Carbon::now()->addMinutes((int) $this->config->get('ventpay.connect.hosted_onboarding_nonce_minutes', 60)),
                );

                // The page is the merchant's, through a bearer link: no caller
                // identity, no address — the session, the origin, the world.
                $this->audit->record(
                    action: 'merchant.onboarding_page_opened',
                    resourceType: 'merchant',
                    resourceId: (string) $session->merchant_id,
                    actor: AuditActor::system(),
                    changes: [
                        'session' => (string) $session->id,
                        'return_origin' => ReturnOrigin::ofUrl((string) $session->return_url)?->value(),
                        'world' => $route->mode->value,
                    ],
                );
            });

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

            // Refused before the budget is touched or the provider asked: the
            // merchant closed, the world not open, the return origin since
            // withdrawn, or no provider account to open a session on.
            $this->assertMerchantOpen((string) $session->merchant_id);

            if ($session->return_url === null || ! $this->returnOrigins->allows((string) $session->return_url)) {
                throw HostedOnboardingGone::make();
            }

            $account = $this->table('merchant_gateway_accounts')->where('merchant_id', $session->merchant_id)->value('account_reference');

            if (! is_string($account) || $account === '') {
                throw HostedOnboardingGone::make();
            }

            // The count is taken before the provider is asked: a failed call
            // spends one of the budget, never opens a way round it. Counter
            // and audit row together, or neither.
            $n = $this->database->connection()->transaction(function () use ($session): int {
                $count = $this->database->connection()->selectOne(
                    'update merchant_onboarding_sessions set refreshes = refreshes + 1, updated_at = ?
                     where id = ? and tenant_id = ? and livemode = ? and refreshes < ? returning refreshes',
                    [
                        Carbon::now(), $session->id, $this->tenants->id(), $this->tenants->mode()->isLive(),
                        (int) $this->config->get('ventpay.connect.hosted_onboarding_refresh_limit', 20),
                    ],
                );

                if ($count === null) {
                    throw HostedOnboardingGone::make();
                }

                // An issue ATTEMPT (the name is kept): written before the
                // provider is asked, so a row does not prove a secret was minted.
                $this->audit->record(
                    action: 'merchant.onboarding_secret_issued',
                    resourceType: 'merchant',
                    resourceId: (string) $session->merchant_id,
                    actor: AuditActor::system(),
                    changes: ['session' => (string) $session->id, 'mode' => 'hosted', 'refresh' => (int) $count->refreshes],
                );

                return (int) $count->refreshes;
            });

            $result = $this->gateway()->createAccountSession(new AccountSessionRequest(
                accountReference: $account,
                components: $this->components($session),
                // From the record: this session's n-th secret, so a retry of
                // the same refresh never mints a second one at the provider.
                idempotencyKey: 'merchant:'.$session->merchant_id.':hosted:'.$session->id.':'.$n,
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
        $status = $merchant === null ? null : MerchantStatus::tryFrom((string) $merchant->status);

        if ($merchant === null || $status === null) {
            throw HostedOnboardingGone::make();
        }

        if ($status->isFinal()) {
            throw MerchantClosed::of($status);
        }

        return (string) $merchant->display_name;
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
