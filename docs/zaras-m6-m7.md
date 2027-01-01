# M6–M7 zárási leltár

**Felvéve:** 2027-01-01, a `master` `e57d561f` commitján (`v1.54.0` + az OpenAPI szervercíme).
**Forrás:** `BACKLOG.md` M6/M7 táblák, `docs/ventpay-fejlesztesi-terv.md` M6 DoD, `HUMAN-QUEUE.md`, a git-címkék és a kód.

Jelölés a „Studio” oszlopban: **KELL** — a ventStudio számlázása nem indulhat nélküle · **UTÁNA** — halasztható · **—** nem érinti.

## 0. Ami a kiinduló képhez képest más

- **Az M7.8b kész**, nem nyitott: `v1.49.0`, PR #195. A kódban ott van a két titok-tábla, az admin-bevitel, az `import-env` és a merchant-kulcsok átvezetése. Ami hátravan, az emberi lépés (2. pont).
- **A `v1.51.0`, `v1.52.0`, `v1.53.0` kiadott verzió:** mindháromnak van címkéje és sikeres `release.yml` futása. A CHANGELOG „unreleased” jelölése volt elavult, 44 verziónál.
- **A Studio három csomagja kész** (`v1.54.0`, `ventpay:seed-venthub-catalog`): oldalanként, nettó EUR.

| Csomag | Éves fizetéssel, havonta | Évente egyben | Havi fizetéssel |
|---|---|---|---|
| Site | 29 € | 348 € | 35 € |
| Business | 49 € | 588 € | 59 € |
| Shop | 59 € | 708 € | 71 € |

- **Az AI-kredit hiányzott**, mert a token-lánc csak forintban árult, a `venthub` bérlő pedig csak euróban. Ez a kör megépítette; az ára javaslat (HUMAN-QUEUE #193), a csomagokat a tulajdonos hozza létre a paranccsal.
- **A CI 2026-12-30 óta piros volt a masteren is** (lejárt tesztdátumok, `composer audit`): #208 javítja.

## 1. M6 — nyitott csomagok, a megvalósítás sorrendjében

| # | Cél | Állapot | Blokkoló | Studio |
|---|---|---|---|---|
| **M6.14** EUR token-csomag | A token-lánc euróban is: katalógus, rendelés, tárca-érték, a 2300 kötelezettség forintértéke a vásárlás árfolyamán, maradvány nélkül | ✅ PR #209 | — | **KELL** |
| **M6.15** Fogyasztó-kliens | Egy app (ventStudio, ventSign) a saját terméke tokenjeit vonhassa le a ventHub ügyfeleitől, és semmi mást ne írhasson | ✅ PR #212 | — | **KELL** |
| **M6.11** ventSign token-integráció | 1 aláírás = 1 token; a 25/100/500-as csomag a katalógusban | ✅ a ventPay oldala (PR #213) | az app oldala a ventsign repóban | — |
| **M6.13** ventStudio / ventURL / ventDocs | checkout + jogosultság appononként; Studio AI-kredit | ✅ a ventPay oldala (PR #213) | PR #206 a több-appos vevőhöz; az app oldala a saját repójában | **KELL** |
| **M6.17** Token-tétel értéke | Apró fogyasztásnál se maradjon bent bevétel, és ne írjunk jóvá túl sokat (az M6.14 review-ja találta) | ✅ PR #210 | — | **KELL** |
| **M6.16** Árfolyam a devizás számlán | Az MNB-jegyzés a számlán és a helyesbítőn, a könyvelttel egyezően (az M6.14 review-ja találta) | ✅ PR #211 | élesben `FX_LIVE` kell hozzá (#191) | **KELL** |
| **M6.12** ventCookie | jogosultság-szinkron | ✅ a fogadó a ventcookie repóban megvan | az élesítés emberi lépés | — |
| **M6-DoD** | Végponttól végpontig teszt három család-appra, Null driverrel | ✅ PR #213 (`FamilyAppsAcceptanceTest`) | — | **KELL** |

Az M6.14–M6.17 új szám: a leltár és a review-k közben derült ki, hogy az M6.11 és az M6.13 ezekre épül. Minden PR draft, és egymásra épül: #207 → #208 → #209 → #210 → #211 → #212 → #213.

### M6 DoD

| Feltétel | Állapot |
|---|---|
| Második gateway core-változás nélkül | ✅ SimplePay (M6.1), Elavon (`v1.22.0`) |
| v2 séma-csontváz | ✅ M6.2 |
| Legalább három család-app él ventPay-jel | 🟡 a ventPay oldala három appra teszttel igazolt (ventStudio, ventSign, ventCookie; Null driver); hogy egy app **él**, az a tulajdonos bekötése (2. pont) |
| `m6` tag | a tulajdonosé |

## 2. M6/M7 — emberi lépésre vár (kód nem hiányzik)

| Tétel | HUMAN-QUEUE | Studio |
|---|---|---|
| ventHub szolgáltatás-kliens és visszatérési origin | #182 | **KELL** |
| ventSSO olvasó kliens | #184 | **KELL** |
| AI-kredit ára, token-csomagok létrehozása | #193 | **KELL** |
| ventStudio fogyasztó kliens | #192 | **KELL** |
| Könyvelői átnézés: eurós token, árfolyam a számlán | #188, #190, #191 | az éles indulás előtt |
| KMS-gyűrű, `import-env`, merchant-kulcsok átvezetése (M7.8) | #183 (c) | UTÁNA — addig az env-kulcsok élnek |
| ventMail küldés élesítése | #99 | UTÁNA |
| ventVault archiválás | #100 | UTÁNA |
| SimplePay drótformátum | #61 | UTÁNA |
| Meilisearch, Reverb bekapcsolása | #180, #181 | UTÁNA |
| Élő kapcsolók | #2, #3, #141 | az éles indulásé |

## 3. M7 — nyitott csomagok

| # | Cél | Állapot | Blokkoló | Studio |
|---|---|---|---|---|
| M7.1–M7.7 | kereső, értesítés, országár, bruttó ár, lemondás, kártyalink, bizonylatoldal | ✅ | — | — |
| M7.8a/b | connector-titkok KMS-ben | ✅ | — | — |
| **M7.8-utó** | az env-kulcsok és a `MerchantSecretBox` eltávolítása | ⬜ | az éles `import-env` és `migrate-merchant-keys` lefutása, majd egy kiadás (#183) | UTÁNA |
| **M7.9** | a bérlői taglista (`workspace_members`) frissítése a ventSSO válaszából | 🟡 az üzemeltetői csapat kész | ventSSO-egyeztetés (#173, #126) | UTÁNA |
| M7.10–M7.12 | könyvelési riport, devizás kimutatás, payout-dátum | ✅ | — | — |
| M7.3-utó | újrarögzítés megújításkor; `/v1` az országárakra | ⬜ | tulajdonosi kérés (#178) | UTÁNA |
| M7.4-utó | bruttó token-csomag; a riportok nettója bruttó árnál | ⬜ | tulajdonosi döntés (#179) | UTÁNA — a Studio ára nettó |

## 4. Nyitott PR más munkamenetből

**#206** (`feat/product-entitlements`, draft): termékre szűkített `GET /v1/entitlements?product=`. A Studio-nak **KELL**: a ventHub-ügyfélnek több appja lehet, és szűrő nélkül a Studio egy másik app csomagját kaphatja vissza. Ez a kör nem módosítja; a beolvasztása a tulajdonosé.
