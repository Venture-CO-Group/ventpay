<?php

declare(strict_types=1);

use App\Modules\Identity\Domain\Contracts\OidcSignIn;
use App\Modules\Identity\Domain\Contracts\SsoTokenVerifier;
use App\Modules\Identity\Domain\InvalidSsoToken;
use App\Modules\Identity\Domain\SsoUnavailable;
use App\Modules\Identity\Infrastructure\Sso\VentSsoOidc;
use Firebase\JWT\JWT;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Tests\Support\FakeVentSso;

/**
 * A ventSSO-belépés: csak az a token számít, aminek az aláírása, a kibocsátója,
 * a közönsége, a lejárata és a nonce-a is stimmel. Valódi RS256 kulcspárral,
 * a ventSSO discovery-, JWKS- és token-végpontját hamisítva — külső hívás nincs.
 */
beforeEach(function () {
    Cache::flush();
    $this->sso = FakeVentSso::install();
});

function sign_in_with(FakeVentSso $sso, array $id = [], array $access = []): mixed
{
    $sso->respondWith($sso->idToken($id), $sso->accessToken($access));

    return app(OidcSignIn::class)->complete('the-code', 'the-verifier', 'the-nonce', 'https://pay.example/auth/callback');
}

it('az érvényes tokenpárból identitás lesz, a szerepkörök a hozzáférési tokenből', function () {
    $signedIn = sign_in_with($this->sso, access: ['resource_access' => ['ventpay' => ['roles' => ['superadmin', 'viewer']]]]);

    expect($signedIn->identity->subject)->toBe('user-42')
        ->and($signedIn->identity->email)->toBe('anna@example.test')
        ->and($signedIn->identity->roles)->toBe(['owner', 'readonly']);
});

it('a kódcserét client_secret_basic-kel és a PKCE verifierrel kéri', function () {
    sign_in_with($this->sso);

    Http::assertSent(fn ($request) => $request->url() === FakeVentSso::ISSUER.'/oauth/token'
        && $request['grant_type'] === 'authorization_code'
        && $request['code_verifier'] === 'the-verifier'
        && $request['redirect_uri'] === 'https://pay.example/auth/callback'
        && $request->hasHeader('Authorization', 'Basic '.base64_encode('client-uuid:the-secret')));
});

it('rossz kibocsátójú tokent elutasít', function () {
    sign_in_with($this->sso, id: ['iss' => 'https://evil.example']);
})->throws(InvalidSsoToken::class, 'wrong issuer');

it('más kliensnek kiadott tokent elutasít (audience)', function () {
    sign_in_with($this->sso, id: ['aud' => 'ventmail']);
})->throws(InvalidSsoToken::class, 'wrong audience');

it('más kliensnek kiadott HOZZÁFÉRÉSI tokent is elutasít', function () {
    sign_in_with($this->sso, access: ['aud' => 'ventmail']);
})->throws(InvalidSsoToken::class, 'wrong audience');

it('több közönség esetén az azp-nek ennek a kliensnek kell lennie', function () {
    sign_in_with($this->sso, id: ['aud' => ['client-uuid', 'ventmail'], 'azp' => 'ventmail']);
})->throws(InvalidSsoToken::class, 'authorized party');

it('lejárt tokent elutasít (a 60 mp-es türelmen túl)', function () {
    sign_in_with($this->sso, id: ['exp' => time() - 120, 'iat' => time() - 3720]);
})->throws(InvalidSsoToken::class, 'expired');

it('a türelmi időn belül lejárt tokent még elfogadja (órakülönbség)', function () {
    expect(sign_in_with($this->sso, id: ['exp' => time() - 30])->identity->subject)->toBe('user-42');
});

it('idegen kulccsal aláírt tokent elutasít', function () {
    $this->sso->respondWith($this->sso->idToken([], foreignKey: true), $this->sso->accessToken());

    app(OidcSignIn::class)->complete('c', 'v', 'the-nonce', 'https://pay.example/auth/callback');
})->throws(InvalidSsoToken::class);

it('alg=none tokent elutasít', function () {
    $header = rtrim(strtr(base64_encode('{"alg":"none","typ":"JWT"}'), '+/', '-_'), '=');
    $body = rtrim(strtr(base64_encode((string) json_encode(['iss' => FakeVentSso::ISSUER, 'aud' => 'client-uuid', 'sub' => 'x', 'exp' => time() + 60, 'nonce' => 'the-nonce'])), '+/', '-_'), '=');
    $this->sso->respondWith($header.'.'.$body.'.', $this->sso->accessToken());

    app(OidcSignIn::class)->complete('c', 'v', 'the-nonce', 'https://pay.example/auth/callback');
})->throws(InvalidSsoToken::class);

it('HS256-tal, a nyilvános kulccsal mint titokkal aláírt tokent elutasít', function () {
    $forged = JWT::encode(['iss' => FakeVentSso::ISSUER, 'aud' => 'client-uuid', 'sub' => 'x', 'exp' => time() + 60, 'nonce' => 'the-nonce'], $this->sso->publicPem(), 'HS256', FakeVentSso::KID);
    $this->sso->respondWith($forged, $this->sso->accessToken());

    app(OidcSignIn::class)->complete('c', 'v', 'the-nonce', 'https://pay.example/auth/callback');
})->throws(InvalidSsoToken::class);

it('más nonce-ú ID tokent elutasít (visszajátszás)', function () {
    sign_in_with($this->sso, id: ['nonce' => 'someone-elses']);
})->throws(InvalidSsoToken::class, 'nonce mismatch');

it('ha a két token más alanyé, elutasít', function () {
    sign_in_with($this->sso, access: ['sub' => 'user-99']);
})->throws(InvalidSsoToken::class, 'another subject');

it('ismeretlen kid esetén egyszer újrakéri a JWKS-t (kulcsrotáció)', function () {
    app(OidcSignIn::class)->authorizationUrl(app(OidcSignIn::class)->begin('https://pay.example/cb'));
    // Prime the JWKS cache with the old key set, then rotate.
    sign_in_with($this->sso);
    $this->sso->rotate();

    expect(sign_in_with($this->sso)->identity->subject)->toBe('user-42');
});

it('a megtagadott kódcsere hibakódját adja, a választ nem', function () {
    // No tokens set: the fake token endpoint refuses with invalid_grant and a description.
    try {
        app(OidcSignIn::class)->complete('c', 'v', 'n', 'https://pay.example/cb');
        $this->fail('no exception');
    } catch (SsoUnavailable $e) {
        expect($e->getMessage())->toContain('invalid_grant')->not->toContain('user-42');
    }
});

it('kliens-titok nélkül nem cserél kódot', function () {
    config()->set('ventpay.identity.oidc.client_secret', null);

    app(OidcSignIn::class)->complete('c', 'v', 'n', 'https://pay.example/cb');
})->throws(SsoUnavailable::class, 'VENTSSO_CLIENT_SECRET');

it('a discovery-nek a kért kibocsátót kell neveznie', function () {
    $this->sso->discoveryNames('https://other.example');

    app(OidcSignIn::class)->authorizationUrl(app(OidcSignIn::class)->begin('https://pay.example/cb'));
})->throws(SsoUnavailable::class, 'another issuer');

it('az authorizációs URL a discovery végpontjára mutat, a ventSSO valódi útvonalára', function () {
    $url = app(OidcSignIn::class)->authorizationUrl(app(OidcSignIn::class)->begin('https://pay.example/cb'));

    expect($url)->toStartWith(FakeVentSso::ISSUER.'/oauth/authorize?')
        ->and($url)->toContain('client_id=client-uuid');
});

it('a hozzájárult számlázási claimekből számlázási profil lesz', function () {
    $billing = sign_in_with($this->sso, id: [
        'company_name' => 'Példa Kft.',
        'tax_number' => '12345678-1-42',
        'billing_address' => ['street_address' => 'Fő utca 1.', 'locality' => 'Budapest', 'postal_code' => '1011', 'country' => 'HU'],
    ])->billing;

    expect($billing->companyName)->toBe('Példa Kft.')
        ->and($billing->taxNumber)->toBe('12345678-1-42')
        ->and($billing->address['country'])->toBe('HU')
        ->and($billing->missingForBusiness())->toBe([]);
});

it('hozzájárulás nélkül a profil üres, és a checkout tudja, mit kérjen', function () {
    $billing = sign_in_with($this->sso)->billing;

    expect($billing->isEmpty())->toBeTrue()
        ->and($billing->missingForBusiness())->toBe(['billing_address', 'company_name', 'tax_number']);
});

it('kibocsátó megadásával a JWKS-ellenőrző az SsoTokenVerifier, nem a fejlesztői', function () {
    expect(app(SsoTokenVerifier::class))->toBeInstanceOf(VentSsoOidc::class);
});

it('az SsoTokenVerifier szerepkört nem ad az ID tokenből', function () {
    $identity = app(SsoTokenVerifier::class)->verify($this->sso->idToken(['resource_access' => ['ventpay' => ['roles' => ['superadmin']]]]));

    expect($identity->subject)->toBe('user-42')->and($identity->roles)->toBe([]);
});

it('élesben http végpontot nem fogad el a discoveryből (a titok és a JWKS titkosítatlanul utazna)', function () {
    app()->detectEnvironment(fn () => 'production');
    config()->set('ventpay.family.ventsso_issuer', 'http://sso.example');

    app(OidcSignIn::class)->begin('https://pay.example/cb');
})->throws(SsoUnavailable::class, 'https');

it('ismeretlen kid esetén kid-enként percenként legfeljebb egyszer kéri újra a JWKS-t', function () {
    // Vemoa M3.4 security review: the budget is per `kid` (with a small
    // global ceiling), so one invented kid cannot keep a real rotation out
    // until the cache expires — a second, genuine rotation in the same
    // minute is fetched; the SAME unknown kid again is not.
    sign_in_with($this->sso);
    $this->sso->rotate();
    expect(sign_in_with($this->sso)->identity->subject)->toBe('user-42');

    $this->sso->rotate();
    $fetches = fn () => collect(Http::recorded())->filter(fn ($pair) => str_ends_with($pair[0]->url(), '/jwks.json'))->count();
    $before = $fetches();

    expect(sign_in_with($this->sso)->identity->subject)->toBe('user-42')
        ->and($fetches())->toBe($before + 1);

    // An id token signed with a key nobody publishes, under a kid already
    // tried this minute: refused, without another fetch.
    $this->sso->respondWith($this->sso->idToken(foreignKey: true), $this->sso->accessToken());
    $after = $fetches();

    expect(fn () => app(OidcSignIn::class)->complete('the-code', 'the-verifier', 'the-nonce', 'https://pay.example/auth/callback'))
        ->toThrow(InvalidSsoToken::class)
        ->and($fetches())->toBe($after);
});

it('a kid nélküli hozzáférési tokent (Passport) a ventSSO egyetlen kulcsával ellenőrzi', function () {
    // Élesben (2026-10-13) minden belépés elbukott: „"kid" empty".
    expect(sign_in_with($this->sso)->identity->subject)->toBe('user-42');
});

it('a kid nélküli, idegen kulccsal aláírt hozzáférési tokent elutasítja', function () {
    $this->sso->respondWith($this->sso->idToken(), $this->sso->accessToken(foreignKey: true));

    expect(fn () => app(OidcSignIn::class)->complete('the-code', 'the-verifier', 'the-nonce', 'https://pay.example/auth/callback'))
        ->toThrow(InvalidSsoToken::class);
});

it('a kid nélküli, saját kulccsal aláírt, de LEJÁRT hozzáférési tokent elutasítja — nem próbál tovább', function () {
    // A kulcsonkénti próba csak rossz ALÁÍRÁSNÁL lép tovább; a lejárat azonnal bukik.
    $this->sso->respondWith($this->sso->idToken(), $this->sso->accessToken(['exp' => time() - 600]));

    expect(fn () => app(OidcSignIn::class)->complete('the-code', 'the-verifier', 'the-nonce', 'https://pay.example/auth/callback'))
        ->toThrow(InvalidSsoToken::class);
});

it('a kid nélküli HS256-os tokent a publikus kulccsal mint HMAC-titokkal sem fogadja el (algoritmus-összekeverés)', function () {
    $forged = JWT::encode([
        'aud' => 'client-uuid', 'sub' => 'user-42', 'iat' => time(), 'exp' => time() + 3600,
        'resource_access' => ['ventpay' => ['roles' => ['superadmin']]],
    ], $this->sso->publicPem(), 'HS256');

    $this->sso->respondWith($this->sso->idToken(), $forged);

    expect(fn () => app(OidcSignIn::class)->complete('the-code', 'the-verifier', 'the-nonce', 'https://pay.example/auth/callback'))
        ->toThrow(InvalidSsoToken::class);
});
