<?php

declare(strict_types=1);

namespace App\Modules\Identity\Domain\Oidc;

use Illuminate\Support\Str;

/**
 * One Authorization Code + PKCE request against ventSSO.
 *
 * PKCE is RFC 7636: the verifier stays on this side and never appears in a URL;
 * only its SHA-256 challenge travels. Nothing here implements a cryptographic
 * primitive — it uses SHA-256 and the CSPRNG, as the RFC prescribes.
 */
final readonly class AuthorizationRequest
{
    private const BASE_SCOPES = ['openid', 'profile', 'email'];

    private function __construct(
        public string $issuer,
        public string $clientId,
        public string $redirectUri,
        public string $codeVerifier,
        public string $codeChallenge,
        public string $state,
        public string $nonce,
        public string $codeChallengeMethod = 'S256',
        public string $scope = 'openid profile email',
        /** @var array<string, string> OIDC parameters beyond the code flow's own (a step-up's `prompt`, `max_age`, `acr_values`, `login_hint`) */
        public array $extra = [],
    ) {}

    /**
     * @param  list<string>  $extraScopes  e.g. venture:billing — only what this sign-in needs
     */
    public static function create(string $issuer, string $clientId, string $redirectUri, array $extraScopes = []): self
    {
        // 64 characters from the RFC 7636 unreserved alphabet, inside the
        // permitted 43..128 range.
        $verifier = Str::random(64);

        return new self(
            issuer: rtrim($issuer, '/'),
            clientId: $clientId,
            redirectUri: $redirectUri,
            codeVerifier: $verifier,
            codeChallenge: self::challengeFor($verifier),
            state: Str::random(40),
            nonce: Str::random(40),
            scope: implode(' ', array_values(array_unique([...self::BASE_SCOPES, ...$extraScopes]))),
        );
    }

    /**
     * A step-up (ADR 0005; ventSSO v1.6.1): the same code flow, with a NEW
     * sign-in forced for this very request (`prompt=login`, `max_age=0`) and
     * a second factor asked for (`acr_values`). `openid` only — nothing about
     * the person is needed beyond who signed in, when and how.
     */
    public static function stepUp(string $issuer, string $clientId, string $redirectUri, string $acrValues, ?string $loginHint): self
    {
        $verifier = Str::random(64);
        $extra = ['prompt' => 'login', 'max_age' => '0', 'acr_values' => $acrValues];

        if ($loginHint !== null && $loginHint !== '') {
            // ventSSO reads an e-mail address here and ignores anything else.
            $extra['login_hint'] = $loginHint;
        }

        return new self(
            issuer: rtrim($issuer, '/'),
            clientId: $clientId,
            redirectUri: $redirectUri,
            codeVerifier: $verifier,
            codeChallenge: self::challengeFor($verifier),
            state: Str::random(40),
            nonce: Str::random(40),
            scope: 'openid',
            extra: $extra,
        );
    }

    public static function challengeFor(string $codeVerifier): string
    {
        return self::base64Url(hash('sha256', $codeVerifier, true));
    }

    /**
     * The endpoint comes from the issuer's discovery document: ventSSO serves
     * /oauth/authorize, and a path guessed from another IdP's layout is a
     * login that 404s in production.
     */
    public function url(string $authorizationEndpoint): string
    {
        $glue = str_contains($authorizationEndpoint, '?') ? '&' : '?';

        return $authorizationEndpoint.$glue.http_build_query([
            'response_type' => 'code',
            'client_id' => $this->clientId,
            'redirect_uri' => $this->redirectUri,
            'scope' => $this->scope,
            'state' => $this->state,
            'nonce' => $this->nonce,
            'code_challenge' => $this->codeChallenge,
            'code_challenge_method' => $this->codeChallengeMethod,
        ] + $this->extra, '', '&', PHP_QUERY_RFC3986);
    }

    /**
     * RP-initiated logout: ventSSO ends the session, not ventPay.
     */
    public static function logoutUrl(string $endSessionEndpoint, string $idToken, string $redirectUri): string
    {
        $glue = str_contains($endSessionEndpoint, '?') ? '&' : '?';

        return $endSessionEndpoint.$glue.http_build_query([
            'id_token_hint' => $idToken,
            'post_logout_redirect_uri' => $redirectUri,
        ], '', '&', PHP_QUERY_RFC3986);
    }

    private static function base64Url(string $raw): string
    {
        return rtrim(strtr(base64_encode($raw), '+/', '-_'), '=');
    }
}
