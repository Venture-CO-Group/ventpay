# Átadás a ventSSO-nak — saját kiszolgálású betűtípusok (2026-10-13)

**Miért:** a ventSSO a belépő- és fiókoldalakon a Google Fonts-ról tölti a betűtípusokat
(`resources/views/auth/layout.blade.php`: `fonts.googleapis.com`, `fonts.gstatic.com`). Így minden
oldalbetöltés elküldi a látogató IP-címét a Google-nek — harmadik országba irányuló adattovábbítás
jogalap nélkül (GDPR; LG München, 3 O 17493/20, 2022). A ventPay biztonsági reviewja jelezte; a
tulajdonos 2026-10-13-án a saját kiszolgálás mellett döntött.

**Mi van készen:** a `@venture-co-group/design` **0.4.0** szállítja a három betűtípust (Space Grotesk,
Inter, JetBrains Mono — változtatható súlyú woff2, Latin + Latin Extended, ő/ű benne; OFL 1.1, a
licencek a `dist/fonts/`-ban).

**Teendő a ventSSO-ban:**

1. A design-csomag 0.4.0-ra emelése (a ventSSO ma `@venture/design` néven, `file:../venture-design`
   linkkel hivatkozik rá — a link már a 0.4.0-t adja; a csomag neve `@venture-co-group/design`).
2. `import "@venture-co-group/design/fonts.css"` (vagy a link nevén) a belépő- és az admin-felület
   belépési pontjában; a Vite a woff2-ket a saját originről szolgálja ki.
3. A `auth/layout.blade.php` három Google-sorának (`preconnect` ×2, stylesheet) törlése.
4. A CSP-ből a `fonts.googleapis.com` és a `fonts.gstatic.com` kivétele.
5. Ellenőrzés: böngészőben egyetlen kérés se menjen Google-hostra; `document.fonts.check('16px "Inter"')`
   igaz.

A ventPay ugyanezt a `v1.4.0`-ban megcsinálta (`resources/js/admin/main.ts`,
`docker/prod/caddy/snippets/security-headers.caddy`).
