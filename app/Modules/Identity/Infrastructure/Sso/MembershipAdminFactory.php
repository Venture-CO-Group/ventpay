<?php

declare(strict_types=1);

namespace App\Modules\Identity\Infrastructure\Sso;

use App\Modules\Identity\Domain\Contracts\MembershipAdmin;
use Illuminate\Contracts\Config\Repository as Config;
use Illuminate\Contracts\Container\Container;
use Illuminate\Support\Facades\Log;

/**
 * Which membership driver this deployment has: the ventSSO one when the
 * issuer, the organization and the M2M client are all set, the null one
 * otherwise. Nothing is switched by a flag — an unset key IS the switch, and
 * the null driver is what the whole suite runs on.
 *
 * The organization id must be digits only: it is built into a URL path. An Admin API address override
 * must be on the issuer's origin: the bearer token and the client secret go there.
 */
final class MembershipAdminFactory
{
    public function __construct(private readonly Container $container, private readonly Config $config) {}

    public function make(): MembershipAdmin
    {
        return $this->configured()
            ? $this->container->make(VentSsoMembershipAdmin::class)
            : $this->container->make(NullMembershipAdmin::class);
    }

    private function configured(): bool
    {
        foreach (['ventpay.family.ventsso_issuer', 'ventpay.identity.membership.client_id', 'ventpay.identity.membership.client_secret'] as $key) {
            $value = $this->config->get($key);

            if (! is_string($value) || trim($value) === '') {
                return false;
            }
        }

        $override = $this->config->get('ventpay.identity.membership.api_url');

        if (is_string($override) && trim($override) !== '' && ! VentSsoServiceTokens::sameOrigin(trim($override), trim((string) $this->config->get('ventpay.family.ventsso_issuer')))) {
            Log::warning('VENTSSO_ADMIN_API_URL is not on the VENTSSO_ISSUER origin; the operator team runs on the null driver.');

            return false;
        }

        $organization = $this->config->get('ventpay.identity.membership.organization_id');

        return is_string($organization) && preg_match('/^[1-9][0-9]{0,17}$/', $organization) === 1;
    }
}
