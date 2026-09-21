<?php

declare(strict_types=1);

use App\Modules\Admin\Domain\AdminSessionUnavailable;
use App\Modules\Admin\Http\Middleware\RequireAdminSession;
use App\Modules\Identity\Domain\SsoIdentity;
use Tests\Concerns\RefreshesSchema;

uses(RefreshesSchema::class);

/**
 * Az admin felület senkit nem léptet be — és ezt nem elhallgatja, hanem
 * kimondja.
 *
 * A platform hetedik szabálya a ventSSO-t nevezi meg az identitás gazdájának,
 * és a `GuestGuard` ugyanezt mondja kódban: egy szándékosan úgy megírt guard,
 * ami SOHA nem tud felhasználót adni, épp azért, hogy egy lokális jelszóút
 * véletlenül se kerüljön vissza.
 *
 * Amit ez a packet hozzátesz, az nem kerülőút, hanem a hiány megnevezése. A
 * böngészős munkamenethez OIDC authorization-code folyamat kell a ventSSO
 * ellen, ahhoz pedig egy regisztrált kliens — azonosító, titok és
 * visszairányítási cím —, amit csak a tulajdonos tud létrehozni.
 *
 * **És egy fejlesztői kerülőút lenne a legrosszabb megoldás.** Egy admin
 * felület, ami beenged valakit, mert a környezet „nem éles", egyetlen
 * környezeti változóra van attól, hogy élesben is beengedje — és amit őriz, az
 * minden ügyfél számlázási adata. Az identitásszolgáltató hiánya tehát az
 * admin felület KIMARADÁSA, nem ok arra, hogy ne legyen identitás.
 */
it('ventSSO KIBOCSÁTÓ nélkül az admin felület KIMARAD, nem enged be', function () {
    config()->set('ventpay.family.ventsso_issuer', null);

    $this->withoutExceptionHandling();

    expect(fn () => $this->get('/admin'))
        ->toThrow(AdminSessionUnavailable::class, 'ventSSO');
});

it('a két hiány KÜLÖN van tartva — a kettő nem ugyanaz a probléma', function () {
    // „Nincs kibocsátó" egy olyan telepítés, ami senkit nem tud hitelesíteni,
    // és a tulajdonost kéri. „Nincs bejelentkezve" egy lejárt munkamenet, ami
    // egy embert kér. Egy üzenetbe olvasztva valaki egy olyan telepítésen
    // keresné a bejelentkezési űrlapot, ahol semmi nincs mögötte.
    config()->set('ventpay.family.ventsso_issuer', 'https://sso.example');

    $this->withoutExceptionHandling();

    try {
        $this->get('/admin');
    } catch (AdminSessionUnavailable $e) {
        expect($e->reason)->toBe(AdminSessionUnavailable::NOT_SIGNED_IN);
    }

    config()->set('ventpay.family.ventsso_issuer', null);

    try {
        $this->get('/admin');
    } catch (AdminSessionUnavailable $e) {
        expect($e->reason)->toBe(AdminSessionUnavailable::NOT_CONFIGURED);
    }
});

it('NINCS olyan útvonal, ami identitást állítana be', function () {
    // A tesztek közvetlenül a munkamenetbe írnak, és ez nem bejárat: ahhoz
    // egy ÚTVONAL kellene, ami ezt megteszi. Ez a teszt az, ami megakadályozza,
    // hogy egy ilyen útvonal csendben megszülessen — mert ha megszületik, a
    // fenti két teszt attól még zöld marad.
    $routes = collect(app('router')->getRoutes())
        ->map(fn ($route): string => $route->uri())
        ->filter(fn (string $uri): bool => str_contains($uri, 'login')
            || str_contains($uri, 'sign-in')
            || str_contains($uri, 'auth/callback'))
        ->values()
        ->all();

    expect($routes)->toBe(
        [],
        'Bejelentkezési útvonal született a ventPay-ben. Az identitás a ventSSO-é: '
        .implode(', ', $routes)
    );
});

it('a ventSSO identitással a képernyő BETÖLT', function () {
    config()->set('ventpay.family.ventsso_issuer', 'https://sso.example');

    $response = $this
        ->withSession([RequireAdminSession::SESSION_KEY => new SsoIdentity(
            subject: 'sso-anna',
            email: 'anna@example.test',
            name: 'Anna',
        )])
        ->get('/admin');

    $response->assertOk();
});

it('a képernyő a SAJÁT nevén érkezik, az identitással a megosztott propokban', function () {
    config()->set('ventpay.family.ventsso_issuer', 'https://sso.example');

    $this
        ->withSession([RequireAdminSession::SESSION_KEY => new SsoIdentity(
            subject: 'sso-anna',
            email: 'anna@example.test',
            name: 'Anna',
        )])
        ->get('/admin')
        ->assertInertia(fn ($page) => $page
            ->component('Dashboard')
            ->where('identity.name', 'Anna')
            ->where('identity.subject', 'sso-anna')
        );
});

it('a képernyő FORMÁZOTT összeget kap, nem nyers számot', function () {
    // A `CLAUDE.md` 11. pontja: a frontend pénzt nem számol, és minden összeg
    // formázva érkezik. Ez nem kényelem — egy frontend, ami formáz, ismeri a
    // deviza kitevőjét, és onnantól tévedhet is benne. A HUF két tizedessel
    // százszoros hiba, kiírva annak, akinek pont az a dolga, hogy észrevegye.
    config()->set('ventpay.family.ventsso_issuer', 'https://sso.example');

    $this
        ->withSession([RequireAdminSession::SESSION_KEY => new SsoIdentity('sso-anna')])
        ->get('/admin')
        ->assertInertia(fn ($page) => $page
            ->has('revenue.monthly.formatted')
            ->has('revenue.monthly.minor')
            ->where('revenue.monthly.currency', 'HUF')
        );
});

it('a főkönyv állapotát a képernyő KIMONDJA, nem elhallgatja', function () {
    // `LEDGER_AUTHORITATIVE=false` mellett minden szám származtatott, nem a
    // nyilvántartás alapja. Enélkül a jelölés nélkül egy ilyen szám elhangzik
    // egy vezetői ülésen.
    config()->set('ventpay.family.ventsso_issuer', 'https://sso.example');
    config()->set('ventpay.live.ledger_authoritative', false);

    $this
        ->withSession([RequireAdminSession::SESSION_KEY => new SsoIdentity('sso-anna')])
        ->get('/admin')
        ->assertInertia(fn ($page) => $page->where('provisional', true));
});

it('az ÉLES KAPCSOLÓK látszanak — itt veszi észre valaki, hogy a számlázás egy hete áll', function () {
    config()->set('ventpay.family.ventsso_issuer', 'https://sso.example');

    $this
        ->withSession([RequireAdminSession::SESSION_KEY => new SsoIdentity('sso-anna')])
        ->get('/admin')
        ->assertInertia(fn ($page) => $page
            ->where('switches.payments', false)
            ->where('switches.invoicing', false)
            ->where('switches.fx', false)
        );
});
