<?php

declare(strict_types=1);

use App\Modules\Admin\Application\AdminScope;
use App\Modules\Admin\Http\Middleware\RequireAdminSession;
use App\Modules\Admin\Http\Middleware\ShareAdminContext;
use App\Modules\Identity\Domain\SsoIdentity;
use App\Modules\Platform\Infrastructure\Eloquent\Tenant;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Str;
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
    $session = [RequireAdminSession::SIGNED_IN_AT => time(), RequireAdminSession::SESSION_KEY => new SsoIdentity(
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

it('identitás nélkül a böngészőt a belépésre irányítja, nem 500 — a visszautasítás válasz, nem hiba', function () {
    // Kivételként minden hitelesítetlen kérés — crawler, monitor, szkenner —
    // ERROR sort írna a naplóba, és a kimaradás megkülönböztethetetlen lenne
    // egy valódi hibától. Egy kijelentkezett böngésző a belépés útját kapja:
    // egyenesen oda, nem egy oldalt, amin egy gomb van.
    $this->get('/admin')->assertRedirect('/auth/login?to=%2Fadmin');
});

it('identitás nélkül az Inertia-navigáció teljes oldalbetöltéssel megy a belépésre', function () {
    // Egy XHR-re adott 302-t a böngésző a ventSSO felé követné, CORS-hibával.
    // With the asset version the client would send: without it Inertia's own
    // version check answers first, with a reload of the same page.
    $version = (string) app(ShareAdminContext::class)->version(request());

    $this->withHeaders(['X-Inertia' => 'true', 'X-Inertia-Version' => $version])->get('/admin/subscriptions')
        ->assertStatus(409)
        ->assertHeader('X-Inertia-Location', '/auth/login?to=%2Fadmin%2Fsubscriptions');
});

it('identitás nélkül az írás 401, nem átirányítás — a kérés teste nem veszhet el egy redirectben', function () {
    $this->post('/admin/tenant', ['tenant_id' => (string) $this->tenant->id])
        ->assertStatus(401)
        ->assertInertia(fn ($page) => $page->where('reason', 'signedOut'));
});

it('a gyökér az admin felületre visz', function () {
    $this->get('/')->assertRedirect('/admin');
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

it('EGYETLEN hely írja az identitást a munkamenetbe: az ellenőrzött ventSSO-callback', function () {
    // Az első alakom három karakterláncra illesztett útvonal-URI-kat
    // (`login`, `sign-in`, `auth/callback`) — egy `/admin/sso/return` nevű
    // callback simán átment volna rajta. Most azt méri, ami számít: KI ÍRJA
    // a munkamenet-kulcsot. A callback packet (deploy-test-mode) átírta:
    // a `SignInController` az egyetlen író, és csak a `VentSsoOidc` minden
    // ellenőrzésén átment token után ír (SignInTest). Egy második író itt bukik.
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

        // HÁROM ALAK, mert a kulcsot háromféleképp lehet írni, és a
        // szűkebb minta pont a legkényelmesebbet engedte át: a
        // `put(KONSTANS, …)`, a `session(['ventpay.admin.identity' => …])`
        // tömbös alak, és a literál a konstans helyett.
        $writes = '/(?:put|session)\s*\(\s*\[?\s*(?:RequireAdminSession::SESSION_KEY|AdminSessionKey::IDENTITY|'
            .preg_quote("'ventpay.admin.identity'", '/').'|'
            .preg_quote('"ventpay.admin.identity"', '/').')/';

        if (preg_match($writes, $contents) === 1) {
            $writers[] = $file->getFilename();
        }
    }

    expect($writers)->toBe(
        ['SignInController.php'],
        'Valami más is identitást ír az admin munkamenetbe. Az identitás a ventSSO-é, '
        .'és csak az ellenőrzött callback írhatja: '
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

it('wizardEnabled a kapcsolóval egyezik — alapból KI, a config bekapcsolásával IGAZ', function () {
    // `ShareAdminContext` saját megosztott propja (PR #99 review, item 5):
    // a nav-elem és a wizard útvonalai is ugyanezt a kapcsolót olvassák
    // (`RequireWizardEnabled`), de ez a KÉPERNYŐ oldaláról mért kontraktus —
    // soha nem egy második igazságforrás.
    $this->withSession(signed_in(tenantId: $this->tenant->id))
        ->get('/admin')
        ->assertInertia(fn ($page) => $page->where('wizardEnabled', false));

    config()->set('ventpay.live.wizard', true);

    $this->withSession(signed_in(tenantId: $this->tenant->id))
        ->get('/admin')
        ->assertInertia(fn ($page) => $page->where('wizardEnabled', true));
});

it('a shell minden képernyőn tudja a bérlőt, a választható bérlőket, a verziót és a módot', function () {
    // A felső sáv bérlőváltója és mód-jelzője minden képernyőn ott van, nem
    // csak a dashboardon (2026-10-13, design a család mintájára).
    config()->set('ventpay.version', 'v9.9.9');

    $this->withSession(signed_in(tenantId: $this->tenant->id))
        ->get('/admin/subscriptions')
        ->assertInertia(fn ($page) => $page
            ->where('shell.version', 'v9.9.9')
            ->where('shell.mode', 'test')
            ->where('shell.paymentsLive', false)
            ->where('shell.tenant.id', $this->tenant->id)
            ->where('shell.tenant.slug', $this->tenant->slug)
            ->has('shell.tenants', 1)
            ->where('shell.tenants.0.slug', $this->tenant->slug)
        );
});

it('SZEREPKÖR NÉLKÜLI identitás a 403-as oldalon sem kap bérlőlistát', function () {
    // Review (PR #119, BLOKKOLÓ): bárki, akinek ventSSO-fiókja van, de
    // ventPay-szerepe nincs, belép, és a refusal oldal payloadjában ott volt
    // minden bérlő azonosítója.
    $this->withSession(signed_in(roles: [], tenantId: $this->tenant->id))
        ->get('/admin')
        ->assertStatus(403)
        ->assertInertia(fn ($page) => $page->where('shell', null));
});

it('a választott nyelv (süti) dönt a böngésző nyelve helyett — a <html lang> is', function () {
    $this->withSession(signed_in(tenantId: $this->tenant->id))
        ->withUnencryptedCookie('ventpay_locale', 'hu')
        ->withHeader('Accept-Language', 'en-US,en;q=0.9')
        ->get('/admin')
        ->assertOk()
        ->assertSee('<html lang="hu"', false);

    // Ismeretlen értéket figyelmen kívül hagy.
    $this->withSession(signed_in(tenantId: $this->tenant->id))
        ->withUnencryptedCookie('ventpay_locale', 'xx')
        ->withHeader('Accept-Language', 'en-US')
        ->get('/admin')
        ->assertSee('<html lang="en"', false);
});

it('LEJÁRT munkamenet a shellt sem kapja meg — se íráson, se a kijelentkezés-oldalon', function () {
    // Második review (PR #119): a szerepek a belépéskor rögzültek, és az
    // abszolút lejárat épp ezért vágja el a munkamenetet.
    $expired = signed_in(tenantId: $this->tenant->id);
    $expired[RequireAdminSession::SIGNED_IN_AT] = time() - (int) config('ventpay.identity.oidc.max_session_hours') * 3600 - 60;

    $this->withSession($expired)
        ->post('/admin/tenant', ['tenant' => $this->tenant->id])
        ->assertStatus(401)
        ->assertInertia(fn ($page) => $page->where('shell', null));

    $this->withSession($expired)
        ->get('/auth/signed-out')
        ->assertOk()
        ->assertInertia(fn ($page) => $page->where('shell', null)->where('identity', null));
});

it('bejelentkezés nélkül a shell nem mond semmit a bérlőkről', function () {
    $this->get('/admin')->assertRedirect();

    $this->post('/admin/tenant')
        ->assertStatus(401)
        ->assertInertia(fn ($page) => $page->where('shell', null));
});

it('identity.isOwner és identity.isAdmin a szerepkör-rangsort tükrözi', function () {
    // `isAdmin` admin ÉS owner alatt is igaz (a rangsor felfelé teljesít,
    // ugyanúgy, ahogy a fenti "FELFELÉ teljesít" teszt méri) — ez az, ami a
    // wizard nav-elemét elrejti egy olyan szerepkörtől, ami csak 403-at
    // kapna rajta (`AdminLayout.vue`).
    $this->withSession(signed_in(roles: ['readonly'], tenantId: $this->tenant->id))
        ->get('/admin')
        ->assertInertia(fn ($page) => $page->where('identity.isOwner', false)->where('identity.isAdmin', false));

    $this->withSession(signed_in(roles: ['admin'], tenantId: $this->tenant->id))
        ->get('/admin')
        ->assertInertia(fn ($page) => $page->where('identity.isOwner', false)->where('identity.isAdmin', true));

    $this->withSession(signed_in(roles: ['owner'], tenantId: $this->tenant->id))
        ->get('/admin')
        ->assertInertia(fn ($page) => $page->where('identity.isOwner', true)->where('identity.isAdmin', true));
});

it('minden admin útvonal ÜTEMKORLÁTOZOTT — a drága GET-ek is', function () {
    // A meglévő gyökér-útvonal teszt csak az ÍRHATÓ metódusokra szűkít, tehát
    // a `POST /admin/tenant` fedve volt, a két GET viszont nem — pedig épp
    // azok futtatják a teljes táblás riport-olvasásokat. Egy kiesés itt ma
    // észrevétlen maradna.
    $routes = collect(app('router')->getRoutes())
        ->filter(fn ($route): bool => str_starts_with($route->uri(), 'admin'))
        ->values();

    // Minden új admin útvonalnak itt kell megjelennie — és ez szándékos
    // súrlódás: egy ütemkorlát nélkül becsúszó képernyő ugyanazt a teljes
    // táblás olvasást futtatná, limiter nélkül.
    // 27 + the wizard's own 11 (ADR 0003): GET list, GET show, and nine
    // POSTs (store, scopes, client, endpoint, signing-key, probe, awaiting,
    // complete, abandon), + the world switch (U2c, ADR 0004 §7).
    // + the connectors' three connection tests (UI v2 U8), + the customer-notification
    // matrix (U10): GET and the owner's POST, + the developer log and its replay (U12),
    // + the catalogue wizards (U7): four GET pages and nine POSTs.
    // + the lists' saved views (3) and exports (6 POSTs, 3 fetches) (U5).
    // + U9: the member mirror, the role limits (GET, POST), the refund, the credit note and the restore.
    // + the step-up round trip (ADR 0005, #125): start and complete.
    // + the gateway choice per tenant (2026-11-01): activate.
    // + Connect V6a: four merchant GETs, two exports and the merchant refund.
    // + the operator team (HUMAN-QUEUE #126): one GET and four writes.
    // + M7.5 retention (ADR 0009): one GET and two writes.
    // + M7.7 (ADR 0007): the withdrawal of a document's public link.
    // + M7.3 (ADR 0008): the plan wizard's country-price step, set and remove.
    // + M7.2: the realtime channel authorisation.
    // + M7.8b (ADR 0014): the owner's secret entry and removal, per gateway and invoicer account (4).
    // + M7.10: the accounting report — the page, the export request/poll/download and the month close.
    // + M7.11: the currency statement request (the poll and the download are M7.10's routes).
    expect($routes)->toHaveCount(113);

    foreach ($routes as $route) {
        $throttles = collect($route->gatherMiddleware())
            ->filter(fn (string $m): bool => str_starts_with($m, 'throttle:'))
            ->values()
            ->all();

        // The platform view carries its own tighter bucket on top, and so
        // does each connection test (every call reaches a provider).
        expect($throttles)->toBe(
            match (true) {
                $route->uri() === 'admin/platform' => ['throttle:ventpay-admin', 'throttle:ventpay-admin-platform'],
                str_ends_with($route->uri(), '/test') && str_starts_with($route->uri(), 'admin/connectors') => ['throttle:ventpay-admin', 'throttle:ventpay-admin-connection-test'],
                // Entering a key asks the provider (the identity read and the connection test): the same bucket.
                str_ends_with($route->uri(), '/secret') && str_starts_with($route->uri(), 'admin/connectors') => ['throttle:ventpay-admin', 'throttle:ventpay-admin-connection-test'],
                // The command palette's search (UI v2 U3, ADR 0010): its own bucket.
                $route->uri() === 'admin/search' => ['throttle:ventpay-admin', 'throttle:ventpay-admin-search'],
                default => ['throttle:ventpay-admin'],
            },
            $route->methods()[0].' '.$route->uri().' nincs ütemkorlátozva.'
        );
    }
});

it('a PLATFORM nézet kerete SZŰKEBB, mint a riporté — mert bérlőnként futtat riportot', function () {
    // A riport-keret EGY riportra volt méretezve kérésenként. A platform
    // nézet bérlőnként futtat egyet — ez az ára annak, hogy az összesítés nem
    // kerüli meg a row level securityt —, tehát ugyanaz a szám N-szeres
    // terhelést engedne ugyanarra az adatbázisra, amivel a spec 22 szerint a
    // fizetési út nem versenyezhet.
    expect((int) config('ventpay.api.admin_platform_rate_limit_per_minute'))
        ->toBeLessThan((int) config('ventpay.api.reporting_rate_limit_per_minute'));
});

it('az admin kerete elég egy kattintgató embernek — percenként tíz kérés 429-et adott (2026-10-13)', function () {
    expect((int) config('ventpay.api.admin_rate_limit_per_minute'))->toBeGreaterThanOrEqual(120);
});

it('a platform nézet a saját szűk vödrét is viseli, a többi képernyő nem', function () {
    $platform = collect(app('router')->getRoutes()->getRoutes())->first(fn ($route) => $route->getName() === 'admin.platform');
    $subscriptions = collect(app('router')->getRoutes()->getRoutes())->first(fn ($route) => $route->getName() === 'admin.subscriptions');

    expect($platform->gatherMiddleware())->toContain('throttle:ventpay-admin-platform')
        ->and($subscriptions->gatherMiddleware())->not->toContain('throttle:ventpay-admin-platform');

    config()->set('ventpay.api.admin_platform_rate_limit_per_minute', 5);

    expect(RateLimiter::limiter('ventpay-admin-platform')(request())->maxAttempts)->toBe(5);
});

it('a MÁR NEM LÉTEZŐ bérlő nem visz tovább egy nyitott munkamenetet', function () {
    // A választó íráskor a listához méri az azonosítót — de egy bérlőt
    // törölni vagy felfüggeszteni lehet, miközben egy munkamenet nyitva van,
    // és a munkamenet tovább vinné. A row level security ilyenkor semmit nem
    // ad, és a képernyő PONTOSAN azt a magabiztos nullát renderelné, aminek a
    // megszüntetéséért az egész bérlő-kötés született — csak most egy
    // bérlő-azonosítóval mellette.
    //
    // A munkamenetbe írt, listán kívüli azonosító ugyanazt az állapotot adja,
    // mint egy időközben megszűnt bérlő, és nem kell hozzá commitolni: a
    // `tenants` törlése amúgy sem kérés-úti művelet — az alkalmazás-szerepnek
    // nincs is rá joga.
    $gone = (string) Str::uuid();

    $this->withSession(signed_in(tenantId: $gone))
        ->get('/admin')
        ->assertOk()
        ->assertInertia(fn ($page) => $page
            ->where('tenant', null)
            ->has('tenants')
            ->missing('revenue')
        );
});

it('az admin limiter TÉNYLEG a saját keretét használja, nem a riportét', function () {
    // A config két értéke önmagában nem bizonyít semmit: a limiter attól még
    // olvashatja a másikat. Ez a teszt magát a vödröt kérdezi meg.
    config()->set('ventpay.api.admin_rate_limit_per_minute', 7);
    config()->set('ventpay.api.reporting_rate_limit_per_minute', 99);

    $limiter = RateLimiter::limiter('ventpay-admin');

    expect($limiter)->not->toBeNull();

    $limit = $limiter(request());

    expect($limit->maxAttempts)->toBe(7);
});

it('a világ-váltó a munkamenetbe írja a módot, és a shell azt mutatja (ADR 0004 §7)', function () {
    $session = signed_in(roles: ['readonly'], tenantId: $this->tenant->id);

    $this->withSession($session)->post('/admin/mode', ['mode' => 'live'])->assertRedirect();
    expect(session(AdminScope::MODE_SESSION_KEY))->toBe('live');

    $this->get('/admin/subscriptions')
        ->assertInertia(fn ($page) => $page->where('shell.mode', 'live')->where('shell.paymentsLive', false));

    $this->post('/admin/mode', ['mode' => 'test'])->assertRedirect();
    expect(session(AdminScope::MODE_SESSION_KEY))->toBe('test');
});

it('ismeretlen módot nem tárol', function () {
    $this->withSession(signed_in(roles: ['readonly'], tenantId: $this->tenant->id))
        ->post('/admin/mode', ['mode' => 'production'])
        ->assertRedirect();

    expect(session(AdminScope::MODE_SESSION_KEY))->toBeNull();
});

it('a mód-váltás belépés nélkül nem érhető el', function () {
    // A POST without a session answers 401, as every signed-out write does.
    $this->post('/admin/mode', ['mode' => 'live'])->assertUnauthorized();

    expect(session(AdminScope::MODE_SESSION_KEY))->toBeNull();
});

it('éles fizetés mellett a shell alapból az éles világot mutatja, és tudja, hogy valódi pénz mozog', function () {
    config()->set('ventpay.live.payments', true);

    $this->withSession(signed_in(tenantId: $this->tenant->id))
        ->get('/admin/subscriptions')
        ->assertInertia(fn ($page) => $page->where('shell.mode', 'live')->where('shell.paymentsLive', true));
});
