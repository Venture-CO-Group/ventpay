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
    private const SCOPE = 'openid profile email';

    private function __construct(
        public string $issuer,
        public string $clientId,
        public string $redirectUri,
        public string $codeVerifier,
        public string $codeChallenge,
        public string $state,
        public string $nonce,
        public string $codeChallengeMethod = 'S256',
    ) {}

    public static function create(string $issuer, string $clientId, string $redirectUri): self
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
        );
    }

    public static function challengeFor(string $codeVerifier): string
    {
        return self::base64Url(hash('sha256', $codeVerifier, true));
    }

    public function url(): string
    {
        return $this->issuer.'/protocol/openid-connect/auth?'.http_build_query([
            'response_type' => 'code',
            'client_id' => $this->clientId,
            'redirect_uri' => $this->redirectUri,
            'scope' => self::SCOPE,
            'state' => $this->state,
            'nonce' => $this->nonce,
            'code_challenge' => $this->codeChallenge,
            'code_challenge_method' => $this->codeChallengeMethod,
        ], '', '&', PHP_QUERY_RFC3986);
    }

    /**
     * RP-initiated logout: ventSSO ends the session, not ventPay.
     */
    public static function logoutUrl(string $issuer, string $idToken, string $redirectUri): string
    {
        return rtrim($issuer, '/').'/protocol/openid-connect/logout?'.http_build_query([
            'id_token_hint' => $idToken,
            'post_logout_redirect_uri' => $redirectUri,
        ], '', '&', PHP_QUERY_RFC3986);
    }

    private static function base64Url(string $raw): string
    {
        return rtrim(strtr(base64_encode($raw), '+/', '-_'), '=');
    }
}
