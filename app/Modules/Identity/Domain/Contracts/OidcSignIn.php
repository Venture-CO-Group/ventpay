<?php

declare(strict_types=1);

namespace App\Modules\Identity\Domain\Contracts;

use App\Modules\Identity\Domain\InvalidSsoToken;
use App\Modules\Identity\Domain\Oidc\AuthorizationRequest;
use App\Modules\Identity\Domain\Oidc\SignedIn;
use App\Modules\Identity\Domain\SsoUnavailable;
use App\Modules\Identity\Domain\StepUpEvidence;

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

    /**
     * A step-up request (ADR 0005): `prompt=login`, `max_age=0`, the configured `acr_values`.
     *
     * @throws SsoUnavailable
     */
    public function beginStepUp(string $redirectUri, ?string $loginHint): AuthorizationRequest;

    /**
     * The step-up's code exchanged and its ID token verified exactly like a
     * sign-in's (signature, issuer, audience, expiry, nonce); what it attests
     * — `sub`, `auth_time`, `amr`, `acr` — comes back as evidence, the token
     * itself is not kept. Whether the evidence is GOOD ENOUGH is not decided
     * here (`StepUpPolicy`).
     *
     * @throws InvalidSsoToken
     * @throws SsoUnavailable
     */
    public function completeStepUp(string $code, string $codeVerifier, string $nonce, string $redirectUri): StepUpEvidence;

    /** @throws SsoUnavailable */
    public function logoutUrl(string $idToken, string $postLogoutRedirectUri): string;
}
