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
| 19 | **Lehet-e csomagot váltani szüneteltetés alatt, és ha igen, hogyan árazzuk?** Ma **nem lehet**: a `changeNow()` és a `/preview` egyaránt `SubscriptionPaused` (409) választ ad. Amíg a szünet nem állította meg az órát, a szünet alatti váltás arányosítás nélkül maradt, és a periódus mégis teljes áron számlázódott: egy 31 000 → 62 000 felfokozásnál **22 000 Ft** a tenanton, egy 31 000 → 9 000 lefokozásnál **15 613 Ft** a vevőn — utóbbi véglegesített bizonylaton, csak sztornóval javíthatóan. Kétórás szünettel körbevéve a határ meg sem mozdul, tehát a trükk a vevőnek semmibe nem került, és periódusonként ismételhető volt. Az elutasítás visszavonható, egy rossz számla nem — ezért ez a mai válasz. Termékdöntés: (a) marad az elutasítás, (b) engedjük, és a szünet alatti napokat nem számítjuk leszolgáltnak (intervallum-történet kell hozzá), (c) engedjük, és a váltás a visszatéréskor lép életbe. | szüneteltetés élesítése | ⬜ |
| 20 | **A rövidített ablakon több fázist tartalmazó számlázás hangos hibája — mit csinálunk vele?** Ha egy előfizetés a periódusban csomagot vált, majd a periódus vége ELŐTT véget ér (lemondás vagy szünetből lemondás), a futás `RuntimeException`-nel elbukik: a ciklikus díjat a leszolgált napokra kellene vágni ÉS a váltást ezen a rövidített ablakon belül arányosítani. Mért következmény (biztonsági review, 2026-09-13): 03-05 váltás → 03-10 szünet → 03-12 azonnali lemondás → **nulla bizonylat** kilenc leszolgált napra (ebből öt a drága terven), a `billed_through` nem mozdul, tehát a futás **óránként új `billing_run_items` sort** hagy egy már távozott vevő azonosítójával — korlátlanul, a GDPR-törlési útra várva. A hangos hiba jobb a néma rossz számlánál, de a két következmény (elmaradt bevétel + korlátlanul növő személyes adat) döntést kíván. | első ilyen lemondás élesben | ⬜ |
| 21 | **A Stripe fixture-ök újrarögzítése éles sandboxból.** A `tests/Fixtures/stripe/` fájljai **NEM rögzítettek**: a mezőnevek és alakok a publikus Stripe API-dokumentációból származnak, mert a kulcs a #2-n áll. Egy kitalált fixture a saját feltételezésünket méri vissza, nem a szolgáltatót — az adapter *saját* logikáját (összegleképzés, hibaleképzés, idempotencia-kulcs, aláírás) így is méri, de azt nem, hogy a Stripe tényleg ezt küldi. Ugyanez áll a `StripeErrorMapper` kódlistájára és a HUF ×100 szabályra (spec 6.2 maga is kéri az élesítés előtti ellenőrzést). **Amit emiatt NEM tudunk mérni:** (1) hogy a Stripe tényleg századokban és százzal oszthatóan kéri a HUF-ot — az egész összegleképzés ezen áll, és egy 100×-os számla itt dőlne el; (2) hogy a Stripe idempotencia-kulcsa fiók- vagy végpont-hatókörű — ez dönti el, hogy egy ütköző kulcs hibát ad-e vagy **a másik végpont válaszát** (az utóbbi rosszabb); (3) hogy az 5xx-eket JSON-ban vagy edge-HTML-ben kapjuk; (4) hogy a decline-kód lista egyezik-e a maival; (5) hogy a pinnelt `Stripe-Version` létező verzió-e, és alatta a válaszalakok a fixture-ökkel egyeznek-e; (6) hogy a refund objektum státuszlistája teljes-e (a `pending` a dokumentációból került be, és a hiánya kivételt adott egy már lement visszatérítésre); (7) hogy hat dokumentált decline-kód (`call_issuer`, `security_violation`, `not_permitted`, `service_not_allowed`, `invalid_amount`, `duplicate_transaction`) a mai éles listán is így viselkedik-e. A `PAYMENTS_LIVE` billentése előtt újra kell rögzíteni, és a különbséget külön review nézze meg. | `PAYMENTS_LIVE` | ⬜ |
| 22 | **Per-tenant gateway-kulcsok — a `@venture/kms` bekötése.** A spec 21.2 szerint a gateway-kulcsok tenantonként, `@venture/kms` borítékkal titkosítva a `gateway_accounts`-ban élnének. A kms **nem él**, és a platform szabálya szerint ilyenkor nem építünk ideiglenes saját megoldást — pláne nem fizetési hitelesítőkre. Amíg nincs: a titok **env-ből** jön, **egy készlet környezetenként**, a `gateway_accounts` pedig csak azt tartja nyilván, MELYIK fiókról van szó (`external_account_id`, `livemode`, `credential_source`). Ennek két ára van: (1) nem lehet olyan tenantot onboardolni, akinek **saját Stripe-fiókja** van; (2) minden tenant ugyanazon a fiókon fizet, tehát a kimutatás és a payout tenantok között nem válik szét. A `credential_source` CHECK ma csak `'env'`-et enged — a `'kms'` felvétele az a pillanat, amikor valakinek meg kell néznie, él-e már a kms. | első saját fiókos tenant, vagy `PAYMENTS_LIVE` | ⬜ |
| 23 | **A webhook ma nem tudja, melyik bérlőé.** Egy globális `STRIPE_WEBHOOK_SECRET` mellett egy ellenőrzött webhook aláírása igaz, de a tenant-hovatartozás nem derül ki belőle — a #22 következménye. Az M2.3 (webhook fogadás) előtt el kell dőlnie: per-tenant végpont (`/v1/webhooks/stripe/{tenant}`) saját titokkal, vagy a PSP-objektumból visszakeresett tenant. Amíg egy Stripe-fiók van, ez elméleti; a második bérlői fiókkal azonnal éles. | M2.3, vagy első saját fiókos tenant | ⬜ |
| 24 | **A bizonytalan kimenetelű fizetésnek ma nincs feloldó útja — az M2.3-ig a bizonylat beszedhetetlen.** Ha a szolgáltató nem mondja meg, mi történt (5xx, timeout, olvashatatlan válasz), a fizetés `unknown` állapotba kerül. Ez **szándékos**: a másik ág a kétszeres terhelés, és egy `unknown` fizetés élőként tartja a bizonylatot, tehát senki nem terhel rá másodszor. Amíg viszont az M2.3 vissza nem kérdez a szolgáltatóhoz (spec 12.5 4. pont), **nincs kar egy ember kezében sem**: sem újrapróbálni, sem lemondani nem lehet, a számla pedig nyitva marad. Ki kell mondani, mert ez ma egy valódi, ha ritka, elakadási út. A `payment.outcome_unknown` esemény az outboxon jelzi, melyik fizetésekről van szó. | M2.3 (webhook-visszakérdezés) | ⬜ |
| 25 | **A 3DS átirányítási URL az outbox payloadjában.** A `payment.requires_action` esemény `action_url` mezője a szolgáltató hosztolt kihívásának címe, PSP-alakú azonosítókkal (`pi_…`, `acct_…`). Ma **belső** — az `outbox_events` bérlőre szűrt tábla —, tehát nem a 7. tiltás esete. Abban a pillanatban azzá válik, amikor a Webhooks modul (M2.3/M5) elkezdi az outbox eseményeit a bérlők felé továbbítani: akkor vagy ki kell venni a payloadból, vagy a továbbítónak kell kiszűrnie. A `client_secret` sehová nem íródik, az rendben. | a kimenő webhook-továbbítás élesítése | ⬜ |
| 26 | **A fizetést meghaladó vita ma riadót ad, nem elutasítást — és a riadónak nincs olvasója.** Az `openDispute` rögzíti a vitát akkor is, ha a fizetésből már több megy vissza, mint amennyit valaha beszedtünk (két chargeback, vagy chargeback egy visszatérítés után). **Ez szándékos**: a vitát nem mi választjuk, egy kártyatársaság közli, mit tett már meg — elutasítva a webhook-feldolgozó örökké bukna, a válaszadási határidő lejárna, és a vitát automatikusan elveszítenénk. A `dispute.exceeds_payment` esemény jelzi, de **ma egyetlen fogyasztója sincs**. Egy kemény korlátot csak akkor szabad riadóra cserélni, ha a riadóra valaki ránéz: az M2.4 (rekonciliáció) vagy az M5 (admin) előtt el kell dőlnie, ki nézi, és mit tesz vele. | M2.4, vagy az első valódi chargeback | ⬜ |
| 18 | ✅ **LEZÁRVA (2026-09-13, M1.6): a periódus órája megáll.** A szüneteltetés napjaival a periódus **és a horgony** meghosszabbodik — a vevő teljes hónapot fizet és teljes hónapnyi szolgáltatást kap, a következő fordulónap sem veszi vissza. A próbaidő órája is megáll, a periódusvégi lemondás nem jár le szünet alatt, és az ütemezett váltás a határral együtt tolódik. Arányosítani nem kell és intervallum-történetet nem kell vezetni: a szünet ELŐTTI leszolgált napok a szünet pillanatáig terjednek, és ennyit tud a rendszer. Két eset marad félig leszolgált, mindkettő megoldva: aki a szünetből mond le, a szünet előtti napjait fizeti; aki a fordulónap UTÁN szüneteltet, a lezárult hónapot fizeti teljes áron. Kódban: `DatabaseSubscriptions::periodAfterPause()`, `DatabaseBillingRun::servedEndFor()`; tesztek: `tests/Feature/Subscriptions/PauseClockTest.php`. | — | ✅ |
| 17 | ✅ **LEZÁRVA (2026-09-13, M1.6): a #18 döntése rendezte.** A próbaidő alatt szüneteltetett előfizetés próbaidőbe tér vissza, nem aktívba, és a hátralévő ingyenes napjait a szünet hosszával kapja meg. A fordulónapot a visszatérés nem tolja el magától — csak a szünet hosszával. | — | ✅ |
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
| 2026-09-13 | **Szüneteltetés: a periódus órája megáll.** A szüneteltetés napjaival a periódus és a horgony meghosszabbodik; a vevő teljes hónapot fizet és teljes hónapnyi szolgáltatást kap. Nincs szüneteltetés-arányosítás, és nem kell nyilvántartani a leszolgált intervallumokat. | #18 lezárva → M1.6 packet |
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
