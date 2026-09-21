<?php

declare(strict_types=1);

use App\Modules\Admin\Application\AdminScope;
use App\Modules\Admin\Http\Middleware\RequireAdminSession;
use App\Modules\Identity\Domain\SsoIdentity;
use App\Modules\Platform\Infrastructure\Eloquent\Tenant;
use Tests\Concerns\RefreshesSchema;

uses(RefreshesSchema::class);

/**
 * Az admin felület senkit nem léptet be, és nem mindenkit enged mindenhová.
 *
 * A platform hetedik szabálya a ventSSO-t nevezi meg az identitás gazdájának,
 * a `GuestGuard` pedig kódban is kimondja: egy szándékosan úgy megírt guard,
 * ami SOHA nem tud felhasználót adni, épp azért, hogy egy lokális jelszóút
 * véletlenül se kerüljön vissza.
 *
 * **És a hitelesítés nem jogosultság.** Az első alakom egyetlen kérdést tett
 * fel — van-e identitás —, ami bármely ventSSO-alanynak, bármilyen
 * szerepkörrel vagy szerepkör nélkül, odaadta volna a teljes bevételi képet és
 * az éles kapcsolók állapotát. A második reviewer az API mellé tette, ahol
 * ugyanaz az adat `scope:reporting.read` mögött van. Tulajdonosi döntés
 * (2026-09-21): **képernyőnkénti szerepkör**.
 */
beforeEach(function () {
    // A SZERVER VISELKEDÉSE A TÁRGY, nem az asset-pipeline. A `@vite`
    // direktíva épített manifestet keres, ami a CI-ban nincs — ott nem fut
    // frontend-build, mert a privát csomagokhoz `NPM_TOKEN` kell, és az a
    // tulajdonos lépése (HUMAN-QUEUE #56). Enélkül minden ilyen teszt
    // 500-at kapna, és azt mérné, hogy lefutott-e a `npm run build`.
    //
    // A képernyők valódi renderelését a Playwright fogja mérni, a
    // képernyők packetjével együtt — ott a build a teszt előfeltétele, nem
    // a mellékhatása.
    $this->withoutVite();

    config()->set('ventpay.family.ventsso_issuer', 'https://sso.example');

    $this->tenant = Tenant::create([
        'slug' => 'admin-alpha', 'name' => 'Alpha Kft.', 'timezone' => 'Europe/Budapest',
    ]);
});

/**
 * Egy bejelentkezett admin, megadott szerepkörökkel.
 *
 * @param  list<string>  $roles
 * @return array<string, mixed>
 */
function signed_in(array $roles = ['admin'], ?string $tenantId = null): array
{
    $session = [RequireAdminSession::SESSION_KEY => new SsoIdentity(
        subject: 'sso-anna',
        email: 'anna@example.test',
        name: 'Anna',
        roles: $roles,
    )];

    if ($tenantId !== null) {
        $session[AdminScope::SESSION_KEY] = $tenantId;
    }

    return $session;
}

it('ventSSO KIBOCSÁTÓ nélkül az admin felület KIMARAD, nem enged be', function () {
    config()->set('ventpay.family.ventsso_issuer', null);

    $this->get('/admin')
        ->assertStatus(503)
        ->assertInertia(fn ($page) => $page->component('Unavailable')->where('reason', 'noSso'));
});

it('az ÜRES kibocsátó is hiányzó kibocsátó', function () {
    // `VENTSSO_ISSUER=` egy env fájlban — a félig kitöltött telepítés
    // legvalószínűbb alakja — üres STRINGként érkezik a configba. Az első
    // alakom `is_string()`-gel nézte, tehát ezt beállítottnak olvasta, és
    // „nincs bejelentkezve"-t mondott egy olyan telepítésen, ahol SENKI nem
    // tud bejelentkezni. Pont az a tévedés, aminek a megelőzésére a két
    // üzenet született.
    config()->set('ventpay.family.ventsso_issuer', '   ');

    $this->get('/admin')
        ->assertStatus(503)
        ->assertInertia(fn ($page) => $page->where('reason', 'noSso'));
});

it('identitás nélkül 401, nem 500 — a visszautasítás válasz, nem hiba', function () {
    // Kivételként minden hitelesítetlen kérés — crawler, monitor, szkenner —
    // ERROR sort írna a naplóba, és a kimaradás megkülönböztethetetlen lenne
    // egy valódi hibától. Debug módban ráadásul stack trace-t szolgálna ki.
    $this->get('/admin')
        ->assertStatus(401)
        ->assertInertia(fn ($page) => $page->where('reason', 'signedOut'));
});

it('SZEREPKÖR NÉLKÜLI identitás nem lát semmit', function () {
    $this->withSession(signed_in(roles: []))
        ->get('/admin')
        ->assertStatus(403)
        ->assertInertia(fn ($page) => $page->where('reason', 'forbidden'));
});

it('a PLATFORM nézethez `owner` kell — `admin` nem elég', function () {
    // Ez az egyetlen képernyő a rendszerben, ami egynél több ügyfél számait
    // teszi egy ember elé. A szerepkör, ami látja, az, amelyik amúgy is
    // mindet birtokolja.
    $this->withSession(signed_in(roles: ['admin']))
        ->get('/admin/platform')
        ->assertStatus(403);

    $this->withSession(signed_in(roles: ['owner']))
        ->get('/admin/platform')
        ->assertOk();
});

it('a szerepkör-rangsor FELFELÉ teljesít — az owner mindent olvas', function () {
    // Nem halmaz-tagság: egy `owner`, aki nincs külön `readonly`-nak is
    // felsorolva, ugyanúgy olvassa a bérlői képernyőt. Ezt senkinek nem kéne
    // felsorolnia.
    $this->withSession(signed_in(roles: ['owner'], tenantId: $this->tenant->id))
        ->get('/admin')
        ->assertOk();
});

it('NINCS olyan útvonal, ami identitást ÍRNA a munkamenetbe', function () {
    // Az első alakom három karakterláncra illesztett útvonal-URI-kat
    // (`login`, `sign-in`, `auth/callback`) — egy `/admin/sso/return` nevű
    // callback simán átment volna rajta. Most azt méri, ami számít: KI ÍRJA
    // a munkamenet-kulcsot. A callback packet ezt a tesztet fogja átírni, és
    // pont ez a szándék: az a pillanat, amikor a jogosultságról dönteni kell.
    $writers = [];

    $finder = new RecursiveIteratorIterator(
        new RecursiveDirectoryIterator(base_path('app'))
    );

    foreach ($finder as $file) {
        if (! $file->isFile() || $file->getExtension() !== 'php') {
            continue;
        }

        // A middleware maga deklarálja és olvassa a kulcsot, nem írja.
        if (str_contains($file->getPathname(), 'RequireAdminSession.php')) {
            continue;
        }

        $contents = (string) file_get_contents($file->getPathname());

        if (preg_match('/put\(\s*RequireAdminSession::SESSION_KEY/', $contents) === 1) {
            $writers[] = $file->getFilename();
        }
    }

    expect($writers)->toBe(
        [],
        'Valami identitást ír az admin munkamenetbe. Az identitás a ventSSO-é — '
        .'és ha ez a callback packet, akkor a jogosultságról is dönteni kell: '
        .implode(', ', $writers)
    );
});

it('BÉRLŐ NÉLKÜL nem nullát mutat, hanem a választást kéri', function () {
    // A legfontosabb, amit a review talált. Minden szám a row level security
    // mögül jön, ami kötetlen bérlő mellett SEMMIVEL válaszol — tehát a
    // képernyő minden telepítésen 0 Ft-ot és 0 előfizetést mutatott volna
    // annak, akinek pont az a dolga, hogy a nullát észrevegye.
    $this->withSession(signed_in())
        ->get('/admin')
        ->assertOk()
        ->assertInertia(fn ($page) => $page
            ->where('tenant', null)
            ->has('tenants')
            // És a számok NINCSENEK ott. Nem nullák — hiányoznak.
            ->missing('revenue')
        );
});

it('BÉRLŐVEL a képernyő a saját nevén érkezik, formázott összegekkel', function () {
    $this->withSession(signed_in(tenantId: $this->tenant->id))
        ->get('/admin')
        ->assertOk()
        ->assertInertia(fn ($page) => $page
            ->component('Dashboard')
            ->where('tenant', $this->tenant->id)
            ->where('identity.name', 'Anna')
            ->has('revenue.monthly.formatted')
            ->where('revenue.monthly.currency', 'HUF')
        );
});

it('a bérlőválasztás POST, és csak LÉTEZŐ bérlőt fogad el', function () {
    // A választás minden későbbi képernyő adatbázis-kötését eldönti, tehát
    // egy ellenőrizetlen azonosító azt jelentené, hogy egy bejelentkezett
    // adminisztrátor bármilyen sztringet köthet.
    $this->withSession(signed_in())
        ->post('/admin/tenant', ['tenant' => 'nincs-ilyen'])
        ->assertRedirect();

    expect(session(AdminScope::SESSION_KEY))->toBeNull();

    $this->withSession(signed_in())
        ->post('/admin/tenant', ['tenant' => $this->tenant->id])
        ->assertRedirect('/admin');

    expect(session(AdminScope::SESSION_KEY))->toBe($this->tenant->id);
});

it('a válasz NEM tárolható — bevételi számok nem maradnak a lemezen', function () {
    $this->withSession(signed_in(tenantId: $this->tenant->id))
        ->get('/admin')
        ->assertHeader('Cache-Control', 'no-store, private');
});

it('az ÉLES KAPCSOLÓK látszanak — itt veszi észre valaki, hogy a számlázás egy hete áll', function () {
    $this->withSession(signed_in(tenantId: $this->tenant->id))
        ->get('/admin')
        ->assertInertia(fn ($page) => $page
            ->where('switches.payments', false)
            ->where('switches.invoicing', false)
            ->where('provisional', true)
        );
});
