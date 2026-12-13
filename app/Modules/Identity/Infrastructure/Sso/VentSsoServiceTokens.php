<?php

declare(strict_types=1);

namespace App\Modules\Identity\Infrastructure\Sso;

use App\Modules\Identity\Domain\MembershipAdminUnavailable;
use App\Modules\Identity\Domain\SsoUnavailable;
use Illuminate\Contracts\Cache\Repository as Cache;
use Illuminate\Contracts\Config\Repository as Config;
use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Factory as Http;
use Illuminate\Support\Facades\Crypt;

/**
 * ventPay as a CLIENT of ventSSO's Admin API: a `client_credentials` token for
 * the member-API key, per scope, for the resource `{issuer}/api/admin/v1`.
 *
 * Not the sign-in client: that one is the browser's OIDC client with a
 * redirect URI; this is a separate M2M client that an operator created with
 * `members:read` and `members:write` and granted one organization. The token
 * endpoint comes from the same discovery document the sign-in uses.
 *
 * A token lives 15 minutes at ventSSO; it is cached for a little less, and
 * encrypted at rest in the cache — a bearer token is a credential, even a
 * short one. Nothing here puts a token, a secret or a response body in a
 * message.
 */
final class VentSsoServiceTokens
{
    /** Refresh this many seconds before ventSSO would expire the token. */
    private const SKEW_SECONDS = 60;

    public function __construct(
        private readonly Http $http,
        private readonly Cache $cache,
        private readonly Config $config,
        private readonly VentSsoOidc $oidc,
    ) {}

    /**
     * @throws MembershipAdminUnavailable
     */
    public function bearer(string $scope): string
    {
        $key = $this->cacheKey($scope);
        $cached = $this->cache->get($key);

        if (is_string($cached)) {
            try {
                return Crypt::decryptString($cached);
            } catch (DecryptException) {
                $this->cache->forget($key);
            }
        }

        return $this->issue($scope, $key);
    }

    /** After a 401: the cached token is no good (revoked, or ventSSO restarted its keys). */
    public function forget(string $scope): void
    {
        $this->cache->forget($this->cacheKey($scope));
    }

    private function issue(string $scope, string $key): string
    {
        try {
            $endpoint = $this->oidc->tokenEndpoint();
        } catch (SsoUnavailable) {
            throw MembershipAdminUnavailable::because('the token endpoint is not known');
        }

        try {
            $response = $this->http->asForm()
                ->acceptJson()
                ->timeout($this->timeout())
                // A token request that is redirected would carry the client secret to wherever it points.
                ->withoutRedirecting()
                // Sent RAW: RFC 6749 2.3.1 says to form-urlencode, but ventSSO's league/oauth2-server does not
                // urldecode what it reads, so encoding would break an id or secret that needs it. set-secret.sh only
                // accepts [A-Za-z0-9._~-] for these two, where raw and encoded are the same.
                ->withBasicAuth($this->setting('client_id'), $this->setting('client_secret'))
                ->post($endpoint, [
                    'grant_type' => 'client_credentials',
                    'scope' => $scope,
                    'resource' => $this->resource(),
                ]);
        } catch (ConnectionException) {
            throw MembershipAdminUnavailable::because('the token endpoint could not be reached');
        }

        $token = $response->successful() ? $response->json('access_token') : null;

        if (! is_string($token) || $token === '') {
            // The OAuth error code only (invalid_client, invalid_scope…); never the body.
            $error = $response->json('error');

            throw MembershipAdminUnavailable::because('the token request was refused ('.(is_string($error) && preg_match('/^[a-z_]{1,40}$/', $error) === 1 ? $error : 'HTTP '.$response->status()).')');
        }

        $expiresIn = $response->json('expires_in');
        $ttl = (is_int($expiresIn) ? $expiresIn : 900) - self::SKEW_SECONDS;

        if ($ttl > 0) {
            $this->cache->put($key, Crypt::encryptString($token), $ttl);
        }

        return $token;
    }

    /** The Admin API's address, which is also the token's resource (RFC 8707). */
    public function resource(): string
    {
        $url = $this->config->get('ventpay.identity.membership.api_url');

        $issuer = $this->config->get('ventpay.family.ventsso_issuer');

        if (! is_string($issuer) || trim($issuer) === '') {
            throw MembershipAdminUnavailable::because('VENTSSO_ISSUER is not set');
        }

        if (is_string($url) && trim($url) !== '') {
            // The bearer token and the client secret's token go to this address: only ventSSO's own origin.
            if (! self::sameOrigin(trim($url), trim($issuer))) {
                throw MembershipAdminUnavailable::because('VENTSSO_ADMIN_API_URL is not on the issuer\'s origin');
            }

            return rtrim(trim($url), '/');
        }

        return rtrim(trim($issuer), '/').'/api/admin/v1';
    }

    /** Same scheme, host (case-insensitive) and port (default ports equal), and no userinfo — a URL, not a trick. */
    public static function sameOrigin(string $a, string $b): bool
    {
        $origin = function (string $url): ?string {
            $parts = parse_url($url);

            if (! is_array($parts) || ! isset($parts['scheme'], $parts['host']) || isset($parts['user']) || isset($parts['pass'])) {
                return null;
            }

            $scheme = strtolower($parts['scheme']);
            $port = $parts['port'] ?? ($scheme === 'https' ? 443 : ($scheme === 'http' ? 80 : 0));

            return $scheme.'://'.strtolower($parts['host']).':'.$port;
        };

        $first = $origin($a);

        return $first !== null && $first === $origin($b);
    }

    private function cacheKey(string $scope): string
    {
        return 'ventpay:members:token:'.sha1($this->setting('client_id').'|'.$this->resource().'|'.$scope);
    }

    private function setting(string $name): string
    {
        $value = $this->config->get('ventpay.identity.membership.'.$name);

        if (! is_string($value) || $value === '') {
            throw MembershipAdminUnavailable::because("the member API {$name} is not set");
        }

        return $value;
    }

    private function timeout(): int
    {
        return (int) $this->config->get('ventpay.identity.membership.http_timeout_seconds', 5);
    }
}
