<?php

declare(strict_types=1);

/**
 * Minden admin útvonal PONTOSAN azt a szerepkört kéri, amit itt rögzítünk.
 *
 * Az útvonalak LISTÁJÁT eddig is mérte teszt (`ApiRouteGuardTest`), a
 * szerepkörüket nem. A review mutatta meg a rést: ha az ügyfélprofil a
 * readonly csoportba csúszna, a lista ugyanaz maradna, minden zöld volna, és
 * név, cím, adószám nyílna meg annak, aki csak bevételt olvas.
 *
 * Egy új képernyőnek itt kell megjelennie a szerepkörével — ez szándékos
 * súrlódás: a szerepkör döntés, nem alapértelmezés.
 */
it('minden admin útvonal a rögzített szerepkört kéri', function () {
    $expected = [
        'GET admin' => 'readonly',
        'GET admin/subscriptions' => 'readonly',
        'POST admin/mode' => 'readonly',
        'POST admin/tenant' => 'readonly',
        // U3: a keresés a szerepkört BELÜL szűri (ADR 0010: a lista-
        // képernyők szerint); az értesítések minden admin szerepnek szólnak.
        'POST admin/search' => 'readonly',
        'GET admin/notifications' => 'readonly',
        // M7.2: signs the shell socket's subscription to its own tenant+world channel.
        'POST admin/broadcasting/auth' => 'readonly',
        'POST admin/notifications/read-all' => 'readonly',
        'POST admin/notifications/{notification}/read' => 'readonly',
        // U5: a mentett nézetek és az export-letöltések: minden admin szerepnek;
        // a lista szerepkörét az export és a nézet-létrehozás BELÜL ellenőrzi.
        'POST admin/views' => 'readonly',
        'PATCH admin/views/{view}' => 'readonly',
        'DELETE admin/views/{view}' => 'readonly',
        'GET admin/exports/stream/{list}' => 'readonly',
        'GET admin/exports/{export}' => 'readonly',
        'GET admin/exports/{export}/download' => 'readonly',
        'POST admin/subscriptions/export' => 'readonly',
        'POST admin/customers/export' => 'support',
        'POST admin/documents/export' => 'finance',
        'POST admin/payments/export' => 'finance',
        'POST admin/dunning/export' => 'finance',
        'POST admin/tokens/export' => 'finance',
        // Személyes adat: név, e-mail, cím, adóazonosító, kártya.
        'GET admin/customers' => 'support',
        'GET admin/customers/{customer}' => 'support',
        // Pénz: összegek, adó, fiskális sorszámok.
        'GET admin/documents' => 'finance',
        'GET admin/documents/{document}' => 'finance',
        'GET admin/payments' => 'finance',
        'GET admin/payments/{payment}' => 'finance',
        'GET admin/dunning' => 'finance',
        'GET admin/dunning/{process}' => 'finance',
        // A felülbírálás: pénzmozgató írás, tulajdonosi döntés 2026-09-24.
        'POST admin/dunning/{process}/reschedule' => 'finance',
        'POST admin/dunning/{process}/stop' => 'finance',
        // M7.7: a document's public link, withdrawn.
        'POST admin/documents/{document}/public-link/revoke' => 'finance',
        // A connector-írások (HUMAN-QUEUE #71, tulajdonosi döntés 2026-09-28):
        // a gateway új terheléseinek kapcsolója és a számlázófiók váltása.
        'POST admin/connectors/gateways/{account}/resume' => 'owner',
        'POST admin/connectors/gateways/{account}/stop' => 'owner',
        // M7.8b (ADR 0014): the owner's write-only secret entry and removal.
        'POST admin/connectors/gateways/{account}/secret' => 'owner',
        'POST admin/connectors/gateways/{account}/secret/remove' => 'owner',
        'POST admin/connectors/invoicers/{account}/secret' => 'owner',
        'POST admin/connectors/invoicers/{account}/secret/remove' => 'owner',
        'POST admin/connectors/gateways/{account}/activate' => 'owner',
        'POST admin/connectors/invoicers/{account}/activate' => 'owner',
        'POST admin/developer/deliveries/{delivery}/replay' => 'owner',
        'GET admin/ledger' => 'finance',
        // M7.10: a könyvelési riport — pénz, adó, fiskális sorszámok; a lezárás
        // pénzügyi írás, ezért ugyanez a szerepkör.
        'GET admin/reports' => 'finance',
        'POST admin/reports/exports' => 'finance',
        'POST admin/reports/statements' => 'finance',
        'GET admin/reports/exports/{export}' => 'finance',
        'GET admin/reports/exports/{export}/download' => 'finance',
        'POST admin/reports/periods/{period}/close' => 'finance',
        'GET admin/ledger/journal' => 'finance',
        // Vevő-értesítések (U10): olvasni `admin`, kapcsolni a tulajdonos.
        'GET admin/customer-notifications' => 'admin',
        'POST admin/customer-notifications/{event}' => 'owner',
        'GET admin/tokens' => 'finance',
        'GET admin/tokens/{wallet}' => 'finance',
        // Árak és kuponkódok: egy élő kód beváltható kedvezmény.
        'GET admin/catalog' => 'finance',
        'GET admin/catalog/plans/{plan}' => 'finance',
        'GET admin/catalog/coupons' => 'finance',
        'GET admin/catalog/token-packages' => 'finance',
        // A katalógus-varázslók (UI v2, U7): árak és kuponkódok írása, ugyanaz
        // a `finance` küszöb, mint az olvasásuk.
        'GET admin/catalog/plans/new' => 'finance',
        'GET admin/catalog/plans/{plan}/versions/{version}/setup' => 'finance',
        'GET admin/catalog/coupons/new' => 'finance',
        'GET admin/catalog/token-packages/new' => 'finance',
        // M7.5 (ADR 0009): save offers and the cancellation statistics.
        'GET admin/retention' => 'finance',
        'POST admin/catalog/plans' => 'finance',
        'POST admin/catalog/plans/{plan}/versions' => 'finance',
        'POST admin/catalog/plans/{plan}/versions/{version}/overrides' => 'finance',
        'POST admin/catalog/plans/{plan}/versions/{version}/overrides/remove' => 'finance',
        'POST admin/catalog/plans/{plan}/versions/{version}/prices' => 'finance',
        'POST admin/catalog/plans/{plan}/versions/{version}/publish' => 'finance',
        'POST admin/catalog/coupons' => 'finance',
        'POST admin/catalog/coupons/validate' => 'finance',
        'POST admin/catalog/token-packages' => 'finance',
        'POST admin/catalog/token-packages/validate' => 'finance',
        'POST admin/catalog/token-packages/{package}/publish' => 'finance',
        'POST admin/retention/offers' => 'finance',
        'POST admin/retention/offers/{offer}/deactivate' => 'finance',
        // A legszélesebb rálátás.
        'GET admin/audit' => 'admin',
        // Minden bérlő egyszerre, összesítve.
        'GET admin/platform' => 'owner',
        // UI v2 U9 (ADR 0005, 0006): the member mirror shows colleagues' names
        // and e-mail addresses — `admin`; the human money actions need
        // `finance` at the door and the person's limit inside; limits and the
        // restore after a lost dispute are the owner's.
        'GET admin/members' => 'admin',
        // Az üzemeltetői csapat (ventSSO tagkezelő API, HUMAN-QUEUE #126): személyes
        // adat (név, e-mail) és hozzáférés-kezelés — admin és owner. Az írás
        // ventSSO-ba megy, a ventPay nem ír helyi felhasználót.
        'GET admin/team' => 'admin',
        'POST admin/team/invitations' => 'admin',
        'POST admin/team/members/{user}/role' => 'admin',
        'POST admin/team/members/{user}/deactivate' => 'admin',
        'POST admin/team/members/{user}/reactivate' => 'admin',
        // Connect V6a: the merchants and their payments, read-only, money.
        'GET admin/merchants' => 'finance',
        'GET admin/merchants/{merchant}' => 'finance',
        'GET admin/merchant-payments' => 'finance',
        'GET admin/merchant-payments/{payment}' => 'finance',
        'GET admin/settings/role-limits' => 'owner',
        // The step-up round trip (ADR 0005, #125): `finance`, the floor of the money actions it serves.
        'GET admin/step-up/complete' => 'finance',
        'GET admin/step-up/{challenge}' => 'finance',
        'POST admin/settings/role-limits/{role}' => 'owner',
        'POST admin/payments/{payment}/refund' => 'finance',
        'POST admin/documents/{document}/credit' => 'finance',
        'POST admin/subscriptions/{subscription}/restore-after-dispute' => 'owner',
        // A connectorok és az éles kapcsolók: a spec super_admin-ja.
        // Owner decision (UI v2 U8): finance sees the screen and runs the
        // connection tests; the writes above stay owner-only.
        'GET admin/connectors' => 'finance',
        'POST admin/connectors/gateways/{account}/test' => 'finance',
        'POST admin/connectors/invoicers/{account}/test' => 'finance',
        'POST admin/connectors/fx/test' => 'finance',
        'GET admin/developer' => 'admin',
        // A wizard (ADR 0003): owner ÉS admin — a szerepkör-rangsor miatt
        // `admin` is elég mindkettőnek. A `complete` csak owner-nek megy át,
        // de ezt a DOMÉN kényszeríti ki (`ServiceClients::attestCredential()`
        // maga owner-jogot kér), nem egy második route-szintű szerepkör —
        // ez a táblázat ezért marad egysoros a wizard minden útvonalára.
        'GET admin/integrations' => 'admin',
        'GET admin/integrations/{setup}' => 'admin',
        'POST admin/integrations' => 'admin',
        'POST admin/integrations/{setup}/scopes' => 'admin',
        'POST admin/integrations/{setup}/client' => 'admin',
        'POST admin/integrations/{setup}/endpoint' => 'admin',
        'POST admin/integrations/{setup}/signing-key' => 'admin',
        // Connect V6a: the merchant lists' CSV and the merchant refund.
        'POST admin/merchants/export' => 'finance',
        'POST admin/merchant-payments/export' => 'finance',
        'POST admin/merchant-payments/{payment}/refund' => 'finance',
        'POST admin/integrations/{setup}/probe' => 'admin',
        'POST admin/integrations/{setup}/awaiting' => 'admin',
        'POST admin/integrations/{setup}/complete' => 'admin',
        'POST admin/integrations/{setup}/abandon' => 'admin',
    ];

    $actual = [];

    foreach (app('router')->getRoutes() as $route) {
        if (! str_starts_with($route->uri(), 'admin')) {
            continue;
        }

        $roles = array_values(array_filter(
            $route->gatherMiddleware(),
            fn (string $m): bool => str_starts_with($m, 'admin.session'),
        ));

        // PONTOSAN EGY. Kettő esetén a szigorúbb is futna, de a táblázat
        // akkor már nem mondaná meg, mi a szándék.
        $actual[$route->methods()[0].' '.$route->uri()] = count($roles) === 1
            ? (explode(':', $roles[0])[1] ?? 'readonly')
            : 'HIÁNYZIK vagy TÖBB: '.implode(', ', $roles);
    }

    ksort($expected);
    ksort($actual);

    expect($actual)->toBe($expected);
});
