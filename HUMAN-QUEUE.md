# HUMAN-QUEUE.md — amit nem gép csinál

A runner ezeket a tételeket **soha nem lépi át és soha nem zárja le**. A rendszer Null driverrel
teljesen működik nélkülük; ezek az élesítés feltételei.

Állapot: ⬜ nyitott · 🟡 folyamatban · ✅ kész

| # | Tétel | Blokkolja | Állapot |
|---|---|---|---|
| 1 | **Számlatükör jóváhagyása könyvelővel** — a spec 14.2 táblája és a leképzések átnézése | `LEDGER_AUTHORITATIVE=true` | ⬜ |
| 2 | **Stripe fiók + éles kulcsok**, a HUF összegkezelési szabály ellenőrzése a hatályos doksiban | `PAYMENTS_LIVE=true` | ⬜ |
| 3 | **Számlázz.hu agent kulcs**, számlaszám-tartomány, teljesítési dátum konvenció, Agent API mezőnév- és hibakód-ellenőrzés | `INVOICING_LIVE=true` | ⬜ |
| 4 | **Adótanácsadói megerősítés:** OSS-regisztráció, MNB árfolyamválasztás bejelentése, fordított adózás számlaszövege, számlaszöveg-követelmények | M3 élesítés | ⬜ |
| 5 | **MNB árfolyam-szolgáltatás** hívási formájának ellenőrzése | `FX_LIVE=true` | ⬜ |
| 6 | **Adatkezelési tájékoztató** frissítése a spec 21.4 táblája alapján | v1 launch | ⬜ |
| 7 | **Dispute képviseleti folyamat** — ki válaszol, milyen bizonyítékkal, milyen határidőn belül | M2 élesítés | ⬜ |
| 8 | **Visszatérítési politika** — mikor sztornó, mikor helyesbítő, ki hagyja jóvá | M3 élesítés | ⬜ |
| 9 | **PCI SAQ-A önértékelés** kitöltése és évenkénti megújítása | v1 launch | ⬜ |
| 10 | 🟡 **RÉSZBEN ELDŐLT (2026-09-13):** a váltás indoklása kódolt enum + opcionális megjegyzés lesz, a megjegyzésre külön megőrzési szabállyal (M1.5 packet). A többi szabad szövegű auditmező megőrzési ideje továbbra is jogi döntés. Eredeti szöveg: — az `audit_logs.changes` szabad szövegű mezői ügyfélre utaló adatot fognak vinni, és a `config/ventpay.php` `retention` blokkjában ma nincs rájuk szabály. Jogi döntés: hány év, és mi a törlési út a fiskális megőrzés mellett. **Konkrét, már élő csatorna:** a `POST /v1/subscriptions/{subscription}/change` kötelező `reason` mezője kliens által küldött szabad szöveg (max 200 karakter), és változtatás nélkül landol az `audit_logs.changes`-ben és a `subscription_events.reason`-ben — mindkettő grant-tel append-only, törlési út nélkül. Döntés kell: kódolt indoklás-enum + retention-nel fedett megjegyzés, vagy kimondott megőrzési szabály. | valós adat betöltése | ⬜ |
| 18 | ✅ **ELDŐLT (2026-09-13): a periódus órája megáll.** A szüneteltetés napjaival a periódus meghosszabbodik — a vevő teljes hónapot fizet és teljes hónapnyi szolgáltatást kap. Ez megkerüli a „mely napokat szolgáltuk le" kérdést: arányosítani nem kell, intervallum-történetet nem kell vezetni. **Amíg az M1.6 packet nincs kész, a kód a régi szabályt követi** (a fordulónapi állapot dönt), tehát a szüneteltetés élesítése előtt a packetnek meg kell lennie. Eredeti szöveg: — a kód mai szabálya: **a fordulónapi állapot dönt.** Ha az előfizetés a periódus végén számlázható állapotban van, a **teljes** periódust kiszámlázzuk, akkor is, ha közben szünetelt (pl. szünet 03-10, visszatérés 03-20 → 31 000 Ft, a tíz szüneteltetett nappal együtt). Ha a fordulónapon szünetel, semmit nem számlázunk arra a hónapra. A szüneteltetett napok levonásához tudni kellene, mely napokat szolgáltuk le ténylegesen — amit a fázisok nem tartanak nyilván (azok plan-váltást követnek, nem szüneteltetést). **Termékdöntés kell: a szüneteltetett nap díjköteles-e?** Ha nem, a javítás a periódusra szűkített kérdés (volt-e kilépés a számlázható állapotból a periódus ablakán belül). *(A periódus lezárulta UTÁN indított szünet nem ide tartozik: abban a hónapban nulla szüneteltetett nap van, azt kiszámlázzuk — kódban megoldva.)* | szüneteltetés élesítése | ⬜ |
| 17 | ⚠️ **A #18 döntése felülírja.** Ha a periódus órája megáll, a visszatérés nem tol el fordulónapot: a periódus ott folytatódik, ahol abbamaradt. A tétel az M1.6 packettel együtt zárul. Eredeti szöveg: — a próbaidő alatt szüneteltetett előfizetés a visszatérés napjától kezd fizetni, tehát a fordulónap oda kerül (március 1-i regisztráció, március 5-i szünet, szeptember 1-i visszatérés → 1-je marad, de a próbaidőből hátralévő napok elvesznek). Alternatíva volna a hátralévő próbanapok jóváírása. Termékdöntés, nem hiba. | első szüneteltetés élesben | ⬜ |
| 16 | ✅ **ELDŐLT (2026-09-13): a fordulónap a próbaidő végére kerül** — ez a mai kódviselkedés, megerősítve. Kódváltozás nincs. Eredeti szöveg: — az első fizetős periódus a próbaidő végétől indul, tehát a számlanap is oda kerül (január 31-i regisztráció + 14 nap → 14-e lesz a fordulónap, nem 31-e). A spec 17.3 a kezdés napjáról beszél; ez termékdöntés, nem hiba, de ki kell mondani. | első próbaidős plan élesítése | ⬜ |
| 15 | **Ügyféladat törlési útja** — nevesítve: `subscription_events.note` (a váltás megjegyzése, ma 730 napos időalapú ürítéssel, de **kérésre-törlési út nélkül**) és `billing_documents`-szel rendelkező ügyfélnél a `restrictOnDelete` miatt nincs törlési út, csak anonimizálás. Továbbá a `customers.email` és a `subscription_events` aktorazonosítója nem tartozik a számviteli megőrzés alá (a név, cím és adószám igen, spec 21.4), de ma nincs rájuk törlési vagy anonimizálási út, és a `retention` blokk sem nevezi meg őket. Jogi döntés, ugyanaz a kör, mint a #10 és a #12. | első törlési kérés | ⬜ |
| 14 | **Tenant-megszűnés (offboarding) útja** — a kiadott katalógusverziót az alkalmazás role-ja nem törölheti (grandfathering), a tulajdonos igen. Egy megszűnő tenant adatainak sorsa (mit őrzünk meg a nyolcéves számviteli kötelezettség miatt, mit törlünk GDPR-kérésre, és ki futtatja) jogi és üzemeltetési döntés. | első ügyfélkilépés | ⬜ |
| 13 | **A sávos árazás példaszámai** — a spec 8.3 modell-leírást ad, számpéldás táblát nem. A tesztek saját sávtáblát használnak (100/80/50 egységár), és a `tiered_graduated`/`tiered_volume` értelmezése ezen áll. Üzleti jóváhagyás kell, hogy ez a sávhatár-értelmezés (felső határ inkluzív) az, amiben megállapodunk az ügyfelekkel. | első sávos plan élesítése | ⬜ |
| 12 | **A `ventvault-pending/` átmeneti archívum megőrzése és törlése** — amíg a ventVault nincs bekötve, a számla PDF-ek **titkosítatlanul** ülnek a lokális köteten (a ventVault per-objektum DEK / per-tenant KEK borítékolása épp ez lenne), és a `retention` blokkban nincs rájuk szabály. Ugyanaz a jogi döntés, mint a #10. | valós számla archiválása | ⬜ |
| 11 | **Éles DB role-topológia ellenőrzése** — ki futtatja a migrációt, ki a ledger-egyenleg frissítést, és superuser-e ott az owner. Dev/CI-ben igen, ezért a `ledger_snapshot_refresh` policy ága futásidőben nincs tesztelve (ADR 0002). | éles telepítés | ⬜ |

## Tulajdonosi döntések — naplózva

A review-kapukat a tulajdonos nyitja és zárja, nem a runner. Ami eddig eldőlt:

| Dátum | Döntés | Hol érvényes |
|---|---|---|
| 2026-09-10 | **Auto-merge engedélyezve** zöld CI mellett, squash-mergével. Közvetlen push az alapágra továbbra is tilos. | `CLAUDE.md` 9., `.claude/rules/venture-platform.md` |
| 2026-09-10 | **`aikido` és `nightvision` kivezetve** a kapuk közül — automata biztonsági szkenner így nem marad a sorban, a security review kézi. | `CLAUDE.md` 9., fejlesztési terv 0.5 és B melléklet |
| 2026-09-10 | **`coderabbit` a review-kapu**, minden PR-on és `make review`-val. | `.coderabbit.yaml` |
| 2026-09-10 | **composer platform-pin PHP 8.3-ra**, hat Symfony komponens 8.1 → 7.4 LTS. | `composer.json`, `composer.lock` |
| 2026-09-13 | **Szüneteltetés: a periódus órája megáll.** A sz��neteltetés napjaival a periódus meghosszabbodik; a vevő teljes hónapot fizet és teljes hónapnyi szolgáltatást kap. Nincs szüneteltetés-arányosítás, és nem kell nyilvántartani a leszolgált intervallumokat. | #18 lezárva → M1.6 packet |
| 2026-09-13 | **A fordulónap a próbaidő végére kerül.** Január 31-i regisztráció + 14 nap → 14-e a fordulónap. Ez a mai kódviselkedés, megerősítve. | #16 lezárva, kódváltozás nincs |
| 2026-09-13 | **Sztornózott periódus újraszámlázható.** A `(subscription_id, period_start)` egyediség csak a nem sztornózott bizonylatokra vonatkozik, tehát egy hibás bizonylat sztornója után a javított kiállítható ugyanarra a hónapra. | M1.5 packet |
| 2026-09-13 | **Az indoklás kódolt enum + opcionális megjegyzés.** A zárt lista az auditnyom, a szabad szöveg külön mezőbe kerül, saját megőrzési szabállyal és törlési úttal. | #10/#15 részben lezárva → M1.5 packet |

Nyitott döntések a `PHASE.md` végén.

## Hosszú átfutású folyamatok — M0 alatt indítandók

Ezek hetekbe kerülnek, és nem a kód blokkolja őket. **Az M0 első napján indítsd.**

| Folyamat | Miért most |
|---|---|
| Stripe fiók verifikáció | üzleti dokumentumok, banki adatok, átfutás |
| Számlázz.hu előfizetés + Agent kulcs igénylés | adminisztratív átfutás |
| OSS-regisztráció megbeszélése az adótanácsadóval | jogi átfutás, negyedéves bevallási ciklus |
| MNB árfolyamválasztás bejelentése a NAV felé | adótanácsadói egyeztetés után |
| Könyvelői egyeztetés a számlatükörről | a #1 tétel előfeltétele |

<!-- null-drivers:start -->

## Null driverek — amíg ezek futnak, nincs élesítés

> Ezt a szakaszt a `php artisan ventpay:human-queue` írja. Kézzel ne szerkeszd.

| Képesség | Aktív driver | Kapcsoló | Mi kell az élesítéshez |
|---|---|---|---|
| Fizetés | `null` | `PAYMENTS_LIVE` | Stripe adapter (M2) és éles kulcsok — #2 |
| Számlázás | `null` | `INVOICING_LIVE` | Számlázz.hu Agent adapter (M3) és agent kulcs — #3 |
| Árfolyam | `null` | `FX_LIVE` | MNB adapter (M3) és a hívási forma ellenőrzése — #5 |
| E-mail | `null` | `VENTMAIL_ENABLED` | ventMail bekötése — a ventPay saját mailert nem épít |
| Fájltárolás | `null` | `VENTVAULT_ENABLED` | ventVault bekötése — a PDF-archívum nyolc éves megőrzésű |

<!-- null-drivers:end -->
