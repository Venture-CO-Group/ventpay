# ADR 0014 — Connector-titkok bevitele az admin felületről, a családi KMS-sel (`venture/kms`)

**Állapot:** Elfogadva — az infrastruktúra az M7.8a packettel (`v1.45.0`, 2026-12-26) épül meg, a funkció (táblák, felület, kapcsolat-teszt, `import-env`, a merchant-kulcsok átvezetése) az M7.8b packettel (`v1.47.0`, 2026-12-26) · **Kapcsolódó:** spec 20.9, 21.2; HUMAN-QUEUE #22, #155, #183; ADR 0004, 0005, 0012 8. és 14.(f); `docs/pci-saq-a-eljaras.md` 3.4; ventTask ADR-0010/0019 (precedens); venture-kms `docs/sealed-secret-v2.md`
**Érinti:** Platform (most), Payments, Invoicing, Admin (M7.8b), deploy

## Kontextus

A spec 21.2 tenantonként, `@venture/kms` borítékkal titkosított gateway- és invoicer-kulcsot ír elő, per-tenant
KEK-kel. Ma telepítésenként egy env-kulcs van (#22), és a `gateway_accounts` szándékosan titok nélküli. A PCI 3.4
ezt eltérésként jelzi.

A tulajdonos döntései:

- a DB-ben tárolt, UI-ból bevitt titok az érvényes, az env csak bootstrap-tartalék (2026-10-14);
- step-up nem kell, a cserét csak az `owner` végezheti, auditálva, érték nélkül;
- teszt módban csak teszt-kulcs fogadható el: élő kulcsra 422 a bemeneten, és a `StripeKeyGuard` nem lazul;
- éles kapcsoló a UI-ból nem billenthető;
- a családi KMS megépítése jóváhagyva (2026-12-12), és — az M7.8a-hoz — a `venture/kms` és a `venture/crypto-core`
  Composer-függőségként (VCS), valamint az `ext-ffi` az image-ben (2026-12-26).

A ventPay PHP 8.3, a `@venture-co-group/kms` TS/WASM. A crypto-core viszont PHP-FFI kötést és kiadott natív
könyvtárat is ad, és a ventTask élesben így használja (`CryptoCoreSecretSealer`, ADR-0019).

## Döntés

1. **Kriptó.** Minden primitív a `venture/crypto-core` PHP-FFI kötésén megy (`ext-ffi`, `ffi.enable=preload`, a natív
   könyvtár tag- és SHA-256-pinnel). A borítékformátum, a kulcsgyűrű és a KEK-származtatás a `venture/kms`
   Composer-csomagban él (venture-kms repó, TS-párral és közös KAT-vektorokkal). A ventPay `app/` alatt
   `sodium_crypto_*` / `openssl_*` hívás nincs; a `tests/Contract/NoRawCryptoTest` őrzi. **Ez nem saját kriptó:** a
   ventPay egyetlen primitívet sem hív, a formátum gazdája a venture-kms, a primitíveké a crypto-core.
2. **Formátum — „SealedSecret v2”** (a ventTask ADR-0019 v2-jével bájtra azonos): base64(JSON
   `{"v":2,"kid":…,"dek":…,"ct":…}`).
   - `dek` = `wrapKey(tenantKek, DEK)`; `ct` = `seal(DEK, aad, titok)`.
   - Kulcssorrend kötött, kanonikus base64, a `kid` mintája `^[a-z0-9]{1,16}$`.
   - Bármilyen eltérés `SealRefused`, részleges titok soha, és a kivétel egyetlen rögzített üzenet, a bemenet nyoma nélkül.
3. **KEK-hierarchia.**
   - **Gyökér-kulcsgyűrű** a trust boxon, env-ben: `VENTPAY_KMS_KEYS` (`kid:base64,…`, egyenként 32 bájt) és
     `VENTPAY_KMS_ACTIVE_KID`. A gyűrű a repóban sehol nem szerepel értékkel; a `deploy/set-secret.sh` az egyetlen
     író, és az új kulcsot `--generate <kid>` a szerveren, `/dev/urandom`-ból állítja elő, és semmi titkosat nem ír ki.
   - **Per-tenant KEK** = `deriveSubkey(root[kid], salt='', info='ventpay/connector-secret/kek/v1|{tenant_id}|{test|live}')`
     (HKDF-SHA256, crypto-core). Nincs tárolva, minden használatkor származtatva. Tenantonként és világonként más
     kulcs, így egy másik tenant vagy világ sorába másolt boríték nem nyílik.
   - Ugyanaz a kulcs két kid alatt érvénytelen gyűrű, csakúgy, mint a nulla kulcs vagy a nem 32 bájtos kulcs.
4. **DEK titkonként.** Minden mentés friss, 32 bájtos DEK-et kap.
5. **AAD** = `ventpay:connector-secret:v1|{tenant_id}|{test|live}|{gateway|invoicer}|{account_id}|{slot}`. A titok a
   sorához és a céljához kötött. A világ **mindenütt** `test` / `live` — az AAD-ban és a KEK-infóban is, soha nem
   logikai érték —, hogy a kettő ne csúszhasson szét. A kötést a Platform `Domain\Secrets\SecretBinding` value
   objectje írja le (tenant, világ, tulajdonos-fajta, fiók, slot), és a konstruktora a kanonikus kisbetűs UUID-t, a
   két fajtát és a `^[a-z][a-z0-9_]{0,31}$` slotot kéri: ami nem ez, az itt, egyszer elbukik, nem egy olyan
   írásmóddal köt, amellyel a titok soha többé nem nyílik. Az AAD-sémát az adapter építi; a szerződés nem
   nyers aad-ot, hanem `SecretBinding`-et vesz.
6. **Precedencia** (M7.8b):
   - ha van DB-sor, **csak** az számít;
   - env-tartalék csak sor hiányában;
   - ha a DB-sor nem nyílik (rossz KEK, sérült sor), **fail-closed** az adott fiókra (`credential_unavailable`), és
     **nincs** csendes visszaesés az env-re, mert az más fiókra irányíthatna.
7. **Bemeneti ellenőrzés, sorrendben, a mentés előtt** (M7.8b):
   - (a) `owner` szerepkör a route-on és a Domain szolgáltatásban is;
   - (b) alak és mód az adapterben. Stripe: `StripeKeyGuard::modeOf()`. A teszt-világba élő kulcs, vagy
     `PAYMENTS_LIVE=false` mellett bármely élő kulcs → **422 `live_key_in_test_mode`**. Élő világba írni
     `PAYMENTS_LIVE=false` mellett → 409 (ADR 0004);
   - (c) **identitás-ellenőrzés a jelölt kulccsal** a szolgáltatónál, egy ártalmatlan olvasással. Stripe: a fiók
     azonosítója egyezzen a `gateway_accounts.external_account_id`-vel, különben **422 `account_mismatch`**;
   - ha a szolgáltató elérhetetlen: 503 `provider_unverifiable`, mentés nincs.
   A `StripeKeyGuard::secretFor()` hívásonkénti módellenőrzése a DB-ből jövő értékre is lefut; boot-időben a DB-t nem
   nézzük, mert az admin által kiváltható DoS volna.
8. **Kapcsolat-teszt a csere után** (M7.8b): a meglévő `GatewayConnectionTest` / `InvoicerConnectionTest` fut a
   tárolt titokkal, az eredmény a fiókra kerül.
9. **Rotáció** (M7.8a-ban kész):
   - **KEK:** `set-secret.sh --generate k2` (a gyűrű append-only, az aktív kid nem mozdul) → `set-secret.sh
     VENTPAY_KMS_ACTIVE_KID` (csak gyűrűbeli kid) → redeploy → `ventpay:secrets:rewrap` → `ventpay:secrets:kek-status`
     minden oszlopra 0 → a régi kid kivétele (emberi lépés).
   - A **rewrap** csak a DEK-et csomagolja újra (a `ct` és az aad nem változik), írás csak teljes `open()` után,
     soronként optimista feltétellel (`WHERE sealed = <régi érték>`); egy közben megváltozott sor kimarad, és a
     következő futás viszi. Az alkalmazott futás tenantonként és világonként egy `connector_secret.rewrapped`
     audit-sort ír: kid-ek, darabszámok, a hibás sorok azonosítói — érték soha. Az audit **kötegenként** készül, a futás
     közben (és a kivétel-ágon is), így a megszakadt futás sem hagy auditálatlan átírt sort; egy nem kötött sor a
     saját világa alatt kerül az auditba.
   - **A rewrap és a státusz a tulajdonosi kapcsolaton fut**, ezért az `ops` konténerből, kézzel — soha az
     ütemezőből (`NoScheduledCommandUsesTheOwnerConnectionTest`), és nem része a `ventpay:run-owner-maintenance`-nek:
     a rotáció ember döntése. **Tenantonként beállítja a tenant-GUC-ot** a kapcsolaton, mert a FORCE RLS a tulajdonos
     szerepet is köti (HUMAN-QUEUE #80): GUC nélkül üres táblát látna, és a `0 sor` tiszta gyűrűnek látszana.
     **Az alkalmazás-szerep kapcsolatán mindkét parancs megtagadja a futást** (`OwnerConnectionRequired`): ott a
    korlátozó `mode_isolation` policy minden sort elrejt, és a „0 sor” a „ez a régi kid kivehető” hamis jele lenne.
    Ezt egy NOSUPERUSER szerepkörrel futó teszt őrzi (a CI és a teszt-tulajdonos superuser, így csak ez bizonyítja).
   - `ventpay:secrets:kek-status`: kidenként sorok oszloponként; nem nulla kilépés a gyűrűn kívüli kid-re, a
     nem jól formált borítékra és a használhatatlan gyűrűre.
   - **A PSP-kulcs maga:** új bevitel a UI-ból. **DEK:** mentésenként új.
   - A **regiszter** (`Domain\Secrets\SealedColumns`) az, amit a két parancs lát; a tulajdonos modul providere
     regisztrálja az oszlopát. A `SealedColumnsAreRegisteredTest` megbukik minden `sealed` / `*_sealed` nevű oszlopon,
     amelyet senki nem regisztrált: az ilyen oszlopot a rewrap soha nem vinné át, és a régi kulcs kivétele után
     olvashatatlanná válna.
10. **Null-út.** Gyűrű beállítva, de könyvtár nélkül a factory egyszer figyelmeztet (`kms.library_unavailable_with_ring`), és a
    `ventpay:verify-deployment` megbukik (seal/open körút + a php-fpm-oldal: `ffi.enable`, olvasható `opcache.preload`, és egy
    gyerek-PHP, amely pontosan azt a fájlt preloadolja, és látnia kell a kötés osztályát — a CLI-bizonyíték önmagában nem
    elég, mert az `ffi.enable=preload` a CLI-ben mindig enged, php-fpm-ben csak preloadolt kódban). Könyvtár vagy gyűrű nélkül a `NullSecretSealer` van kötve: `available()=false`, `unavailableReason()` =
    `crypto_library` vagy `key_ring`; semmit nem pecsétel és nem nyit. A boot soha nem bukik el ettől; egy beállított, de
    érvénytelen gyűrű egyszer logol egy sort, kulcs nélkül. Ilyenkor a (M7.8b) UI titokmezői letiltva, okkóddal;
    minden env-ből működik tovább. **A merchant-kulcsok írása ilyenkor a régi (Encrypter, `key_ciphertext`) formába megy, pontosan mint az M7.8b előtt** — amíg a gyűrű nem használható, a `PUT /v1/merchants/{id}/invoicer` kulccsal nem bukik el; gyűrűvel az írás csak a KMS-be megy, és a másik formát kiüríti. Mindkettő hiányában 409 `invoicer-key-storage-unavailable`. A `migrate-merchant-keys` viszi át később a régi sorokat. A teljes tesztkészlet hitelesítő adat és könyvtár nélkül lefut (a
    `no-secrets-required` CI-job nem tölti le a könyvtárat); a KAT-tesztekhez csak a könyvtár kell
    (`CRYPTO_CORE_LIBRARY`), és ahol a job *kell* hogy legyen neki (a `quality` job), ott a hiánya hiba, nem kihagyás
    (`VENTPAY_REQUIRE_CRYPTO_CORE`).
11. **A #155 (a) Encrypter-kivétel** a tulajdonos megerősítésével kivezetésre kerül; ez M7.8b+ dolga, lásd az
    „Ismert eltérés a tervhez képest” pontot.
12. **ADR 0005 módosítása** (M7.8b): a „connector-titok cseréje” kikerül az összegfüggetlen step-up műveletek közül
    (tulajdonosi döntés). Az M7.8 tervszövegéből a step-up előfeltétel törlendő.

## Az M7.8a hatóköre — ami ezzel a packettel megépült

Felület és titok-tábla nincs; élő kapcsoló nincs.

- **Image és CI.** A produkciós image `ext-ffi`-t kap, és a crypto-core **musl** kiadási fájlját (az image alpine), a
  `infra/crypto-core` tag- és SHA-256-pinje szerint (`fetch.sh`: eltérő hash-re megtagad). A token a `composer_auth`
  BuildKit-secret (`{"github-oauth":{"github.com":"…"}}`), egyetlen `RUN`-ban olvasva — nincs ARG, ENV vagy réteg.
  `ffi.enable=preload`, és az `opcache.preload` kizárólag a crypto-core PHP-kötését tölti be. A fejlesztői image
  `ext-ffi`-t kap, és a könyvtárat is, ha megkapja a secretet. A CI `quality` jobja a linux/glibc kiadási fájlt tölti le
  (`VENTURE_PACKAGES_TOKEN`), hogy a KAT-ok Linuxon is fussanak; a többi job a Composer-telepítéshez kapja a tokent.
- **Composer.** `venture/crypto-core ^0.2.1` és `venture/kms`, VCS-repóból, `ext-ffi` kötelező platform-követelmény.
- **Platform.** `Domain\Secrets\{Secret, SealRefused, SecretBinding, SealedColumn, SealedColumns}`,
  `Domain\Contracts\SecretSealer`; `Infrastructure\Secrets\{VentureKmsSecretSealer, NullSecretSealer, SecretSealerFactory}`;
  a két konzolparancs (`app/Console/Commands`, a testvér-parancsok helyén; a logika a Platform `Application\Secrets` alatt).
- **Deploy.** `set-secret.sh`: `VENTPAY_KMS_KEYS` (append-only; kid egyszer; kulcs egyszer; nem nulla; 32 bájt),
  `VENTPAY_KMS_ACTIVE_KID` (csak gyűrűbeli kid), `--generate <kid>`. `init-env.sh` és a példa-fájlok: üres értékkel.

## A `venture/kms` függőség: fejlesztői pin, és ami kiadás előtt megállítja

> **Állapot (2026-12-26):** a venture-kms PR #6 mergelve, a `v0.3.0` címke él, a `composer.json` `venture/kms: ^0.3.0`,
> az `extra.ventpay-todo-kms-pin` törölve. Az alábbi a pin idejének leírása; a `release-pins.php` őr marad.

A `venture/kms` PHP-kötése a venture-kms PR #6 (`feat/sealed-secret-v2-php`, 0.3.0), amely még nincs mergelve és
címkézve (egy tulajdonosi secretre vár). Addig a `composer.json` a PR **teljes SHA-jára** pinneli
(`dev-feat/sealed-secret-v2-php#1393ab6f…`), és az `extra.ventpay-todo-kms-pin` megnevezi a váltást. Egy ág mozog, egy címke
nem, ezért **`v*` címkére nem építhető image, amíg dev-pin van**: a `release.yml` a build előtt futtatja a
`scripts/release-pins.php`-t, amely megbukik bármely `dev-…`, `…-dev`, `@dev`, `#commit` követelményen a `composer.json`-ban
és bármely dev verzión a `composer.lock`-ban. A váltás: `composer require venture/kms:^0.3.0`, az `extra` kulcs törlése, új lock.
Master- és PR-buildet a pin nem állít meg. **Az őr a címkés kiadást fogja meg, a `deploy.sh <sha>` utat nem** (a master-build image-e dev-pinnel épül): a v0.3.0 címke és a pinváltás előtt ez a kód nem kerülhet a trust boxra, sem címkével, sem SHA-val (HUMAN-QUEUE #183 (b)).

## Modulhatárok

- **Platform** (horizontális, minden modul a `Domain`-ját látja): a fent felsoroltak. A `Secret` value object:
  `#[\SensitiveParameter]` a konstruktoron, nincs `__toString` / `jsonSerialize`, a `__debugInfo` redaktál, a
  `__serialize` kivételt dob; az érték egy `WeakMap`-ben él, mert a `var_export` a tulajdonságokat írja ki.
- **Payments / Invoicing** (M7.8b): `GatewayCredentials` / `InvoicerCredentials` Domain-szerződések, resolverek; a
  kulcsalak-tudás (`sk_`, `rk_`) csak a Stripe adapterben él.
- **Admin** (M7.8b): csak írható mezők, `owner`-kapu. Pénzt nem érint.
- **Publikus API:** a `/v1` nem változik. Csak az admin felületről lehet írni.

## Adatmodell (M7.8b)

- **`gateway_account_secrets`** (Payments) és **`invoicer_account_secrets`** (Invoicing): külön tábla, nem oszlop.
  Oszlopok: `id`, `tenant_id`, `livemode`, `account_id`, `slot`, `sealed`, `kid` (a státuszhoz; a borítékkal egyezést
  teszt őrzi), `key_mode` (`test`/`live`), `set_by_sub`, `set_at`, időbélyegek; `unique (tenant_id, livemode, account_id, slot)`;
  összetett FK; `TenantPolicy` + mód-szűrés. Ujjlenyomat, előtag, utolsó 4 karakter, hossz **nincs**.
  Az oszlop neve `sealed`, tehát a regiszterben kell lennie (a `SealedColumn` `kidColumn: 'kid'`-del).
- **`gateway_accounts.credential_source`** CHECK → `in ('env','kms')`; **`invoicer_accounts.credential_source`**:
  expand–backfill–constraint.
- **Audit:** `connector_secret.replaced` / `.removed` / `.rejected` / `.rewrapped`; a `changes`-ben slot, `key_mode`, kid,
  előző forrás, ok — **érték, hash, hossz soha**. Hash-lánc nem kell (nyitott kérdés).
- **Titok-higiénia:** `dontFlash` bővül (`api_key`, `agent_key`), a kérésnapló és az idempotencia-tár a törzset nem
  tárolja; az idempotencia-ujjlenyomatban a titok helyén a gyökérből származtatott kulccsal képzett digest áll.

## Következmények

- Lezárul a PCI 3.4 eltérése és a spec 21.2 (M7.8b-vel). A spec 21.2 önellentmondó mondata („kizárólag környezeti
  változóból … titkosítva”) a döntés szerint átírandó.
- A #22 első ára (saját Stripe-fiókos tenant) megszűnik a titok oldalán. A webhook-titok tenantonkénti kezelése a
  BACKLOG-ban marad (a tenant az aláírás után derül ki, #23).
- Az image `ext-ffi`-t és egy natív könyvtárat kap; az opcache preload kötelező. A Composer platform-ellenőrzése
  (`vendor/composer/platform_check.php`) miatt `ext-ffi` nélkül az alkalmazás el sem indul — ez az image-ben adott.
- Új üzemi teher: a gyökér-KEK őrzése, mentése és rotációja.

## Kockázatok

1. **A gyökér-KEK elvesztése:** minden DB-titok olvashatatlan. Enyhítés: az env-tartalék a tulajdonos saját tenantjára
   megmarad, és offline másolat kell a `--generate` után, mielőtt bármi pecsételődik (a script ezt kiírja; tulajdonosi tétel).
2. **A mentések a régi KEK-kel nyílnak** a mentési ablak végéig. Közös gyökérrel tenantonkénti crypto-shred nincs
   (HKDF), csak a sor törlése.
3. **A Számlázz.hu agent-kulcsán nincs mód-előtag:** teszt és éles kulcs nem különböztethető meg a bemeneten. Csak a
   meglévő `INVOICING_LIVE` / teszt-prefix őrök védenek.
4. **A FORCE RLS a tulajdonos szerepet is köti:** a rewrap tenantonkénti GUC nélkül üres táblát látna. Teszt őrzi.
5. **Helyi PHP 8.5/8.6 kontra CI 8.3, és darwin `.dylib` / linux-arm64 kontra linux-x86_64:** a KAT-ot a CI-ban Linuxon
   futtatjuk; arm64 Linuxra nincs kiadási fájl (a fejlesztői image ott a Null sealerrel épül, a kiadási commitból
   forrásból lehet építeni).
6. **Lánc-kockázat:** a venture-kms csomagrepókon nincs tag-védelem és PR-idejű CI (registry-átadás 4b); a
   `venture/kms` ma egy PR-ág commitjára pinnelt — a `release-pins.php` ezt kiadás előtt megállítja.

## Ismert eltérés a tervhez képest

> **Állapot (2026-12-26):** az M7.8b lezárta (lásd fent: a merchant-kulcsok átvezetése megépült, a #155 (a) kivétel visszavonva).

- A terv 4. ténye szerint a #155 (a) Encrypter-titkai nem léteznek a kódban. Az M7.8a idejére léteznek: az
  `Invoicing\Infrastructure\MerchantSecretBox` (AES-256-GCM, `VENTPAY_MERCHANT_SECRETS_KEY`, `vpms1.` formátum), a
  `merchant_invoicer_accounts.key_ciphertext` oszlop és a `ventpay:merchant-secrets-status` /
  `ventpay:rotate-merchant-secrets` parancsok. Az M7.8a ezekhez nem nyúl. A KMS-re átvezetésük (újrapecsételés a
  `merchant_invoicer:agent_key` kötéssel, majd a `MerchantSecretBox` és a kulcs kivezetése) az M7.8b/V7a dolga, és tulajdonosi
  döntést kér (lásd HUMAN-QUEUE #183).

## Kérdések és döntések (tulajdonos, 2026-12-26)

1. ✅ A `venture/kms` v0.3.0 címkézése és a `composer.json` váltása `^0.3.0`-ra (2026-12-26).
2. A gyökér-KEK: `set-secret.sh --generate k1`, majd **offline másolat** egy helyen, amit a tulajdonos választ. Csak az élő használatot blokkolja. Amíg a gyűrű üres, a funkció **inert**: a mezők letiltva, okkóddal, az env működik tovább, a boot nem bukik.
3. ✅ **Eldőntve:** per-tenant KEK HKDF-fel (nincs új tábla). Tenantonkénti crypto-shred nincs; a törlés a sor törlése.
4. ✅ **Eldőntve:** az env-kulcsok **tartalékként maradnak EGY kiadásig** az `import-env` után, majd kikerülnek (az eltávolítás későbbi kiadás, HUMAN-QUEUE #183). A feloldás: a DB-beli titok nyer; env csak annak a fióknak, amelynek még soha nem volt tárolt kulcsa; egy tárolt, de **nem nyitható** (vagy utóbb eltávolított) kulcs **fail-closed**, nincs env-visszaesés arra a rekeszre.
5. ✅ **Eldőntve:** a Számlázz.hu teszt/éles kulcs a bemeneten megkülönböztethetetlen — elfogadva őrökkel: `INVOICING_LIVE` az éles világhoz, világonkénti rekesz (az AAD-ban is), audit; élő próba nincs.
6. ✅ **Eldőntve:** a titokcsere auditja nem hash-láncolt, az append-only `audit_logs` elég; érték, hash és hossz soha nem kerül bele.
7. A venture-kms csomagrepók: tag-ruleset a `v*`-ra, és a sourcemap-döntés (registry-átadás 4b). Nyitva, nem ennek a repónak a dolga.
8. ✅ **Eldőntve:** a webhook-titkok és az Elavon-kulcsok tenantonkénti bevitele **nem része ennek a packetnek** — BACKLOG (a #23 routing miatt).
9. ✅ **Eldőntve:** a `MerchantSecretBox` az M7.8b-ben átvezetésre kerül a KMS-re (lásd lent); a #155 (a) Encrypter-kivétel visszavonva (2026-12-26).

## Az M7.8b hatóköre — ami megépült (`v1.47.0`)

- **Táblák.** `gateway_account_secrets` és `invoicer_account_secrets` (bérlő-RLS, `key_mode` = a világ CHECK-kel, összetett
  FK `(tenant_id, livemode, account_id)`), `invoicer_accounts.credential_source` (`env`|`kms`), a `gateway_accounts` CHECK-je
  a `kms`-t is engedi. A séma-migrációk nem töltenek fel adatot (a FORCE RLS-kötött tulajdonos üres táblát látna);
  a betöltés az `import-env` és a UI dolga. A titok-táblák **nem** kapnak `ModePolicy`-t (a képernyő mindkét világot listázza),
  a világot a CHECK és az összetett FK őrzi, a kötés (AAD) pedig tartalmazza.
- **Feloldás.** `GatewayCredentialResolver` / `InvoicerCredentialResolver`: DB, majd env, a 4. pont szerint; a
  `StripeClient` és a `SzamlazzHuInvoicer` ezen át kapja a kulcsot. A `GatewayFactory` / `InvoicerFactory` teszt-mód-felismerése
  a tárolt kulcsot is nézi.
- **Bevitel.** Csak `owner`, step-up nélkül (tulajdonosi döntés; az ADR 0005-ből a „connector-titok cseréje” kikerült).
  Bemeneti őrök sorrendben: éles világ kapcsoló nélkül (`live_world_disabled`), alak, **éles kulcs teszt módban 422
  (`live_key_in_test_mode`, a `StripeKeyGuard::assertWorld`)**, rossz világ, majd a Stripe-nál a jelölt kulccsal `GET /v1/account`
  (401 → `invalid_key`, más hiba → `provider_unverifiable`, az azonosító eltérése → `account_mismatch`). A kapcsolat-teszt a mentés
  után fut. Az audit (`connector_secret.replaced|removed|rejected`) a slotot, a `key_mode`-ot, a kid-et, a forrást és az indoklás
  hivatkozását viszi — a kulcsot, hash-ét, hosszát soha. A mező csak írható: a képernyő „beállítva/nincs”, az utolsó módosítás
  ideje és az aktor; a kulcs nem flash-elődik (`dontFlash`), nem kerül naplóba.
- **Idempotencia.** A `POST …/secret` `Idempotency-Key`-t kér, és a kulcshoz a törzs HMAC-ját köti (`keyed-body`, az `app.key`-ből
  származtatott kulccsal): ugyanaz a kulcs más törzzsel 422, ugyanazzal ugyanaz a válasz.
- **`ventpay:secrets:import-env {tenant} [--provider=] [--mode=]`.** Az env-kulcsokat ugyanazon az ajtón viszi be egy bérlő
  fiókjaiba; felülírni nem ír, kimenete csak kódot és azonosítót mond.
- **Merchant-kulcsok.** `merchant_invoicer_accounts.key_sealed` + `key_kid`; használható gyűrűvel az írás csak a KMS-be megy, gyűrű nélkül a régi formába (10. pont; felülvizsgálat 2026-12-26, PR #195) (kötés: `invoicer`,
  slot `merchant_agent_key`, a fiók a sor azonosítója); az olvasó (`MerchantKeyReader`) az újat nyitja, és hiányában az
  Encryptert — **egy kiadásig**. `ventpay:secrets:migrate-merchant-keys [--clear-legacy]` visszafordítható átvezetés: a régi
  forma marad, amíg a `--clear-legacy` ki nem üríti, és azt is csak ott, ahol az új forma nyílik. A `ventpay:rotate-merchant-secrets`
  és a státusz csak a régi formát látja. A `MerchantSecretBox` és a kulcs kivezetése a következő kiadás dolga.

### Visszagörgetés (M7.8b)

A migrációk bővítők, a régi image figyelmen kívül hagyja őket. **De:** a kiadás után, gyűrűvel írt merchant-kulcsnak nincs régi
formája (`key_ciphertext` üres), ezért a régi image-en ez a kulcs nem nyílik, és a merchant számlázása `NotConfigured` — fail-closed,
a kulcsot újra be kell kérni a merchanttól. Gyűrű nélkül írt (régi formájú) kulcsok és az env-kulcsok érintetlenek. A `--clear-legacy`
előtt a visszagörgetés tehát biztonságos; utána a kulcsoknak a KMS-ben kell maradniuk.

### Eltérések a tervtől (M7.8b)

- Az eltávolított kulcsú fiók hitelesítő nélkül marad (`credential_source` marad `kms`), env-visszaesés nincs (a tulajdonos elfogadta).
- Az admin-írások POST-ok (`…/secret`, `…/secret/remove`), a meglévő stílus szerint, nem PUT/DELETE; a webes űrlap átirányítást
  és hibakódot kap, a JSON-kliens 422/409/503 Problemet.
- A merchant-kulcs kötése `owner=invoicer`, slot `merchant_agent_key`, fiók = a `merchant_invoicers` sor azonosítója — az `OWNERS`
  lista az M7.8a-ban rögzített, ezért nem `merchant_invoicer:agent_key`.
- Inaktív számlázófiók kulcsa pecsételődik, de nem kap kapcsolat-tesztet (`NotConfigured`).
- A `CredentialRejected`, `CredentialUnavailable`, `CredentialStatus` a Platform Domain-ben él (két modul használja).
