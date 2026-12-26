<?php

declare(strict_types=1);

use Illuminate\Routing\Route;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Route as Router;

/**
 * @return list<Route>
 */
function v1_routes(): array
{
    return array_values(array_filter(
        Router::getRoutes()->getRoutes(),
        fn (Route $route): bool => str_starts_with($route->uri(), 'v1/'),
    ));
}

it('van mit őriznie ennek a tesztnek', function () {
    // Üres lista mellett minden alábbi állítás vákuumban igaz lenne.
    expect(v1_routes())->not->toBe([]);
});

it('minden /v1 route tenant-scope mögött van', function () {
    $unscoped = array_values(array_map(
        fn (Route $route): string => $route->methods()[0].' '.$route->uri(),
        array_filter(v1_routes(), fn (Route $route): bool => ! in_array('tenant.scope', $route->gatherMiddleware(), true)),
    ));

    expect($unscoped)->toBe([]);
});

it('minden /v1 route jogosultságot követel', function () {
    // A hiba, amit ez megelőz, már megtörtént egyszer: a scope-ok ott voltak
    // a kliens során, és senki nem nézte meg őket. Egy elfelejtett
    // `->middleware('scope:…')` a következő modul route-jain ugyanez lenne,
    // némán.
    $unguarded = [];

    foreach (v1_routes() as $route) {
        $hasScope = array_filter(
            $route->gatherMiddleware(),
            fn (mixed $middleware): bool => is_string($middleware) && str_starts_with($middleware, 'scope:'),
        );

        if ($hasScope === []) {
            $unguarded[] = $route->methods()[0].' '.$route->uri();
        }
    }

    expect($unguarded)->toBe([]);
});

it('minden állapotváltoztató /v1 route idempotencia-kulcsot követel', function () {
    $unguarded = [];

    foreach (v1_routes() as $route) {
        $changesState = array_intersect(['POST', 'PUT', 'PATCH', 'DELETE'], $route->methods()) !== [];

        // `idempotency:no-store` counts: the key is still required and still
        // claimed; only a response carrying a bearer link is not memoised.
        // `idempotency:keyed-body` too: the key is required, and the body's digest is keyed (ADR 0014).
        $keyed = array_intersect(['idempotency', 'idempotency:no-store', 'idempotency:keyed-body'], $route->gatherMiddleware()) !== [];

        if ($changesState && ! $keyed) {
            $unguarded[] = $route->methods()[0].' '.$route->uri();
        }
    }

    expect($unguarded)->toBe([]);
});

it('minden /v1 route korlátozott ütemű', function () {
    $unlimited = [];

    foreach (v1_routes() as $route) {
        $throttled = array_filter(
            $route->gatherMiddleware(),
            fn (mixed $middleware): bool => is_string($middleware) && str_starts_with($middleware, 'throttle'),
        );

        if ($throttled === []) {
            $unlimited[] = $route->methods()[0].' '.$route->uri();
        }
    }

    expect($unlimited)->toBe([]);
});

it('a hitelesítetlen korlát a tenant-feloldás elé van kötve', function () {
    // A ScopeTenant 401-gyel megáll, tehát ami mögötte van, azt egy hamis
    // tokennel érkező kérés soha nem éri el — a mögé kötött limiter nem véd
    // semmit.
    foreach (v1_routes() as $route) {
        $middleware = array_values($route->gatherMiddleware());

        $anonymous = array_search('throttle:ventpay-unauthenticated', $middleware, true);
        $tenant = array_search('tenant.scope', $middleware, true);

        expect($anonymous)->not->toBeFalse()
            ->and($tenant)->not->toBeFalse()
            ->and($anonymous)->toBeLessThan($tenant);
    }
});

/**
 * Az útvonalak, amik NEM a `/v1` alatt vannak.
 *
 * A webhook végpont kivétele a `/v1` őrei alól indokolt — nincs bérlő,
 * nincs `Idempotency-Key`, a hívó egy szolgáltató. Amit viszont ez a kivétel
 * mellékesen megnyitott, az egy névtér: az `apiPrefix: ''` miatt a gyökér
 * szintre bármi felkerülhet, és a `v1_routes()` egyikről sem mond semmit.
 * Innentől a következő gyökér-útvonalat is látja valaki.
 *
 * A Horizon saját irányítópultja külön kérdés, és lentebb külön állítás van rá.
 *
 * @return list<Route>
 */
function root_routes(): array
{
    return array_values(array_filter(
        Router::getRoutes()->getRoutes(),
        fn (Route $route): bool => ! str_starts_with($route->uri(), 'v1/')
            // Pontosan a Horizon útvonalai, nem minden, ami így KEZDŐDIK: egy
            // jövőbeli `horizon-export` a prefix-illesztésen kicsúszna.
            && $route->uri() !== 'horizon'
            && ! str_starts_with($route->uri(), 'horizon/'),
    ));
}

it('a /v1-en kívüli útvonalak halmaza zárt és nevesített', function () {
    $uris = array_map(
        fn (Route $route): string => $route->methods()[0].' '.$route->uri(),
        root_routes(),
    );

    sort($uris);

    expect($uris)->toBe([
        // A kezdőlap: átirányítás az admin felületre.
        // U5: mentett nézetek és lista-exportok (admin.session:readonly, + admin.tenant;
        // az írások Idempotency-Key-esek, a letöltési linkek aláírtak és lejárnak).
        'DELETE admin/views/{view}',
        'GET /',
        // Az admin felület (spec 20). MI VÉDI: az `admin.session` middleware,
        // ami ventSSO-identitást követel a munkamenetben, és annak hiányában
        // NEM beenged, hanem elutasít. A ventPay senkit nem léptet be —
        // `GuestGuard` —, tehát ez az útvonal ma minden telepítésen kimarad,
        // amíg a tulajdonos OIDC klienst nem regisztrál.
        //
        // Nincs alatta lapozható API és nincs írás: egyetlen GET, ami egy
        // képernyőt rendel. A `/v1` őrei tényleg nem látják, és nem is
        // kell — ez nem az a szerződés.
        'GET admin',
        // Az audit-napló: minden írás, ki és mi változott. A legszélesebb
        // rálátás, ezért `admin.session:admin`, plusz `throttle:ventpay-admin`
        // és `web`. A változások OLVASÁSKOR is kitakarva mennek ki.
        'GET admin/audit',
        // A katalógus: `admin.session:finance`, `throttle:ventpay-admin`, `web`.
        // Árak és kuponkódok; csak olvasás.
        'GET admin/catalog',
        'GET admin/catalog/coupons',
        // A katalógus-varázslók (UI v2, U7): ugyanaz a `finance` őr és
        // ütemkorlát; az írások kulcsosak és `admin.tenant.active`-osak.
        'GET admin/catalog/coupons/new',
        'GET admin/catalog/plans/new',
        'GET admin/catalog/plans/{plan}',
        'GET admin/catalog/plans/{plan}/versions/{version}/setup',
        'GET admin/catalog/token-packages',
        'GET admin/catalog/token-packages/new',
        // A connectorok: `admin.session:owner`, `throttle:ventpay-admin`, `web`.
        // Csak olvasás — titok nincs tárolva (#22), kapcsolót kód nem billent.
        'GET admin/connectors',
        // A vevő-értesítések (U10): `admin.session:admin`; mely esemény melyik
        // ventMail-sablonnal és milyen változókkal megy ki.
        'GET admin/customer-notifications',
        // Az ügyfél-lista és -profil. SZEMÉLYES ADAT, ezért
        // `admin.session:support` — a `readonly` bevételt olvas, azt nem,
        // hogy kié. Plusz `throttle:ventpay-admin` és `web`. A profil
        // idegen bérlő, nem létező és nem-uuid azonosítóra egyaránt 404-et
        // ad (spec 21.3), mielőtt bármi az adatbázisig érne.
        'GET admin/customers',
        'GET admin/customers/{customer}',
        // A fejlesztői napló (U12): `admin.session:admin`, `throttle:ventpay-admin`, `web`. Redaktált naplók, csak olvasás.
        'GET admin/developer',
        // A számlázási dokumentumok: összegek, adó, fiskális sorszám —
        // `admin.session:finance`, `throttle:ventpay-admin`, `web`. Minden
        // összeg formázva megy ki, a képernyő nem számol.
        'GET admin/documents',
        'GET admin/documents/{document}',
        // A behajtás: `admin.session:finance`, `throttle:ventpay-admin`, `web`.
        // Csak olvasás — a felülbírálás külön csomag.
        'GET admin/dunning',
        'GET admin/dunning/{process}',
        // A wizard (ADR 0003, tulajdonosi döntés 2026-10-01): MI VÉDI —
        // `wizard.enabled` (a `WIZARD_ENABLED` élő kapcsoló, alapból false,
        // 404 amíg ki van kapcsolva), `admin.session:admin` (owner ÉS admin
        // — a szerepkör-rangsor miatt), `throttle:ventpay-admin`, `web`
        // (CSRF). Az íróké lent, a `POST admin/dunning/…` szomszédságában.
        'GET admin/exports/stream/{list}',
        'GET admin/exports/{export}',
        'GET admin/exports/{export}/download',
        'GET admin/integrations',
        'GET admin/integrations/{setup}',
        // A főkönyv és a napló: `admin.session:finance`, `throttle:ventpay-admin`,
        // `web`. Csak olvasás; a napló a `Journal` időhatárát egyszer olvassa.
        'GET admin/ledger',
        'GET admin/ledger/journal',
        // UI v2 U9: admin.session:admin, throttle:ventpay-admin, web — the member mirror.
        'GET admin/members',
        // Connect V6a: admin.session:finance, throttle:ventpay-admin, web —
        // the merchants and their payments, read-only, no provider field.
        'GET admin/merchant-payments',
        'GET admin/merchant-payments/{payment}',
        'GET admin/merchants',
        'GET admin/merchants/{merchant}',
        // A fizetések: `admin.session:finance`, `throttle:ventpay-admin`,
        // `web`. A szolgáltató hivatkozásai (`pi_…`, `re_…`, `dp_…`) és az
        // idempotencia-kulcsok nem mennek ki — nevesített mezők.
        // U3: az értesítések listája — admin.session:readonly, tenant- és módkötött.
        'GET admin/notifications',
        'GET admin/payments',
        'GET admin/payments/{payment}',
        // MI VÉDI, a másik kettővel együtt: az `admin.session:<szerepkör>`
        // middleware ventSSO-identitást KÖVETEL a munkamenetben és
        // szerepkört néz hozzá; a `throttle:ventpay-admin` ugyanazt a
        // ceiling-et adja ezeknek a teljes táblás riport-olvasásoknak, amit a
        // `/v1/reporting` kap; a `web` csoport CSRF-et ellenőriz az írásnál.
        //
        // A platform-nézet `owner`-t kér, és nem kerüli meg a row level
        // securityt: bérlőnként köt és utólag ad össze.
        'GET admin/platform',
        // M7.5 (ADR 0009): admin.session:finance — save offers and cancellation statistics.
        // M7.10: the accounting report — `admin.session:finance`, `throttle:ventpay-admin`, `web`;
        // the file link is signed and bound to the asker. Read-only.
        'GET admin/reports',
        'GET admin/reports/exports/{export}',
        'GET admin/reports/exports/{export}/download',
        'GET admin/retention',
        // UI v2 U9: admin.session:owner, throttle:ventpay-admin, web — the per-role limits.
        'GET admin/settings/role-limits',
        'GET admin/step-up/complete',
        'GET admin/step-up/{challenge}',
        // Az előfizetés-lista, a money raillel. Ugyanaz a három védelem:
        // `admin.session:readonly`, `throttle:ventpay-admin`, `web`.
        'GET admin/subscriptions',
        // Az üzemeltetői csapat (ventSSO tagkezelő API, HUMAN-QUEUE #126):
        // admin.session:admin, throttle:ventpay-admin, web. Az írások lent.
        'GET admin/team',
        // A token-pénztárcák: `admin.session:finance`, `throttle:ventpay-admin`,
        // `web`. A fogyasztó alkalmazás szövegei (reference, consumption key)
        // nem mennek ki.
        'GET admin/tokens',
        'GET admin/tokens/{wallet}',
        // A nyilvános ÁSZF-oldalak (#113, 2026-10-28). MI VÉDI: csak olvasnak,
        // a repó saját, verziónként rögzített szövegét; `throttle:120,1`; a
        // `web` csoporton kívül — nincs munkamenet, nincs süti; a `version`
        // regexes és a konfigurációban felsorolt kulcs, fájlnév nem jön a
        // kérésből; CSP `default-src 'none'`.
        'GET aszf',
        'GET aszf/vemoa',
        'GET aszf/vemoa/{version}',
        'GET aszf/{version}',
        // A ventSSO-belépés (deploy-test-mode): a login a ventSSO-ra küld, a
        // callback csak ellenőrzött tokenből ír identitást (SignInController,
        // VentSsoOidc); `state` köti a böngészőhöz. `throttle:ventpay-admin`, `web`.
        'GET auth/callback',
        'GET auth/login',
        // A ventSSO-kijelentkezés nélküli kilépés megállója: egy oldal, nincs adat mögötte.
        'GET auth/signed-out',
        // A nyilvános kiadási jegyzék, amit a ventHub óránként olvas
        // (changelog-feed szerződés, 2026-12-25). MI VÉDI: csak olvas, a repó
        // saját fájlját; `throttle:120,1`; a `web` csoporton kívül — nincs
        // munkamenet, nincs süti; jelölés nélküli szöveg, saját domainen kívüli
        // link nem megy ki (`ChangelogFeed`).
        'GET changelog.json',
        // A közös health-formátum (application/health+json, a ventHub olvassa):
        // komponensenkénti ítélet és a kapcsolók állapota (deploy-test-mode).
        // Titkot, szolgáltatót, hostot, hibaüzenetet nem nevez; a `web`
        // csoporton kívül (nincs süti); ütemkorlát helyett az ítélet 10
        // másodpercig gyorsítótárazott, így függőséget nem terhelhet.
        'GET health',
        // A fizetési link vendégoldala (Connect V4c, ADR 0012 7., ADR 0007):
        // a token az egyetlen hitelesítő; munkamenet, süti és CSRF nélkül,
        // ütemkorlátos; a visszatérési oldalakban token nincs. A POST nyitja a
        // hosztolt oldalt — a link előnézete vagy egy prefetch soha.
        // Connect V5a: a hosztolt onboarding oldala (GET csak mutat, mint a /m/pay).
        'GET m/onboarding/{token}',
        'GET m/pay/canceled',
        'GET m/pay/done',
        'GET m/pay/{token}',
        // M7.5 (ADR 0009, ADR 0007): the hosted cancellation page. The token is
        // the whole credential; no session, cookie or CSRF; throttled per token
        // and per address (HMAC-keyed). The GET only shows, the POST decides.
        'GET p/cancel/{token}',
        // M7.6 (ADR 0007): the hosted card update page, the same way; its two
        // return pages carry no token. The GET only shows, the POST opens the
        // provider's hosted card page (no card field here, SAQ-A).
        'GET p/card/canceled',
        'GET p/card/done',
        'GET p/card/{token}',
        // M7.7 (ADR 0007): the public document page and its PDF, the same way —
        // the token is the whole credential; no session, cookie or CSRF;
        // throttled per token and per address (HMAC-keyed). Read-only.
        'GET p/invoice/{token}',
        'GET p/invoice/{token}/pdf',
        // A vevő útja a fizetési kihíváshoz (#25/#90 a): saját, rövid életű cím a
        // PSP-é helyett. Hitelesítés nélküli, ütemkorlátos; 302, 410 vagy 404.
        'GET r/{token}',
        // Az élő-próba (a közös health-formátum `{"status":"pass"}`-a): függőséget
        // nem kérdez, állapotot nem ír, adatot nem ad; a `web` csoporton kívül.
        'GET up',
        // A FELÜLBÍRÁLÁS — az admin első pénzmozgató írása (tulajdonosi
        // döntés 2026-09-24). `admin.session:finance`, `admin.tenant` (a
        // munkamenet bérlője, mert az idempotencia-rekord bérlőnkénti),
        // `idempotency` (kötelező kulcs), `throttle:ventpay-admin`, `web`
        // (CSRF). Kötelező indoklás, audit. Egyik sem terhel közvetlenül.
        // A connector-írások (HUMAN-QUEUE #71): `admin.session:owner`,
        // `admin.tenant`, `idempotency`, `throttle:ventpay-admin`, `web`
        // (CSRF). Kötelező indoklás, audit a modulban.
        //
        // `admin.tenant.active` (HUMAN-QUEUE #80 review, PR #100): a
        // kivezetett bérlőn tagad — `AdminMoneyGuardRoutesTest` méri,
        // melyik útvonal hordozza. KIVÉTEL a két `stop`: azok csak
        // MEGÁLLÍTANAK, sosem indítanak új pénzmozgást vagy fiskális
        // sorszámtartományt — vészkapcsolók, nem pénzmozgató írások —,
        // ezért `admin.tenant.active` nélkül maradtak. Ez az implementáció
        // OLVASATA a HUMAN-QUEUE #80-on, nem kimondott tulajdonosi döntés —
        // a tulajdonos felülírhatja.
        'PATCH admin/views/{view}',
        // M7.2: signs the shell socket's channel (admin.session:readonly, throttle, web/CSRF): a read of the session, 404 while Reverb is off.
        'POST admin/broadcasting/auth',
        'POST admin/catalog/coupons',
        'POST admin/catalog/coupons/validate',
        'POST admin/catalog/plans',
        'POST admin/catalog/plans/{plan}/versions',
        'POST admin/catalog/plans/{plan}/versions/{version}/overrides',
        'POST admin/catalog/plans/{plan}/versions/{version}/overrides/remove',
        'POST admin/catalog/plans/{plan}/versions/{version}/prices',
        'POST admin/catalog/plans/{plan}/versions/{version}/publish',
        'POST admin/catalog/token-packages',
        'POST admin/catalog/token-packages/validate',
        'POST admin/catalog/token-packages/{package}/publish',
        'POST admin/connectors/fx/test',
        'POST admin/connectors/gateways/{account}/activate',
        'POST admin/connectors/gateways/{account}/resume',
        'POST admin/connectors/gateways/{account}/secret',
        'POST admin/connectors/gateways/{account}/secret/remove',
        'POST admin/connectors/gateways/{account}/stop',
        'POST admin/connectors/gateways/{account}/test',
        'POST admin/connectors/invoicers/{account}/activate',
        'POST admin/connectors/invoicers/{account}/secret',
        'POST admin/connectors/invoicers/{account}/secret/remove',
        'POST admin/connectors/invoicers/{account}/test',
        // Egy értesítés be/ki kapcsolása (U10): tulajdonos, Idempotency-Key, audit.
        'POST admin/customer-notifications/{event}',
        // U12: kimenő webhook újraküldése — `admin.session:owner`, `admin.tenant`, `admin.tenant.active`, `idempotency`.
        'POST admin/customers/export',
        'POST admin/developer/deliveries/{delivery}/replay',
        'POST admin/documents/export',
        'POST admin/documents/{document}/credit',
        'POST admin/documents/{document}/public-link/revoke',
        'POST admin/dunning/export',
        'POST admin/dunning/{process}/reschedule',
        'POST admin/dunning/{process}/stop',
        // A wizard írásai (ADR 0003): `wizard.enabled`, `admin.session:admin`,
        // `admin.tenant`, `idempotency`, `throttle:ventpay-admin`, `web`
        // (CSRF). Minden lépés auditált, a verzió optimista zárolással —
        // `expected_version`. A `complete` csak owner-nek megy át, de ezt a
        // DOMÉN kényszeríti (`ServiceClients::attestCredential()`), nem egy
        // második route-szintű szerepkör.
        //
        // `signing-key` KÜLÖN: `idempotency:no-store` — a válasz a titkot
        // viszi, és soha nem kerül az idempotencia-tárba (ADR 0003 "Titkok").
        //
        // `admin.tenant.active` itt is, az `abandon` kivételével (HUMAN-QUEUE
        // #80 review, PR #100): az csak visszavon — deaktivál, revoke —,
        // sosem hoz létre vagy aktivál semmit, ugyanaz a mintázat, mint a
        // két `stop`-é fent.
        'POST admin/integrations',
        'POST admin/integrations/{setup}/abandon',
        'POST admin/integrations/{setup}/awaiting',
        'POST admin/integrations/{setup}/client',
        'POST admin/integrations/{setup}/complete',
        'POST admin/integrations/{setup}/endpoint',
        'POST admin/integrations/{setup}/probe',
        'POST admin/integrations/{setup}/scopes',
        'POST admin/integrations/{setup}/signing-key',
        // A bérlőválasztás. ÍRÁS, de nem erőforrás-létrehozás: egy
        // munkamenet-kulcsot állít, amit csak az a munkamenet olvas. CSRF
        // mögött, és az azonosítót a bérlő-listához méri — ellenőrizetlenül
        // egy bejelentkezett adminisztrátor bármilyen sztringet köthetne az
        // adatbázis-munkamenetre.
        // The admin's world switch (U2c): web + CSRF + admin.session, session-only.
        // Connect V6a: the merchant lists' CSV (admin.session:finance +
        // admin.tenant + idempotency) and the merchant refund (+ admin.tenant.active).
        'POST admin/merchant-payments/export',
        'POST admin/merchant-payments/{payment}/refund',
        'POST admin/merchants/export',
        'POST admin/mode',
        // U3: a bell írásai (admin.session:readonly + admin.tenant + idempotency)
        // és a paletta keresése (admin.session:readonly, szerepkör szerint szűr).
        'POST admin/notifications/read-all',
        'POST admin/notifications/{notification}/read',
        'POST admin/payments/export',
        'POST admin/payments/{payment}/refund',
        // M7.10: the report file request and the month close (admin.session:finance, admin.tenant(.active), idempotency).
        'POST admin/reports/exports',
        'POST admin/reports/periods/{period}/close',
        // M7.11: a currency statement file request (admin.session:finance, admin.tenant, idempotency).
        'POST admin/reports/statements',
        // M7.5: the save-offer writes (admin.session:finance, admin.tenant(.active), idempotency).
        'POST admin/retention/offers',
        'POST admin/retention/offers/{offer}/deactivate',
        'POST admin/search',
        // UI v2 U9: the human money actions (finance / owner), each behind the
        // session role, CSRF, an Idempotency-Key and `throttle:ventpay-admin`.
        'POST admin/settings/role-limits/{role}',
        'POST admin/subscriptions/export',
        'POST admin/subscriptions/{subscription}/restore-after-dispute',
        // Az üzemeltetői csapat írásai: admin.session:admin, admin.tenant,
        // idempotency (Idempotency-Key kötelező), web (CSRF). A ventSSO-ba
        // mennek, helyi felhasználót nem írnak.
        'POST admin/team/invitations',
        'POST admin/team/members/{user}/deactivate',
        'POST admin/team/members/{user}/reactivate',
        'POST admin/team/members/{user}/role',
        'POST admin/tenant',
        // A kilépés: a munkamenetet törli, a ventSSO end_session-jére visz.
        // CSRF mögött (`web`), `throttle:ventpay-admin`.
        'POST admin/tokens/export',
        'POST admin/views',
        'POST auth/logout',
        // Connect V4c: a fizetési link megnyitása (lásd a GET-et fent).
        // Connect V5a: a hosztolt onboarding — a token egyszeri elköltése és az
        // oldal nonce-szal védett titok-frissítése. Munkamenet, süti nélkül,
        // ütemkorlátos (token/nonce és cím szerint, HMAC-kulccsal).
        'POST m/onboarding/session',
        'POST m/onboarding/{token}',
        'POST m/pay/{token}',
        // Connect V6b (#169 (b)): the same page's saved-card form — the token is the whole credential,
        // the same throttle group, no session; the mandate echo and the page's attempt are verified server-side.
        'POST m/pay/{token}/card',
        // M7.5: the cancellation page's one form (see the GET above).
        'POST p/cancel/{token}',
        // M7.6: the card update page's one button (see the GET above).
        'POST p/card/{token}',
        // Spec 12.5. Aláírás-ellenőrzés mögött, zárt szolgáltatói listával.
        'POST webhooks/{provider}',
        // ADR 0012 11. (Connect V3b): a Connect-végpont, saját titokkal, zárt listával.
        'POST webhooks/{provider}-connect',
    ], 'Új gyökér-útvonal került a rendszerbe. Ha szándékos, vedd fel ide — és '
        .'előtte mondd meg, mi védi, mert a /v1 őrei nem látják.');
});

it('a gyökér szintű írható útvonal korlátozott ütemű', function () {
    foreach (root_routes() as $route) {
        if (array_intersect(['POST', 'PUT', 'PATCH', 'DELETE'], $route->methods()) === []) {
            continue;
        }

        $throttled = array_filter(
            $route->gatherMiddleware(),
            fn (mixed $middleware): bool => is_string($middleware) && str_starts_with($middleware, 'throttle'),
        );

        expect($throttled)->not->toBe([], $route->uri().': nincs ütemkorlát egy hitelesítetlen íráson');
    }
});

it('a Horizon irányítópultja senkinek nincs nyitva', function () {
    // A Horizon POST és DELETE útvonalakat is publikál (job-újrapróbálás,
    // monitor-törlés). A kapu az egyetlen, ami előttük áll.
    expect(Gate::allows('viewHorizon'))->toBeFalse();
});

/**
 * @return list<Route>
 */
function integration_routes(): array
{
    return array_values(array_filter(
        Router::getRoutes()->getRoutes(),
        fn (Route $route): bool => $route->getName() !== null && str_starts_with($route->getName(), 'admin.integrations'),
    ));
}

it('van mit őriznie a wizard-kapu sorrendjének mérő tesztnek', function () {
    expect(integration_routes())->not->toBe([]);
});

it('minden integrations.* útvonal a wizard.enabled mögött van, MÉG az admin.session előtt', function () {
    foreach (integration_routes() as $route) {
        $middleware = array_values($route->gatherMiddleware());

        $gate = array_search('wizard.enabled', $middleware, true);
        $session = null;

        foreach ($middleware as $index => $item) {
            if (is_string($item) && str_starts_with($item, 'admin.session')) {
                $session = $index;

                break;
            }
        }

        expect($gate)->not->toBeFalse($route->getName().': hiányzik a wizard.enabled kapu')
            ->and($session)->not->toBeNull($route->getName().': hiányzik az admin.session őr')
            ->and($gate)->toBeLessThan($session, $route->getName().': a wizard.enabled nem előzi meg az admin.session-t');
    }
});
