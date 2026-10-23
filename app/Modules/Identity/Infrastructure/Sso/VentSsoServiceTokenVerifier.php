<?php

declare(strict_types=1);

namespace App\Modules\Identity\Infrastructure\Sso;

use App\Modules\Identity\Domain\Contracts\ServiceTokenVerifier;
use App\Modules\Identity\Domain\InvalidServiceToken;
use App\Modules\Identity\Domain\InvalidSsoToken;
use App\Modules\Identity\Domain\ServiceIdentity;
use App\Modules\Identity\Domain\SsoUnavailable;
use Illuminate\Contracts\Config\Repository as Config;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

/**
 * A family application's /v1 call, authenticated by ventSSO (Vemoa M3.4,
 * 2026-10-23; replaces the development stand-in wherever an issuer is
 * configured).
 *
 * WHAT IS BELIEVED. A ventSSO `client_credentials` access token whose RS256
 * signature verifies against ventSSO's published JWK set (cached, one
 * refetch for an unknown key — a rotation), whose `iss` is the configured
 * issuer, whose `aud` is one of this deployment's resource addresses, which
 * is inside its `nbf`/`exp` window give or take a small leeway, and which
 * carries:
 *
 * - `sub`: the ventSSO client id — and `client_id`, if present, the same;
 * - `tenant_id`: the ventPay tenant this client acts for (a per-client claim
 *   set in ventSSO);
 * - `scopes` (ventSSO) or `scope` (RFC 9068): what it asks for, in ventSSO's
 *   `ventpay:<scope>` form.
 *
 * A token with `act` is an agent acting for a person (RFC 8693), not a
 * machine acting for itself, and is refused. A user's token is refused by the
 * lookup: its subject is a person, never a registered service client.
 *
 * WHAT DECIDES. The token says who; the `service_clients` row says what. A
 * client that is unknown, revoked or not attested is refused on every
 * request, and the row's scopes are the ceiling — a token asking for more
 * gets the intersection, and a token asking for nothing gets nothing.
 *
 * FAILS CLOSED. ventSSO unreachable means no key, which means no request:
 * 401, never a pass.
 */
final readonly class VentSsoServiceTokenVerifier implements ServiceTokenVerifier
{
    private const MAX_LIFETIME_SECONDS = 3600;

    public function __construct(
        private VentSsoOidc $sso,
        private ServiceClientLookup $clients,
        private Config $config,
    ) {}

    public function verify(string $token): ServiceIdentity
    {
        if (substr_count($token, '.') !== 2) {
            throw InvalidServiceToken::because('unrecognised format');
        }

        try {
            $claims = $this->sso->resourceTokenClaims(
                $token,
                array_values(array_filter((array) $this->config->get('ventpay.identity.service_tokens.audiences', []), 'is_string')),
                (int) $this->config->get('ventpay.identity.service_tokens.leeway_seconds', 30),
            );
        } catch (InvalidSsoToken $e) {
            throw InvalidServiceToken::because($e->getMessage());
        } catch (SsoUnavailable $e) {
            // Ours to fix, not the caller's: said in the log, once per
            // request, with the reason and never the token.
            Log::warning('A service token could not be verified: ventSSO is unavailable.', [
                'reason' => $e->getMessage(),
            ]);

            throw InvalidServiceToken::because('the issuer is unavailable');
        }

        // A machine token lives 15 minutes at ventSSO. One that claims a
        // lifetime over an hour is a misconfigured client, and a stolen
        // copy of it is worth that much more — refused.
        $issuedAt = $claims['iat'] ?? null;
        $expiresAt = $claims['exp'] ?? null;

        if (! is_numeric($issuedAt) || ! is_numeric($expiresAt) || (float) $expiresAt - (float) $issuedAt > self::MAX_LIFETIME_SECONDS) {
            throw InvalidServiceToken::because('no usable lifetime');
        }

        if (array_key_exists('act', $claims)) {
            throw InvalidServiceToken::because('a delegated token is not a service token');
        }

        $clientId = (string) $claims['sub'];

        if (strlen($clientId) > 191) {
            throw InvalidServiceToken::because('no usable client');
        }

        if (array_key_exists('client_id', $claims) && $claims['client_id'] !== $clientId) {
            throw InvalidServiceToken::because('the client id and the subject disagree');
        }

        $tenantId = $claims['tenant_id'] ?? null;

        if (! is_string($tenantId) || ! Str::isUuid($tenantId)) {
            throw InvalidServiceToken::because('no usable tenant');
        }

        return $this->clients->identityFor(strtolower($tenantId), $clientId, $this->requestedScopes($claims));
    }

    /**
     * What the token asks for, in ventPay's own scope names: `ventpay:x`
     * becomes `x`; anything else — another API's permission, ventSSO's own
     * (`openid`), a bare name ventSSO would never issue — is dropped.
     *
     * Never null: a production token that asks for nothing gets nothing.
     *
     * @param  array<string, mixed>  $claims
     * @return list<string>
     */
    private function requestedScopes(array $claims): array
    {
        $raw = $claims['scopes'] ?? null;

        if (! is_array($raw)) {
            $raw = is_string($claims['scope'] ?? null) ? (preg_split('/\s+/', trim($claims['scope'])) ?: []) : [];
        }

        $namespace = (string) $this->config->get('ventpay.identity.service_tokens.scope_namespace', 'ventpay').':';
        $scopes = [];

        foreach ($raw as $scope) {
            if (! is_string($scope) || $scope === '') {
                continue;
            }

            if (str_starts_with($scope, $namespace) && strlen($scope) > strlen($namespace)) {
                $scopes[] = substr($scope, strlen($namespace));
            }
        }

        return array_values(array_unique($scopes));
    }
}
