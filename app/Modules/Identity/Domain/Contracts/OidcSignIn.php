<?php

declare(strict_types=1);

namespace App\Modules\Identity\Domain\Contracts;

use App\Modules\Identity\Domain\InvalidSsoToken;
use App\Modules\Identity\Domain\Oidc\AuthorizationRequest;
use App\Modules\Identity\Domain\Oidc\SignedIn;
use App\Modules\Identity\Domain\SsoUnavailable;

/**
 * The browser sign-in against ventSSO: Authorization Code + PKCE.
 *
 * ventPay never sees a password. It sends the browser to ventSSO, takes the
 * code back, exchanges it, and believes only tokens whose signature, issuer,
 * audience, expiry and nonce all check out.
 */
interface OidcSignIn
{
    /**
     * @param  list<string>  $extraScopes
     *
     * @throws SsoUnavailable
     */
    public function begin(string $redirectUri, array $extraScopes = []): AuthorizationRequest;

    /** @throws SsoUnavailable */
    public function authorizationUrl(AuthorizationRequest $request): string;

    /**
     * @throws InvalidSsoToken when any token fails a check
     * @throws SsoUnavailable when ventSSO cannot be reached or answers an error
     */
    public function complete(string $code, string $codeVerifier, string $nonce, string $redirectUri): SignedIn;

    /** @throws SsoUnavailable */
    public function logoutUrl(string $idToken, string $postLogoutRedirectUri): string;
}
