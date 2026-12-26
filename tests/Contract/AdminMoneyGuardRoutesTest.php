<?php

declare(strict_types=1);

/**
 * Minden admin POST, aminek idempotencia-kulcs kell, vagy magán hordozza a
 * `admin.tenant.active` őrt, vagy itt, NÉVEN, indoklással szerepel, miért
 * nem (HUMAN-QUEUE #80 review, PR #100).
 *
 * Ugyanaz a mintázat, mint `AdminRouteRolesTest`: egy rögzített táblázat,
 * amit egy ÚJ pénzmozgató útvonalnak meg kell neveznie — szándékos
 * súrlódás, mert a kivétel (az útvonal NEM esik az őr alá) döntés, nem
 * alapértelmezés.
 *
 * HÁROM KATEGÓRIA:
 *  - `guarded`   — `idempotency`/`idempotency:no-store` ÉS `admin.tenant.active`
 *                  együtt: pénzt mozgat vagy billing state-et változtat.
 *  - `unguarded` — idempotencia-kulcs kell, de `admin.tenant.active` nem: a
 *                  művelet csak MEGÁLLÍT vagy VISSZAVON, sosem indít vagy
 *                  aktivál újat (a `stop`-ok és a wizard `abandon`-ja — a
 *                  "stop stays allowed" EZEN a ponton az implementáció
 *                  OLVASATA a HUMAN-QUEUE #80-on, nem kimondott tulajdonosi
 *                  döntés; a tulajdonos felülírhatja).
 *  - `none`      — nincs idempotencia-kulcs: nem állapotváltoztató írás a
 *                  pénz/billing értelemben (a bérlőválasztó).
 */
it('minden admin POST a rögzített pénzmozgató-őr kategóriába esik', function () {
    $expected = [
        // The world in view: the session only, no money (ADR 0004 §7).
        'POST admin/mode' => 'none',
        'POST admin/tenant' => 'none',
        // U3: a keresés olvas (nincs kulcs); az értesítés olvasottnak jelölése
        // nem pénzmozgató — kulcs kell, a kivezetett bérlőn is megengedett.
        'POST admin/search' => 'none',
        // M7.2: a read of the session that signs a channel: no state, no key.
        'POST admin/broadcasting/auth' => 'none',
        'POST admin/notifications/read-all' => 'unguarded',
        'POST admin/notifications/{notification}/read' => 'unguarded',

        // A katalógus-varázslók (UI v2, U7): az árak, kuponok és csomagok
        // pénzmozgató adatok — minden írás guarded. A `validate` lépések
        // semmit nem írnak, ezért kulcs sincs rajtuk: none.
        'POST admin/catalog/plans' => 'guarded',
        'POST admin/catalog/plans/{plan}/versions' => 'guarded',
        'POST admin/catalog/plans/{plan}/versions/{version}/overrides' => 'guarded',
        'POST admin/catalog/plans/{plan}/versions/{version}/overrides/remove' => 'guarded',
        'POST admin/catalog/plans/{plan}/versions/{version}/prices' => 'guarded',
        'POST admin/catalog/plans/{plan}/versions/{version}/publish' => 'guarded',
        'POST admin/catalog/coupons' => 'guarded',
        'POST admin/catalog/coupons/validate' => 'none',
        'POST admin/catalog/token-packages' => 'guarded',
        'POST admin/catalog/token-packages/validate' => 'none',
        'POST admin/catalog/token-packages/{package}/publish' => 'guarded',
        // M7.10: the report file request moves no money — it queues a read (unguarded, keyed);
        // the month close is a finance write behind admin.tenant.active (guarded).
        'POST admin/reports/exports' => 'unguarded',
        // M7.11: a currency statement request queues a read as well (unguarded, keyed).
        'POST admin/reports/statements' => 'unguarded',
        'POST admin/reports/periods/{period}/close' => 'guarded',
        // M7.5 (ADR 0009): a save offer hands out a coupon's discount — guarded like the coupons.
        'POST admin/retention/offers' => 'guarded',
        'POST admin/retention/offers/{offer}/deactivate' => 'guarded',
        // U5: a mentett nézetek és a lista-exportok nem mozgatnak pénzt; kulcs kell
        // (a nézet írás, az export sorba állíthat és auditál), a kivezetett
        // bérlőn is megengedett: egy nézet törlése vagy egy export nem indít semmit.
        'POST admin/views' => 'unguarded',
        'POST admin/customers/export' => 'unguarded',
        'POST admin/subscriptions/export' => 'unguarded',
        'POST admin/documents/export' => 'unguarded',
        'POST admin/payments/export' => 'unguarded',
        'POST admin/dunning/export' => 'unguarded',
        'POST admin/tokens/export' => 'unguarded',

        // A felülbírálás (HUMAN-QUEUE #80 review, PR #100): az átütemezés
        // ÚJ kísérletet ütemez — guarded; a leállítás csak megállít —
        // unguarded, vészkapcsoló.
        'POST admin/dunning/{process}/reschedule' => 'guarded',
        'POST admin/dunning/{process}/stop' => 'unguarded',

        // M7.7 (ADR 0007): the withdrawal of a document's public link only
        // ever ends something, like a stop — unguarded, and reachable on an
        // offboarded tenant.
        'POST admin/documents/{document}/public-link/revoke' => 'unguarded',

        // A connector-írások (HUMAN-QUEUE #71): a leállítás csak megállít —
        // unguarded; a visszaengedés és a számlázófiók-aktiválás mindkettő
        // ÚJ pénzmozgást vagy ÚJ fiskális sorszámtartományt nyit — guarded.
        'POST admin/connectors/gateways/{account}/stop' => 'unguarded',
        // M7.8b (ADR 0014): entering a key puts an account back into service — guarded; removing one only
        // takes it out, and stays reachable on an offboarded tenant — unguarded.
        'POST admin/connectors/gateways/{account}/secret' => 'guarded',
        'POST admin/connectors/gateways/{account}/secret/remove' => 'unguarded',
        'POST admin/connectors/invoicers/{account}/secret' => 'guarded',
        'POST admin/connectors/invoicers/{account}/secret/remove' => 'unguarded',

        // Egy vevő-értesítés kapcsolója (U10): nem mozgat pénzt, és a kikapcsolás
        // kivezetett bérlőn is elérhető maradjon — unguarded.
        'POST admin/customer-notifications/{event}' => 'unguarded',
        // UI v2 U8: a harmless authenticated read, no money or fiscal range moves.
        'POST admin/connectors/gateways/{account}/test' => 'unguarded',
        'POST admin/connectors/invoicers/{account}/test' => 'unguarded',
        'POST admin/connectors/fx/test' => 'unguarded',
        'POST admin/connectors/gateways/{account}/resume' => 'guarded',
        'POST admin/connectors/gateways/{account}/activate' => 'guarded',
        'POST admin/connectors/invoicers/{account}/activate' => 'guarded',
        'POST admin/developer/deliveries/{delivery}/replay' => 'guarded',

        // UI v2 U9 (ADR 0005): the human money actions MOVE money — guarded, an
        // offboarded tenant takes no refund, credit note or restore. The role
        // limits only set a number: unguarded, like the notification switch.
        'POST admin/payments/{payment}/refund' => 'guarded',
        'POST admin/documents/{document}/credit' => 'guarded',
        'POST admin/subscriptions/{subscription}/restore-after-dispute' => 'guarded',
        'POST admin/settings/role-limits/{role}' => 'unguarded',
        // The operator team's writes (HUMAN-QUEUE #126) move no money and write
        // ventSSO, not a tenant's data: unguarded — an offboarded tenant selected
        // for the audit trail must not lock an operator out of deactivating a leaver.
        'POST admin/team/invitations' => 'unguarded',
        'POST admin/team/members/{user}/role' => 'unguarded',
        'POST admin/team/members/{user}/deactivate' => 'unguarded',
        'POST admin/team/members/{user}/reactivate' => 'unguarded',

        // A wizard (ADR 0003, HUMAN-QUEUE #80 review 1a): minden lépés ÚJ
        // service clientet, webhook-végpontot vagy aláírókulcsot hoz létre
        // vagy aktivál — guarded. Az `abandon` kivétel: csak visszavon
        // (deaktivál, revoke), sosem hoz létre vagy aktivál semmit.
        'POST admin/integrations' => 'guarded',
        'POST admin/integrations/{setup}/scopes' => 'guarded',
        'POST admin/integrations/{setup}/client' => 'guarded',
        'POST admin/integrations/{setup}/endpoint' => 'guarded',
        'POST admin/integrations/{setup}/signing-key' => 'guarded',
        'POST admin/integrations/{setup}/probe' => 'guarded',
        'POST admin/integrations/{setup}/awaiting' => 'guarded',
        // Connect V6a: the merchant lists' CSV (audited, may queue) and the
        // merchant refund through `AuthorizeSensitiveOperation`.
        'POST admin/merchants/export' => 'unguarded',
        'POST admin/merchant-payments/export' => 'unguarded',
        'POST admin/merchant-payments/{payment}/refund' => 'guarded',
        'POST admin/integrations/{setup}/complete' => 'guarded',
        'POST admin/integrations/{setup}/abandon' => 'unguarded',
    ];

    $actual = [];

    foreach (app('router')->getRoutes() as $route) {
        if (! str_starts_with($route->uri(), 'admin') || $route->methods()[0] !== 'POST') {
            continue;
        }

        $middleware = $route->gatherMiddleware();

        $hasIdempotency = (bool) array_filter(
            $middleware,
            fn (string $m): bool => $m === 'idempotency' || str_starts_with($m, 'idempotency:'),
        );
        $hasActiveGuard = in_array('admin.tenant.active', $middleware, true);

        $actual[$route->uri()] = match (true) {
            ! $hasIdempotency => 'none',
            $hasActiveGuard => 'guarded',
            default => 'unguarded',
        };
    }

    $actual = collect($actual)->mapWithKeys(fn (string $category, string $uri): array => ['POST '.$uri => $category])->all();

    ksort($expected);
    ksort($actual);

    expect($actual)->toBe($expected);
});

it('van olyan admin útvonal, ami ténylegesen hordozza az admin.tenant.active őrt', function () {
    // A fenti teszt önmagában üres igazság lenne, ha az őr soha senkit nem
    // érintene — ugyanaz az érv, mint a `TenantDirectoryTest`-ben.
    $guarded = [];

    foreach (app('router')->getRoutes() as $route) {
        if (in_array('admin.tenant.active', $route->gatherMiddleware(), true)) {
            $guarded[] = $route->uri();
        }
    }

    expect($guarded)->not->toBe([]);
});
