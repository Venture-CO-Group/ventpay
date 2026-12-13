<?php

declare(strict_types=1);

namespace App\Modules\Identity\Infrastructure\Sso;

use App\Modules\Identity\Domain\Contracts\OidcSignIn;
use App\Modules\Identity\Domain\Contracts\SsoTokenVerifier;
use App\Modules\Identity\Domain\InvalidSsoToken;
use App\Modules\Identity\Domain\Oidc\AuthorizationRequest;
use App\Modules\Identity\Domain\Oidc\BillingProfile;
use App\Modules\Identity\Domain\Oidc\SignedIn;
use App\Modules\Identity\Domain\RoleMapper;
use App\Modules\Identity\Domain\SsoIdentity;
use App\Modules\Identity\Domain\SsoUnavailable;
use App\Modules\Identity\Domain\StepUpEvidence;
use Firebase\JWT\JWK;
use Firebase\JWT\JWT;
use Firebase\JWT\Key;
use Firebase\JWT\SignatureInvalidException;
use Illuminate\Contracts\Cache\Repository as Cache;
use Illuminate\Contracts\Config\Repository as Config;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Factory as Http;
use stdClass;
use Throwable;
use UnexpectedValueException;

/**
 * ventSSO as an OpenID Provider, from the relying party's side.
 *
 * WHAT IS BELIEVED, AND WHY. A token is believed only when its RS256 signature
 * verifies against a key in the issuer's published JWK set, its `iss` is the
 * configured issuer exactly, its `aud` names this client, it has not expired
 * (60 s leeway for clock skew), and — for the ID token of a sign-in — its
 * `nonce` is the one this browser session sent. `alg` comes from the key, not
 * from the token header, so `none` and HS256-with-the-public-key are refused
 * by construction.
 *
 * ROLES COME FROM THE ACCESS TOKEN. ventSSO puts `resource_access` only into
 * access tokens; the ID token carries the person and the consented profile
 * claims. Both are verified, and both must name the same subject.
 *
 * Discovery and the JWK set are cached; a `kid` the cache does not know
 * triggers one refetch, which is how a key rotation at ventSSO reaches us.
 */
final class VentSsoOidc implements OidcSignIn, SsoTokenVerifier
{
    private const ALGORITHM = 'RS256';

    /** All JWKS refetches for unknown keys, per issuer, per minute. */
    private const REFETCHES_PER_MINUTE = 5;

    public function __construct(
        private readonly Http $http,
        private readonly Cache $cache,
        private readonly Config $config,
        private readonly RoleMapper $roles,
    ) {}

    public function begin(string $redirectUri, array $extraScopes = []): AuthorizationRequest
    {
        return AuthorizationRequest::create($this->issuer(), $this->clientId(), $redirectUri, $extraScopes);
    }

    public function authorizationUrl(AuthorizationRequest $request): string
    {
        return $request->url($this->endpoint('authorization_endpoint'));
    }

    public function beginStepUp(string $redirectUri, ?string $loginHint): AuthorizationRequest
    {
        return AuthorizationRequest::stepUp(
            $this->issuer(),
            $this->clientId(),
            $redirectUri,
            (string) $this->config->get('ventpay.identity.step_up.acr_values', 'urn:venture:acr:mfa'),
            $loginHint,
        );
    }

    public function completeStepUp(string $code, string $codeVerifier, string $nonce, string $redirectUri): StepUpEvidence
    {
        $id = $this->decode($this->exchange($code, $codeVerifier, $redirectUri)['id_token'], requireIssuer: true);

        if (! is_string($id['nonce'] ?? null) || ! hash_equals($nonce, $id['nonce'])) {
            throw InvalidSsoToken::because('nonce mismatch');
        }

        $authTime = $id['auth_time'] ?? null;
        $amr = $id['amr'] ?? [];

        return new StepUpEvidence(
            subject: (string) $id['sub'],
            // Whole seconds at ventSSO; a fractional NumericDate is floored, never rounded up.
            authTime: is_int($authTime) ? $authTime : (is_float($authTime) && is_finite($authTime) ? (int) floor($authTime) : null),
            amr: is_array($amr) ? array_values(array_filter($amr, 'is_string')) : [],
            acr: is_string($id['acr'] ?? null) ? $id['acr'] : null,
        );
    }

    public function logoutUrl(string $idToken, string $postLogoutRedirectUri): string
    {
        return AuthorizationRequest::logoutUrl($this->endpoint('end_session_endpoint'), $idToken, $postLogoutRedirectUri);
    }

    public function complete(string $code, string $codeVerifier, string $nonce, string $redirectUri): SignedIn
    {
        ['id_token' => $idToken, 'access_token' => $accessToken] = $this->exchange($code, $codeVerifier, $redirectUri);

        if (! is_string($accessToken)) {
            throw InvalidSsoToken::because('the token response lacks an id_token or an access_token');
        }

        $id = $this->decode($idToken, requireIssuer: true);

        if (! is_string($id['nonce'] ?? null) || ! hash_equals($nonce, $id['nonce'])) {
            throw InvalidSsoToken::because('nonce mismatch');
        }

        $access = $this->decode($accessToken, requireIssuer: false);

        if (($access['sub'] ?? null) !== $id['sub']) {
            throw InvalidSsoToken::because('the access token belongs to another subject');
        }

        return new SignedIn(
            identity: new SsoIdentity(
                subject: (string) $id['sub'],
                email: is_string($id['email'] ?? null) ? $id['email'] : null,
                name: is_string($id['name'] ?? null) ? $id['name'] : null,
                roles: $this->roles->map($access),
            ),
            billing: BillingProfile::fromClaims($id),
            idToken: $idToken,
        );
    }

    /**
     * The code exchange at the token endpoint (confidential client, PKCE).
     *
     * @return array{id_token: string, access_token: string|null}
     *
     * @throws InvalidSsoToken
     * @throws SsoUnavailable
     */
    private function exchange(string $code, string $codeVerifier, string $redirectUri): array
    {
        $secret = $this->config->get('ventpay.identity.oidc.client_secret');

        if (! is_string($secret) || $secret === '') {
            throw SsoUnavailable::notConfigured('VENTSSO_CLIENT_SECRET');
        }

        try {
            $response = $this->http->asForm()
                ->acceptJson()
                ->timeout($this->timeout())
                ->withBasicAuth($this->clientId(), $secret)
                ->post($this->endpoint('token_endpoint'), [
                    'grant_type' => 'authorization_code',
                    'code' => $code,
                    'redirect_uri' => $redirectUri,
                    'code_verifier' => $codeVerifier,
                ]);
        } catch (ConnectionException) {
            throw SsoUnavailable::because('the token endpoint could not be reached');
        }

        if (! $response->successful()) {
            // The OAuth error code only (e.g. invalid_grant); never the body.
            $error = $response->json('error');

            throw SsoUnavailable::because('the code exchange was refused ('.(is_string($error) ? $error : 'HTTP '.$response->status()).')');
        }

        $idToken = $response->json('id_token');
        $accessToken = $response->json('access_token');

        if (! is_string($idToken)) {
            throw InvalidSsoToken::because('the token response lacks an id_token or an access_token');
        }

        return ['id_token' => $idToken, 'access_token' => is_string($accessToken) ? $accessToken : null];
    }

    /**
     * An ID token outside a sign-in (no nonce to compare): signature, issuer,
     * audience and expiry. Roles are not in an ID token, so none are granted.
     */
    public function verify(string $idToken): SsoIdentity
    {
        $claims = $this->decode($idToken, requireIssuer: true);

        return new SsoIdentity(
            subject: (string) $claims['sub'],
            email: is_string($claims['email'] ?? null) ? $claims['email'] : null,
            name: is_string($claims['name'] ?? null) ? $claims['name'] : null,
        );
    }

    /**
     * A ventSSO access token issued for a RESOURCE (RFC 8707) — the
     * `client_credentials` token a family application presents to /v1.
     *
     * The same checks as a sign-in's tokens — signature against the published
     * keys, the configured issuer exactly, an expiry, a subject — with the
     * audience being one of `$audiences` instead of this client, and no `azp`
     * rule: a machine token names a resource, not an OpenID client. Who the
     * caller is and what it may do is the caller's business
     * (`VentSsoServiceTokenVerifier`).
     *
     * @param  list<string>  $audiences
     * @return array<string, mixed> with a non-empty string `sub`
     *
     * @throws InvalidSsoToken
     * @throws SsoUnavailable when ventSSO's keys cannot be had
     */
    public function resourceTokenClaims(string $jwt, array $audiences, int $leewaySeconds): array
    {
        if ($audiences === []) {
            throw InvalidSsoToken::because('no service-token audience is configured');
        }

        return $this->decode($jwt, requireIssuer: true, audiences: $audiences, leeway: $leewaySeconds);
    }

    /**
     * @param  list<string>|null  $audiences  null: this OpenID client (a sign-in's tokens)
     * @return array<string, mixed> with a non-empty string `sub`
     */
    private function decode(string $jwt, bool $requireIssuer, ?array $audiences = null, ?int $leeway = null): array
    {
        $leeway ??= (int) $this->config->get('ventpay.identity.oidc.leeway_seconds', 60);

        try {
            $claims = $this->decodeWith($this->keys(refresh: false), $jwt, $leeway);
        } catch (SsoUnavailable $e) {
            // ventSSO's keys could not be had: an outage, said as one — not
            // folded into "bad token", where nobody would see it.
            throw $e;
        } catch (UnexpectedValueException $e) {
            if (! str_contains($e->getMessage(), '"kid"')) {
                throw InvalidSsoToken::because($this->reason($e));
            }
            // A key we have not seen: ventSSO may have rotated. One refetch per
            // unknown `kid` a minute, and at most a few a minute in all — so
            // unknown kids cannot turn every request into a JWKS fetch, and a
            // stranger burning the slot with one invented `kid` cannot keep
            // the real rotated key out until the cache expires (security
            // review, Vemoa M3.4).
            if (! $this->mayRefetch($jwt)) {
                throw InvalidSsoToken::because('unknown signing key');
            }
            try {
                $claims = $this->decodeWith($this->keys(refresh: true), $jwt, $leeway);
            } catch (SsoUnavailable $retry) {
                throw $retry;
            } catch (Throwable $retry) {
                throw InvalidSsoToken::because($this->reason($retry));
            }
        } catch (Throwable $e) {
            throw InvalidSsoToken::because($this->reason($e));
        }

        $issuer = $claims['iss'] ?? null;

        if (($requireIssuer || $issuer !== null) && $issuer !== $this->issuer()) {
            throw InvalidSsoToken::because('wrong issuer');
        }

        $audience = $claims['aud'] ?? null;
        $named = is_array($audience) ? $audience : [$audience];

        if ($audiences !== null) {
            // A resource token: one of the configured audiences, compared
            // exactly (a trailing slash is the only spelling forgiven, the
            // way ventSSO itself compares resources).
            $wanted = array_map(fn (string $a): string => rtrim($a, '/'), $audiences);
            $given = array_map(fn (mixed $a): mixed => is_string($a) ? rtrim($a, '/') : $a, $named);

            if (array_intersect($wanted, array_filter($given, 'is_string')) === []) {
                throw InvalidSsoToken::because('wrong audience');
            }
        } else {
            if (! in_array($this->clientId(), $named, true)) {
                throw InvalidSsoToken::because('wrong audience');
            }

            // OIDC Core 3.1.3.7: with several audiences, the token must have been
            // issued to us (azp).
            if (count($named) > 1 && ($claims['azp'] ?? null) !== $this->clientId()) {
                throw InvalidSsoToken::because('authorized party is not this client');
            }
        }

        // A NumericDate, which RFC 7519 allows to be fractional — and ventSSO's
        // tokens (lcobucci/jwt, microsecond clocks) carry one. Asking for an
        // int refused every real sign-in. The expiry itself is enforced by
        // the decoder above; this only insists that there is one.
        $expiry = $claims['exp'] ?? null;

        if (! (is_int($expiry) || (is_float($expiry) && is_finite($expiry)))) {
            throw InvalidSsoToken::because('no expiry');
        }

        if (! is_string($claims['sub'] ?? null) || $claims['sub'] === '') {
            throw InvalidSsoToken::because('no subject');
        }

        return $claims;
    }

    /**
     * @param  array<string, Key>  $keys
     * @return array<string, mixed>
     */
    private function decodeWith(array $keys, string $jwt, int $leeway): array
    {
        $previous = JWT::$leeway;
        JWT::$leeway = $leeway;

        try {
            $decoded = $this->hasKid($jwt) ? JWT::decode($jwt, $keys) : $this->decodeWithoutKid($jwt, $keys);
        } finally {
            JWT::$leeway = $previous;
        }

        /** @var array<string, mixed> $claims */
        $claims = json_decode((string) json_encode($decoded), true, 32, JSON_THROW_ON_ERROR);

        return $claims;
    }

    /**
     * A token that does not name its key: ventSSO's access tokens (Laravel
     * Passport signs with its one key and puts no `kid` in the header). Every
     * sign-in failed on that in production (2026-10-13).
     *
     * Tried against the issuer's own published keys only, each in turn, and
     * only a bad SIGNATURE moves on to the next: an expired or not-yet-valid
     * token is refused at once, whichever key it verifies under. A token that
     * verifies under none is reported like an unknown `kid` — one JWKS
     * refetch, for a rotation, then a refusal.
     *
     * @param  array<string, Key>  $keys
     */
    private function decodeWithoutKid(string $jwt, array $keys): stdClass
    {
        foreach ($keys as $key) {
            try {
                return JWT::decode($jwt, $key);
            } catch (SignatureInvalidException) {
                continue;
            }
        }

        throw new UnexpectedValueException('no published key verifies a token without a "kid"');
    }

    /**
     * The refetch budget: once a minute per `kid` (or per "no kid"), and no
     * more than REFETCHES_PER_MINUTE a minute per issuer.
     */
    private function mayRefetch(string $jwt): bool
    {
        $issuer = sha1($this->issuer());
        $header = json_decode(JWT::urlsafeB64Decode(explode('.', $jwt, 2)[0]), true);
        $kid = is_array($header) && is_string($header['kid'] ?? null) ? $header['kid'] : '';
        $global = 'ventpay:oidc:jwks-refetch-count:'.$issuer.':'.intdiv(time(), 60);

        $this->cache->add($global, 0, 120);

        if ((int) $this->cache->increment($global) > self::REFETCHES_PER_MINUTE) {
            return false;
        }

        return $this->cache->add('ventpay:oidc:jwks-refetch:'.$issuer.':'.sha1($kid), true, 60);
    }

    private function hasKid(string $jwt): bool
    {
        $header = json_decode(JWT::urlsafeB64Decode(explode('.', $jwt, 2)[0]), true);

        return is_array($header) && is_string($header['kid'] ?? null) && $header['kid'] !== '';
    }

    /**
     * @return array<string, Key>
     */
    private function keys(bool $refresh): array
    {
        $cacheKey = 'ventpay:oidc:jwks:'.sha1($this->issuer());

        $fetch = function (): array {
            $set = $this->fetchJson($this->endpoint('jwks_uri'), 'the JWK set');

            if (! is_array($set['keys'] ?? null) || $set['keys'] === []) {
                throw SsoUnavailable::because('the JWK set is empty');
            }

            return $set;
        };

        if ($refresh) {
            // Replaced only by a successful fetch: a failed refetch keeps the
            // keys we have.
            $set = $fetch();
            $this->cache->put($cacheKey, $set, $this->ttl());
        } else {
            /** @var array<string, mixed> $set */
            $set = $this->cache->remember($cacheKey, $this->ttl(), $fetch);
        }

        // Only signing keys for the one algorithm we accept.
        $set['keys'] = array_values(array_filter(
            (array) $set['keys'],
            fn (mixed $key): bool => is_array($key)
                && ($key['kty'] ?? null) === 'RSA'
                && ($key['use'] ?? 'sig') === 'sig'
                && ($key['alg'] ?? self::ALGORITHM) === self::ALGORITHM
        ));

        try {
            return JWK::parseKeySet($set, self::ALGORITHM);
        } catch (Throwable) {
            throw SsoUnavailable::because('the JWK set could not be parsed');
        }
    }

    /**
     * The token endpoint from the discovery document, for the one other client
     * of it in this module: the `client_credentials` token of the member API.
     *
     * @throws SsoUnavailable
     */
    public function tokenEndpoint(): string
    {
        return $this->endpoint('token_endpoint');
    }

    private function endpoint(string $name): string
    {
        $issuer = $this->issuer();

        /** @var array<string, mixed> $discovery */
        $discovery = $this->cache->remember(
            'ventpay:oidc:discovery:'.sha1($issuer),
            $this->ttl(),
            function () use ($issuer): array {
                $document = $this->fetchJson($issuer.'/.well-known/openid-configuration', 'the discovery document');

                if (($document['issuer'] ?? null) !== $issuer) {
                    // OIDC Discovery 4.3: the document must name the issuer we asked.
                    throw SsoUnavailable::because('the discovery document names another issuer');
                }

                return $document;
            }
        );

        $url = $discovery[$name] ?? null;

        if (! is_string($url) || ! str_starts_with($url, 'https://') && ! str_starts_with($url, 'http://')) {
            throw SsoUnavailable::because("the discovery document has no {$name}");
        }

        $this->assertHttps($url, $name);

        return $url;
    }

    /**
     * @return array<string, mixed>
     */
    private function fetchJson(string $url, string $what): array
    {
        try {
            $response = $this->http->acceptJson()->timeout($this->timeout())->get($url);
        } catch (ConnectionException) {
            throw SsoUnavailable::because("{$what} could not be fetched");
        }

        $json = $response->successful() ? $response->json() : null;

        if (! is_array($json)) {
            throw SsoUnavailable::because("{$what} could not be fetched (HTTP {$response->status()})");
        }

        /** @var array<string, mixed> $json */
        return $json;
    }

    private function issuer(): string
    {
        $issuer = $this->config->get('ventpay.family.ventsso_issuer');

        if (! is_string($issuer) || trim($issuer) === '') {
            throw SsoUnavailable::notConfigured('VENTSSO_ISSUER');
        }

        $issuer = rtrim(trim($issuer), '/');
        $this->assertHttps($issuer, 'the issuer');

        return $issuer;
    }

    /**
     * Outside local development every ventSSO URL is https: over http the
     * client secret (Basic auth) would travel in clear, and a swapped JWK set
     * would let anyone mint tokens.
     */
    private function assertHttps(string $url, string $what): void
    {
        if (! str_starts_with($url, 'https://') && ! app()->environment(['local', 'testing'])) {
            throw SsoUnavailable::because("{$what} must be an https URL");
        }
    }

    private function clientId(): string
    {
        $id = $this->config->get('ventpay.identity.oidc.client_id');

        if (! is_string($id) || $id === '') {
            throw SsoUnavailable::notConfigured('VENTSSO_CLIENT_ID');
        }

        return $id;
    }

    private function ttl(): int
    {
        return (int) $this->config->get('ventpay.identity.oidc.cache_seconds', 3600);
    }

    private function timeout(): int
    {
        return (int) $this->config->get('ventpay.identity.oidc.http_timeout_seconds', 5);
    }

    /**
     * The library's reason, which names the failed check and never the token.
     */
    private function reason(Throwable $e): string
    {
        return $e instanceof SsoUnavailable ? $e->getMessage() : strtolower(rtrim($e->getMessage(), '.'));
    }
}
