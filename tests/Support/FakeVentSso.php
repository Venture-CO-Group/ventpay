<?php

declare(strict_types=1);

namespace Tests\Support;

use Closure;
use Firebase\JWT\JWT;
use GuzzleHttp\Promise\PromiseInterface;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use OpenSSLAsymmetricKey;

/**
 * A ventSSO stand-in for tests: a real RS256 key pair, its JWK set, the
 * discovery document and a token endpoint that answers what the test set.
 * Nothing leaves the process (Http::fake).
 */
final class FakeVentSso
{
    public const ISSUER = 'https://sso.example';

    public const KID = 'test-key-1';

    /** The resource a service token is asked for (its `aud`). */
    public const RESOURCE = 'https://pay.example';

    private OpenSSLAsymmetricKey $key;

    private OpenSSLAsymmetricKey $foreign;

    private string $kid = self::KID;

    private ?string $idToken = null;

    private ?string $accessToken = null;

    private string $discoveryIssuer = self::ISSUER;

    private bool $down = false;

    public static function install(): self
    {
        config()->set('ventpay.family.ventsso_issuer', self::ISSUER);
        config()->set('ventpay.identity.oidc.client_id', 'client-uuid');
        config()->set('ventpay.identity.oidc.client_secret', 'the-secret');
        config()->set('ventpay.identity.client_role_key', 'ventpay');
        config()->set('ventpay.identity.service_tokens.audiences', [self::RESOURCE]);

        $sso = new self;
        Http::fake(['*' => $sso->router()]);

        return $sso;
    }

    private function __construct()
    {
        $this->key = self::newKey();
        $this->foreign = self::newKey();
    }

    public function respondWith(string $idToken, string $accessToken): void
    {
        $this->idToken = $idToken;
        $this->accessToken = $accessToken;
    }

    /** A discovery document that names someone else (OIDC Discovery 4.3). */
    public function discoveryNames(string $issuer): void
    {
        $this->discoveryIssuer = $issuer;
    }

    /** ventSSO unreachable: every request answers 503. */
    public function goDown(): void
    {
        $this->down = true;
    }

    /** A key rotation at ventSSO: new key, new kid. */
    public function rotate(): void
    {
        $this->key = self::newKey();
        $this->kid = 'test-key-'.bin2hex(random_bytes(4));
    }

    /**
     * @param  array<string, mixed>  $claims
     */
    public function idToken(array $claims = [], bool $foreignKey = false): string
    {
        return $this->sign([
            'iss' => self::ISSUER,
            'aud' => 'client-uuid',
            'sub' => 'user-42',
            'iat' => time(),
            'exp' => time() + 3600,
            'nonce' => 'the-nonce',
            'email' => 'anna@example.test',
            'name' => 'Anna',
            ...$claims,
        ], $foreignKey);
    }

    /**
     * Like ventSSO's Passport access token: no `iss`, roles in resource_access,
     * and NO `kid` in the header — Passport signs with its one key and does not
     * name it. Production sign-ins failed on exactly that (2026-10-13).
     *
     * @param  array<string, mixed>  $claims
     */
    public function accessToken(array $claims = [], bool $foreignKey = false): string
    {
        return $this->sign([
            'aud' => 'client-uuid',
            'jti' => bin2hex(random_bytes(8)),
            'sub' => 'user-42',
            'iat' => time(),
            'nbf' => time(),
            'exp' => time() + 3600,
            'scopes' => ['openid', 'profile', 'email'],
            'resource_access' => ['ventpay' => ['roles' => ['finance']]],
            ...$claims,
        ], $foreignKey, withKid: false);
    }

    /**
     * Like ventSSO's `client_credentials` token for a resource (RFC 8707,
     * ventSSO v1.6): `iss`, `aud` = the resource, `sub` = the client id,
     * `scopes` as a list, whole-second dates and a `kid` in the header. The
     * `tenant_id` claim is the per-client claim ventPay asks ventSSO to add.
     *
     * @param  array<string, mixed>  $claims
     */
    public function serviceToken(array $claims = [], bool $foreignKey = false, bool $withKid = true): string
    {
        return $this->sign([
            'iss' => self::ISSUER,
            'aud' => self::RESOURCE,
            'jti' => bin2hex(random_bytes(8)),
            'sub' => 'vemoa-client',
            'iat' => time(),
            'nbf' => time(),
            'exp' => time() + 900,
            'scopes' => ['ventpay:subscriptions.read'],
            ...$claims,
        ], $foreignKey, $withKid);
    }

    /**
     * A token signed with a symmetric key named like the published one: the
     * HS256-with-the-public-key confusion a verifier must refuse.
     *
     * @param  array<string, mixed>  $claims
     */
    public function hs256Token(array $claims): string
    {
        return JWT::encode($claims, $this->publicPem(), 'HS256', $this->kid);
    }

    public function publicPem(): string
    {
        return (string) openssl_pkey_get_details($this->key)['key'];
    }

    public function router(): Closure
    {
        return function (Request $request): PromiseInterface {
            $url = $request->url();

            if ($this->down) {
                return Http::response('down', 503);
            }

            return match (true) {
                str_ends_with($url, '/.well-known/openid-configuration') => Http::response([
                    'issuer' => $this->discoveryIssuer,
                    'authorization_endpoint' => self::ISSUER.'/oauth/authorize',
                    'token_endpoint' => self::ISSUER.'/oauth/token',
                    'jwks_uri' => self::ISSUER.'/.well-known/jwks.json',
                    'end_session_endpoint' => self::ISSUER.'/oauth/logout',
                    'id_token_signing_alg_values_supported' => ['RS256'],
                ]),
                str_ends_with($url, '/.well-known/jwks.json') => Http::response(['keys' => [$this->jwk()]]),
                str_ends_with($url, '/oauth/token') => $this->idToken === null
                    ? Http::response(['error' => 'invalid_grant', 'error_description' => 'code already used by user-42'], 400)
                    : Http::response([
                        'token_type' => 'Bearer',
                        'expires_in' => 3600,
                        'id_token' => $this->idToken,
                        'access_token' => $this->accessToken,
                    ]),
                default => Http::response('not found', 404),
            };
        };
    }

    /**
     * @return array<string, string>
     */
    private function jwk(): array
    {
        $rsa = openssl_pkey_get_details($this->key)['rsa'];
        $b64 = fn (string $raw): string => rtrim(strtr(base64_encode($raw), '+/', '-_'), '=');

        return ['kty' => 'RSA', 'use' => 'sig', 'alg' => 'RS256', 'kid' => $this->kid, 'n' => $b64($rsa['n']), 'e' => $b64($rsa['e'])];
    }

    /**
     * @param  array<string, mixed>  $claims
     */
    private function sign(array $claims, bool $foreignKey, bool $withKid = true): string
    {
        openssl_pkey_export($foreignKey ? $this->foreign : $this->key, $pem);

        return JWT::encode($claims, $pem, 'RS256', $withKid ? $this->kid : null);
    }

    private static function newKey(): OpenSSLAsymmetricKey
    {
        $key = openssl_pkey_new(['private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA]);
        assert($key instanceof OpenSSLAsymmetricKey);

        return $key;
    }
}
