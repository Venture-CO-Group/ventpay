<?php

declare(strict_types=1);

use App\Modules\Identity\Domain\Oidc\AuthorizationRequest;

it('az RFC 7636 B. függelék vektorát adja (KAT)', function () {
    // A known answer, not the implementation's own expression rearranged: a
    // tautological test stays green when both sides are wrong the same way
    // (hex instead of raw bytes, plain base64, padding left on).
    expect(AuthorizationRequest::challengeFor('dBjftJeZ4CVP-mB92K27uhbUJU1p1r_wW1gFWFOEjXk'))
        ->toBe('E9Melhoa2OwvFrEMTJguCHaoeK1t8URWbuGJSstw-cM');
});

it('a kódkihívás base64url, padding nélkül', function () {
    $challenge = AuthorizationRequest::challengeFor('dBjftJeZ4CVP-mB92K27uhbUJU1p1r_wW1gFWFOEjXk');

    expect($challenge)->toMatch('/^[A-Za-z0-9\-_]{43}$/')
        ->and($challenge)->not->toContain('=')
        ->and($challenge)->not->toContain('+')
        ->and($challenge)->not->toContain('/');
});

it('S256 kódkihívást számol a verifierből', function () {
    $request = AuthorizationRequest::create(
        issuer: 'https://sso.ventpay.test',
        clientId: 'ventpay',
        redirectUri: 'https://ventpay.test/auth/callback'
    );

    $expected = rtrim(strtr(base64_encode(hash('sha256', $request->codeVerifier, true)), '+/', '-_'), '=');

    expect($request->codeChallenge)->toBe($expected)
        ->and($request->codeChallengeMethod)->toBe('S256');
});

it('a verifier hossza és ábécéje az RFC 7636 szerinti', function () {
    $verifier = AuthorizationRequest::create(
        issuer: 'https://sso.ventpay.test',
        clientId: 'ventpay',
        redirectUri: 'https://ventpay.test/auth/callback'
    )->codeVerifier;

    expect(strlen($verifier))->toBeGreaterThanOrEqual(43)
        ->and(strlen($verifier))->toBeLessThanOrEqual(128)
        ->and($verifier)->toMatch('/^[A-Za-z0-9\-._~]+$/');
});

it('minden kérés új verifiert, state-et és nonce-t kap', function () {
    $first = AuthorizationRequest::create('https://sso.ventpay.test', 'ventpay', 'https://ventpay.test/cb');
    $second = AuthorizationRequest::create('https://sso.ventpay.test', 'ventpay', 'https://ventpay.test/cb');

    expect($first->codeVerifier)->not->toBe($second->codeVerifier)
        ->and($first->state)->not->toBe($second->state)
        ->and($first->nonce)->not->toBe($second->nonce);
});

it('az authorizációs URL a kihívást viszi, a verifiert soha', function () {
    $request = AuthorizationRequest::create(
        'https://sso.ventpay.test',
        'ventpay',
        'https://ventpay.test/auth/callback'
    );

    $url = $request->url('https://sso.ventpay.test/oauth/authorize');
    parse_str((string) parse_url($url, PHP_URL_QUERY), $query);

    expect($url)->toStartWith('https://sso.ventpay.test/oauth/authorize?')
        ->and($query['response_type'])->toBe('code')
        ->and($query['client_id'])->toBe('ventpay')
        ->and($query['redirect_uri'])->toBe('https://ventpay.test/auth/callback')
        ->and($query['code_challenge'])->toBe($request->codeChallenge)
        ->and($query['code_challenge_method'])->toBe('S256')
        ->and($query['state'])->toBe($request->state)
        ->and($query['nonce'])->toBe($request->nonce)
        ->and($query['scope'])->toBe('openid profile email')
        ->and($url)->not->toContain($request->codeVerifier);
});

it('a kilépési URL az id_tokenre és a visszatérési címre épül', function () {
    $url = AuthorizationRequest::logoutUrl(
        endSessionEndpoint: 'https://sso.ventpay.test/oauth/logout',
        idToken: 'the-id-token',
        redirectUri: 'https://ventpay.test/'
    );

    parse_str((string) parse_url($url, PHP_URL_QUERY), $query);

    expect($url)->toStartWith('https://sso.ventpay.test/oauth/logout?')
        ->and($query['id_token_hint'])->toBe('the-id-token')
        ->and($query['post_logout_redirect_uri'])->toBe('https://ventpay.test/');
});

it('a végpontot a discovery adja, nem egy beégetett Keycloak-útvonal', function () {
    // ventSSO Passport-alapú: /oauth/authorize, nem /protocol/openid-connect/auth.
    // Az URL a discovery dokumentum authorization_endpoint-jából épül.
    $request = AuthorizationRequest::create('https://sso.ventpay.test', 'ventpay', 'https://ventpay.test/cb');

    expect($request->url('https://elsewhere.test/authorize'))->toStartWith('https://elsewhere.test/authorize?')
        ->and($request->url('https://elsewhere.test/authorize?x=1'))->toStartWith('https://elsewhere.test/authorize?x=1&');
});

it('a kért scope bővíthető (venture:billing, venture:company)', function () {
    $request = AuthorizationRequest::create('https://sso.ventpay.test', 'ventpay', 'https://ventpay.test/cb', ['venture:billing']);
    parse_str((string) parse_url($request->url('https://sso.ventpay.test/oauth/authorize'), PHP_URL_QUERY), $query);

    expect($query['scope'])->toBe('openid profile email venture:billing');
});
