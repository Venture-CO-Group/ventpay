<?php

declare(strict_types=1);

namespace App\Modules\Identity\Infrastructure\Tenancy;

use App\Modules\Identity\Domain\Contracts\ServiceTokenVerifier;
use App\Modules\Identity\Domain\InvalidServiceToken;
use App\Modules\Platform\Domain\Contracts\TenantResolver;
use Illuminate\Contracts\Container\Container;
use Illuminate\Http\Request;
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

    public const IDENTITY_ATTRIBUTE = 'ventpay.service_identity';

    public function __construct(
        private readonly ServiceTokenVerifier $serviceTokens,
        private readonly Container $container,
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

            $request->attributes->set(self::IDENTITY_ATTRIBUTE, $identity);

            return $identity->tenantId;
        }

        if (! $request->hasSession()) {
            return null;
        }

        $tenantId = $request->session()->get(self::SESSION_KEY);

        return is_string($tenantId) && Str::isUuid($tenantId) ? $tenantId : null;
    }
}
