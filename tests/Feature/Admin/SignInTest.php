<?php

declare(strict_types=1);

use App\Modules\Admin\Application\AdminScope;
use App\Modules\Admin\Http\Middleware\RequireAdminSession;
use App\Modules\Identity\Domain\SsoIdentity;
use App\Modules\Platform\Infrastructure\Eloquent\Tenant;
use Illuminate\Support\Facades\Cache;
use Tests\Concerns\RefreshesSchema;
use Tests\Support\FakeVentSso;

uses(RefreshesSchema::class);

/**
 * Az admin belépése a ventSSO-n át: a callback az EGYETLEN, ami identitást ír
 * a munkamenetbe, és csak ellenőrzött tokenből. A szerepkör-mátrix a ventSSO
 * `ventpay` kliensének szerepköreit (superadmin / finance / viewer) méri a
 * képernyők szerepkör-követelményein.
 */
beforeEach(function () {
    $this->withoutVite();
    Cache::flush();
    $this->sso = FakeVentSso::install();
    $this->tenant = Tenant::create(['slug' => 'signin-alpha', 'name' => 'Alpha Kft.', 'timezone' => 'Europe/Budapest']);
});

/**
 * A full round trip: /auth/login → (ventSSO) → /auth/callback.
 *
 * @param  list<string>  $roles  ventSSO client roles
 */
function sign_in_as(object $test, array $roles, string $to = '/admin'): mixed
{
    $login = $test->get('/auth/login?to='.urlencode($to));
    parse_str((string) parse_url((string) $login->headers->get('Location'), PHP_URL_QUERY), $query);

    $test->sso->respondWith(
        $test->sso->idToken(['nonce' => $query['nonce']]),
        $test->sso->accessToken(['resource_access' => ['ventpay' => ['roles' => $roles]]]),
    );

    return $test->get('/auth/callback?'.http_build_query(['code' => 'abc', 'state' => $query['state']]));
}

it('a /auth/login a ventSSO authorize végpontjára küld, PKCE-vel, state-tel, nonce-szal', function () {
    $response = $this->get('/auth/login');

    $location = (string) $response->headers->get('Location');
    parse_str((string) parse_url($location, PHP_URL_QUERY), $query);

    $response->assertRedirect();
    expect($location)->toStartWith(FakeVentSso::ISSUER.'/oauth/authorize?')
        ->and($query['client_id'])->toBe('client-uuid')
        ->and($query['redirect_uri'])->toBe(url('/auth/callback'))
        ->and($query['code_challenge_method'])->toBe('S256')
        ->and($query['state'])->not->toBeEmpty()
        ->and($query['nonce'])->not->toBeEmpty();
});

it('az érvényes callback identitást ír a munkamenetbe, és a kért oldalra visz', function () {
    sign_in_as($this, ['finance'], '/admin/payments')->assertRedirect('/admin/payments');

    $identity = session(RequireAdminSession::SESSION_KEY);
    expect($identity)->toBeInstanceOf(SsoIdentity::class)
        ->and($identity->subject)->toBe('user-42')
        ->and($identity->roles)->toBe(['finance']);
});

it('a törtszámú lejárat (ventSSO: lcobucci/jwt, mikroszekundummal) érvényes — RFC 7519 NumericDate', function () {
    // Élesben így bukott el minden belépés (2026-10-13): „ID token rejected:
    // no expiry", mert az ellenőrzés egész számot várt.
    $login = $this->get('/auth/login');
    parse_str((string) parse_url((string) $login->headers->get('Location'), PHP_URL_QUERY), $query);
    $this->sso->respondWith(
        $this->sso->idToken(['nonce' => $query['nonce'], 'iat' => time() + 0.25, 'exp' => time() + 3600.123456]),
        $this->sso->accessToken(),
    );

    $this->get('/auth/callback?code=abc&state='.$query['state'])->assertRedirect();

    expect(session(RequireAdminSession::SESSION_KEY))->toBeInstanceOf(SsoIdentity::class);
});

it('idegen state-tel a callback semmit nem ír (login CSRF)', function () {
    $this->get('/auth/login');
    $this->sso->respondWith($this->sso->idToken(), $this->sso->accessToken());

    $this->get('/auth/callback?code=abc&state=forged')->assertStatus(400);

    expect(session(RequireAdminSession::SESSION_KEY))->toBeNull();
});

it('a callback egyszer használható: ugyanaz a state másodszor üres kézzel jön vissza', function () {
    $login = $this->get('/auth/login');
    parse_str((string) parse_url((string) $login->headers->get('Location'), PHP_URL_QUERY), $query);
    $this->sso->respondWith($this->sso->idToken(['nonce' => $query['nonce']]), $this->sso->accessToken());

    $this->get('/auth/callback?code=abc&state='.$query['state'])->assertRedirect('/admin');
    $this->flushSession();
    $this->get('/auth/callback?code=abc&state='.$query['state'])->assertStatus(400);
});

it('rossz kibocsátójú token a callbackben: 401, és nincs munkamenet', function () {
    $login = $this->get('/auth/login');
    parse_str((string) parse_url((string) $login->headers->get('Location'), PHP_URL_QUERY), $query);
    $this->sso->respondWith($this->sso->idToken(['nonce' => $query['nonce'], 'iss' => 'https://evil.example']), $this->sso->accessToken());

    $this->get('/auth/callback?code=abc&state='.$query['state'])
        ->assertStatus(401)
        ->assertInertia(fn ($page) => $page->component('Unavailable')->where('reason', 'signInFailed'));

    expect(session(RequireAdminSession::SESSION_KEY))->toBeNull();
});

it('lejárt token a callbackben: 401', function () {
    $login = $this->get('/auth/login');
    parse_str((string) parse_url((string) $login->headers->get('Location'), PHP_URL_QUERY), $query);
    $this->sso->respondWith($this->sso->idToken(['nonce' => $query['nonce'], 'exp' => time() - 600]), $this->sso->accessToken());

    $this->get('/auth/callback?code=abc&state='.$query['state'])->assertStatus(401);
});

it('ha a ventSSO a belépést elutasította (error=access_denied), nincs csere', function () {
    $login = $this->get('/auth/login');
    parse_str((string) parse_url((string) $login->headers->get('Location'), PHP_URL_QUERY), $query);

    $this->get('/auth/callback?error=access_denied&state='.$query['state'])->assertStatus(400);
});

it('a "to" csak saját útvonal lehet (open redirect)', function (string $to) {
    sign_in_as($this, ['finance'], $to)->assertRedirect('/admin');
})->with(['https://evil.example', '//evil.example', '/\\evil.example']);

it('kibocsátó nélkül a belépés nem indul: 503', function () {
    config()->set('ventpay.family.ventsso_issuer', null);

    $this->get('/auth/login')->assertStatus(503);
});

it('a kilépés törli a munkamenetet, és a ventSSO end_session végpontjára visz', function () {
    sign_in_as($this, ['finance']);

    $response = $this->post('/auth/logout');

    expect((string) $response->headers->get('Location'))->toStartWith(FakeVentSso::ISSUER.'/oauth/logout?id_token_hint=')
        ->and(session(RequireAdminSession::SESSION_KEY))->toBeNull();
});

it('kijelentkezve a képernyő a belépés útját adja', function () {
    $this->get('/admin/payments')->assertRedirect('/auth/login?to=%2Fadmin%2Fpayments');
});

/*
 * A szerepkör-mátrix: ventSSO kliens-szerepkör × képernyő.
 * viewer → readonly, finance → finance, superadmin → owner.
 */
dataset('role matrix', [
    'viewer: irányítópult' => [['viewer'], '/admin', 200],
    'viewer: fizetések NEM' => [['viewer'], '/admin/payments', 403],
    'viewer: ügyfelek NEM' => [['viewer'], '/admin/customers', 403],
    'viewer: platform NEM' => [['viewer'], '/admin/platform', 403],
    'finance: irányítópult' => [['finance'], '/admin', 200],
    'finance: fizetések' => [['finance'], '/admin/payments', 200],
    'finance: főkönyv' => [['finance'], '/admin/ledger', 200],
    'finance: audit NEM' => [['finance'], '/admin/audit', 403],
    'finance: platform NEM' => [['finance'], '/admin/platform', 403],
    'superadmin: fizetések' => [['superadmin'], '/admin/payments', 200],
    'superadmin: audit' => [['superadmin'], '/admin/audit', 200],
    'superadmin: platform' => [['superadmin'], '/admin/platform', 200],
    'superadmin: konnektorok' => [['superadmin'], '/admin/connectors', 200],
    'ismeretlen szerepkör: semmi' => [['root'], '/admin', 403],
    'szerepkör nélkül: semmi' => [[], '/admin', 403],
]);

it('szerepkör-mátrix', function (array $roles, string $path, int $status) {
    sign_in_as($this, $roles);
    $this->withSession([AdminScope::SESSION_KEY => $this->tenant->id]);

    $this->get($path)->assertStatus($status);
})->with('role matrix');

it('ventSSO-kijelentkezés nélküli kilépés oldalon áll meg, nem visz vissza csendben a belépésbe', function () {
    // Második review (v1.3.1): a `/` most az /admin-on át a belépésre visz, és
    // élő ventSSO-munkamenettel ez azonnal újra beléptetne.
    $this->post('/auth/logout')->assertRedirect(url('/auth/signed-out'));

    $this->get('/auth/signed-out')
        ->assertOk()
        ->assertInertia(fn ($page) => $page->component('Unavailable')->where('reason', 'loggedOut'));
});

it('az admin munkamenetnek abszolút lejárata van: utána újra be kell lépni', function () {
    sign_in_as($this, ['finance']);
    $this->withSession([AdminScope::SESSION_KEY => $this->tenant->id]);
    $this->get('/admin/payments')->assertOk();

    $this->travel(config('ventpay.identity.oidc.max_session_hours') * 60 + 1)->minutes();

    $this->get('/admin/payments')->assertRedirect('/auth/login?to=%2Fadmin%2Fpayments');
    expect(session(RequireAdminSession::SESSION_KEY))->toBeNull();
});
