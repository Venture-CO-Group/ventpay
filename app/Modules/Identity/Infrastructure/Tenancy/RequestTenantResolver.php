<?php

declare(strict_types=1);

namespace App\Modules\Identity\Infrastructure\Tenancy;

use App\Modules\Identity\Domain\Contracts\ServiceTokenVerifier;
use App\Modules\Identity\Domain\InvalidServiceToken;
use App\Modules\Identity\Domain\ServiceIdentity;
use App\Modules\Platform\Domain\Audit\AuditActor;
use App\Modules\Platform\Domain\Contracts\CurrentActor;
use App\Modules\Platform\Domain\Contracts\TenantResolver;
use App\Modules\Platform\Domain\Tenancy\Mode;
use Illuminate\Contracts\Container\Container;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Str;

/**
 * Two kinds of caller, one answer.
 *
 * A family application presents a service token, which names its tenant. A
 * person's browser carries a session, which recorded the tenant at sign-in.
 * Neither can name a tenant it was not issued for.
 */
final class RequestTenantResolver implements TenantResolver
{
    public const SESSION_KEY = 'ventpay.tenant_id';

    public function __construct(
        private readonly ServiceTokenVerifier $serviceTokens,
        private readonly Container $container,
        private readonly CurrentActor $actors,
    ) {}

    public function resolve(): ?string
    {
        /** @var Request $request */
        $request = $this->container->make('request');

        $bearer = $request->bearerToken();

        if (is_string($bearer) && $bearer !== '') {
            try {
                $identity = $this->serviceTokens->verify($bearer);
            } catch (InvalidServiceToken) {
                return null;
            }

            $request->attributes->set(TenantResolver::IDENTITY_ATTRIBUTE, $identity);

            // Bound here, where the caller is identified, rather than in the
            // permission middleware: the rate limiter sits between the two and
            // was keying every request of a tenant into one bucket, and audit
            // attribution should not depend on a route remembering its scope.
            $this->actors->bind(AuditActor::serviceClient($identity->clientId));

            return $identity->tenantId;
        }

        if (! $request->hasSession()) {
            return null;
        }

        $tenantId = $request->session()->get(self::SESSION_KEY);

        return is_string($tenantId) && Str::isUuid($tenantId) ? $tenantId : null;
    }

    public function mode(): Mode
    {
        /** @var Request $request */
        $request = $this->container->make('request');

        $identity = $request->attributes->get(TenantResolver::IDENTITY_ATTRIBUTE);

        if ($identity instanceof ServiceIdentity) {
            return Mode::fromLivemode($identity->livemode);
        }

        // A browser session: the deployment's world. The admin keeps its own
        // choice (AdminScope::sessionMode()); nothing else lets a session pick.
        return Mode::fromLivemode(Config::get('ventpay.live.payments') === true);
    }
}
