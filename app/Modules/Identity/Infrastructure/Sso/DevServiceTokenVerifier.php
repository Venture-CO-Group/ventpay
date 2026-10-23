<?php

declare(strict_types=1);

namespace App\Modules\Identity\Infrastructure\Sso;

use App\Modules\Identity\Domain\Contracts\ServiceTokenVerifier;
use App\Modules\Identity\Domain\InvalidServiceToken;
use App\Modules\Identity\Domain\ServiceIdentity;
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Str;

/**
 * The service-token seam until ventSSO is wired in.
 *
 * With an issuer configured the binding is `VentSsoServiceTokenVerifier`
 * (Vemoa M3.4, 2026-10-23), which checks ventSSO's signature. This one
 * verifies no signature, so it refuses to run whenever an issuer is
 * configured or the environment is not local/testing — a development
 * stand-in must never be mistaken for the real one.
 */
final class DevServiceTokenVerifier implements ServiceTokenVerifier
{
    private const PREFIX = 'dev.';

    public function __construct(
        private readonly Application $app,
        private readonly ServiceClientLookup $clients,
    ) {}

    public function verify(string $token): ServiceIdentity
    {
        $this->refuseOutsideDevelopment();

        $claims = $this->decode($token);

        $audience = (string) Config::get('ventpay.identity.audience');

        if (($claims['aud'] ?? null) !== $audience) {
            throw InvalidServiceToken::because('audience is not '.$audience);
        }

        $clientId = $claims['azp'] ?? null;

        if (! is_string($clientId) || $clientId === '') {
            throw InvalidServiceToken::because('no client');
        }

        $tenantId = $claims['tenant_id'] ?? null;

        if (! is_string($tenantId) || ! Str::isUuid($tenantId)) {
            throw InvalidServiceToken::because('no usable tenant');
        }

        return $this->clients->identityFor($tenantId, $clientId, $this->requestedScopes($claims['scope'] ?? ''));
    }

    /**
     * The development token's reading: no scope asked for means the client's
     * whole set (null), as it always has.
     *
     * @return list<string>|null
     */
    private function requestedScopes(mixed $requested): ?array
    {
        if (! is_string($requested) || trim($requested) === '') {
            return null;
        }

        return preg_split('/\s+/', trim($requested)) ?: [];
    }

    /**
     * @return array<string, mixed>
     */
    private function decode(string $token): array
    {
        if (! str_starts_with($token, self::PREFIX)) {
            throw InvalidServiceToken::because('unrecognised format');
        }

        $payload = base64_decode(substr($token, strlen(self::PREFIX)), true);

        if ($payload === false) {
            throw InvalidServiceToken::because('payload is not base64');
        }

        $claims = json_decode($payload, true);

        if (! is_array($claims)) {
            throw InvalidServiceToken::because('payload is not a JSON object');
        }

        /** @var array<string, mixed> $claims */
        return $claims;
    }

    /**
     * Allow-by-default was the mistake here: refusing only in production and
     * only with an issuer set meant APP_ENV=prod, APP_ENV=staging or an env
     * file that never copied VENTSSO_ISSUER all left a signature-free
     * verifier running — one that takes the tenant from an unsigned claim.
     * It now takes a known-safe environment *and* a deliberate switch.
     */
    private function refuseOutsideDevelopment(): void
    {
        $issuer = Config::get('ventpay.family.ventsso_issuer');

        $allowed = $this->app->environment(['local', 'testing'])
            && Config::get('ventpay.identity.dev_tokens') === true
            && (! is_string($issuer) || $issuer === '');

        if (! $allowed) {
            throw InvalidServiceToken::because(
                'the development verifier needs a local or testing environment and '
                .'VENTPAY_DEV_TOKENS=true, and no configured issuer — TODO ventSSO'
            );
        }
    }
}
