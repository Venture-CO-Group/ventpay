# Általános Szerződési Feltételek — fizetős előfizetések

**Verzió:** 1.1 · **Hatályos:** 2026-11-01 · **Állapot:** a közzétett, megváltoztathatatlan szöveg `resources/legal/aszf/1.1.md`, állandó cím: https://pay.ventureco.app/aszf/1.1 (hatályos: https://pay.ventureco.app/aszf, amint az 1.1 lesz a `current`). Az előző változat: **1.0**, hatályos 2026-10-28-tól, KÖZZÉTÉVE — https://pay.ventureco.app/aszf/1.0 (a tulajdonos jóváhagyta 2026-10-28-án, HUMAN-QUEUE #113), változatlanul elérhető; a szolgáltató 2026-10-28-tól a Venture CO Group Kft. (korábban Venture CO Scribers Kft.). A korábbi munkaverzió-jelölés 2026-10-13 volt.

**Változások:**

- 2026-11-01: 1.1 — Elavon mint választható fizetési szolgáltató (tulajdonosi döntés). A fizetési
  partner bérlőnként (Venture-szolgáltatásonként) választható: Stripe Payments Europe Ltd. vagy
  Elavon Financial Services DAC (magyarországi értékesítője: NOVOPAYMENT Kft.). Érintett pontok:
  3.1., 5.2., 5.4., 10. Az 5.2. pont azt is helyesbíti, hogy a Szolgáltató a kártya lejárati
  hónapját és évét tárolja (az 1.0 szerint „a lejáratot nem látja és nem tárolja" — ez a Stripe
  mellett sem volt pontos).
- 2026-11-02 (a kiadás előtt — a `v1.22.0` nem volt címkézve és élesítve, az 1.1-et senki nem láthatta és nem fogadhatta
  el): a tulajdonos válaszai a jogász kérdéseire — a NOVOPAYMENT Kft. „az Elavon magyarországi értékesítője” (nem
  „viszonteladója”). A 4.3. pont 30 napja minden szolgáltatásra marad; a Vemoa-előfizetésnél a C. melléklet C.3.3. pontja
  15 napot ír (a melléklet az irányadó).

> **Belső megjegyzés, nem része a közzéteendő szövegnek.** Ez a munkapéldány. A **közzétett,
> megváltoztathatatlan** szöveg a `resources/legal/aszf/1.1.md` (az előző: `1.0.md`) — a ventPay
> maga szolgálja ki (`/aszf`, `/aszf/1.0`, `/aszf/1.1`; `config/ventpay.php` `legal`); a hash-ét a
> `tests/Feature/Platform/PublicTermsPagesTest.php` rögzíti. Ez a szöveg a ventPay tényleges
> működését írja le (előre fizetés, kártyás terhelés, dunning, lemondás), és összhangba hozza a
> fizetési oldalon megjelenő három mondatot — lásd a **B. mellékletet**. Ha a ventPay működése
> (pl. a dunning ütemezése, `config/ventpay.php`) változik, ezt a szöveget is módosítani kell, és
> **új verzióként** közzétenni (új fájl `resources/legal/aszf/<verzió>.md`, új `current`) — a
> verziószám a kártya-hozzájárulás szövegében is szerepel, a régi változat a címén marad.

---

## 1. A szolgáltató

| | |
|---|---|
| Név | Venture CO Group Kft. |
| Székhely | 1036 Budapest, Pacsirtamező utca 65. VI. em. 4. ajtó |
| Cégjegyzékszám | 01-09-437392 |
| Adószám | 32687062-1-41 |
| Közösségi adószám | HU32687062 |
| Ügyfélszolgálat (e-mail) | support@ventureco.group |
| Tárhelyszolgáltató | Vultr Holdings LLC (EU adatközpont, Frankfurt) |

(a továbbiakban: **Szolgáltató**)

## 2. A feltételek hatálya

2.1. Ezek a feltételek a Szolgáltató által nyújtott Venture szolgáltatások (például a ventMail és a
Vemoa) **fizetős előfizetéseire** vonatkoznak: a megrendelésre, a díjfizetésre, a megújulásra, a
csomagváltásra és a megszűnésre. A szolgáltatás tartalmát és használatának szabályait az adott
szolgáltatás saját felhasználási feltételei írják le. Egy szolgáltatás különös feltételeit e
feltételek melléklete tartalmazhatja (a Vemoa-előfizetésé a C. melléklet).

2.2. **Vevő** az, aki az előfizetést megrendeli. **Fogyasztó** az önálló foglalkozásán és
gazdasági tevékenységén kívül eljáró természetes személy; **vállalkozás** minden más vevő.

2.3. A szerződés elektronikus úton jön létre, nem minősül írásba foglalt szerződésnek, a
Szolgáltató nem iktatja; nyelve magyar. A feltételek mindenkor hatályos változata a
https://pay.ventureco.app/aszf címen, a korábbi és a hatályos változatok a verziószámukkal
(például https://pay.ventureco.app/aszf/1.0) érhetők el.

## 3. Megrendelés

3.1. A Vevő a szolgáltatás felületén díjcsomagot választ, majd a Szolgáltató fizetési
partnerének (5.2. pont) oldalán megadja és elmenti a bankkártyáját.

3.2. A kártya mentése előtt a Vevő kifejezetten elfogadja ezeket a feltételeket, és hozzájárul
a kártyája jövőbeli terheléséhez (5.3. pont). A szerződés a kártya sikeres mentésével jön
létre; erről a Vevő visszaigazolást kap.

3.3. Vállalkozás vevő a cégnevét és adószámát (közösségi adószámát) is megadja; a számla erre a
névre és adószámra szól. A megadott adatok helyességéért a Vevő felel.

## 4. Díjak

4.1. A díjcsomagok havi díját az **A. melléklet** tartalmazza. A díjak **nettó** díjak: a
számlán ehhez a Vevő helyének megfelelő általános forgalmi adó adódik hozzá (belföldön 27%).
Uniós vállalkozás vevő érvényes közösségi adószáma esetén a számla fordított adózású lehet.

4.2. A díj az előfizetési **periódusra** (egy hónapra) szól, és **előre** fizetendő (5.1. pont).

4.3. A díjak változásáról a Szolgáltató legalább **30 nappal** a hatálybalépés előtt értesíti a
Vevőt. Az új díj a hatálybalépés utáni első periódustól alkalmazandó; aki nem fogadja el, a
periódus végére díjmentesen lemondhat.

## 5. Fizetés

5.1. **Előre fizetés.** Az első periódus díját a kártya mentése után **azonnal** terheljük; minden
további periódus díját **a periódus első napján**. Az előfizetés lemondásig automatikusan
megújul.

5.2. **Fizetési partner.** A kártyás fizetést az adott szolgáltatáshoz (Venture-szolgáltatáshoz)
választott fizetési szolgáltató (a továbbiakban: **fizetési partner**) bonyolítja. Fizetési partner
lehet:

- a **Stripe Payments Europe Ltd.** (Írország), illetve
- az **Elavon Financial Services DAC** (székhely: Block F1, Cherrywood Business Park, Loughlinstown,
  Dublin 18, Írország; cégjegyzékszám: 418442 (Írország); közösségi adószám: IE9568650O), amelynek
  magyarországi értékesítője a **NOVOPAYMENT Kft.** (székhely: 1034 Budapest, Tímár utca 20.
  IV. em.; cégjegyzékszám: 01 09 302898; adószám: 26118853-2-41).

Hogy egy szolgáltatásnál melyikük a fizetési partner, azt a fizetési oldal és a szolgáltatás
melléklete (ha van) tünteti fel. A kártyát a Vevő a fizetési partner által működtetett oldalon adja
meg. A kártyaadatokat kizárólag a fizetési partner kezeli; a Szolgáltató a kártyaszámot és a
biztonsági kódot nem látja és nem tárolja — csak a kártya típusát, utolsó négy számjegyét, lejárati
hónapját és évét, valamint a fizetési partner által a mentett kártyához adott azonosítót.

5.3. **Hozzájárulás a jövőbeli terhelésekhez.** A kártya mentésével a Vevő felhatalmazza a
Szolgáltatót, hogy a kártyát az előfizetés díjaival, az e feltételekben meghatározott
időpontokban és összegben, külön jóváhagyás nélkül terhelje, amíg az előfizetés meg nem szűnik
vagy a kártyát el nem távolítja. A hozzájárulás szövegét, idejét és a hozzájárulás helye szerinti
országot a Szolgáltató a vita esetére megőrzi (IP-címet nem tárol, csak az országkódot).

5.4. **Kártyacsere.** A Vevő a mentett kártyát a szolgáltatás felületéről elérhető, a fizetési
partner által működtetett oldalon cserélheti le.

5.5. **Sikertelen terhelés.** Ha a terhelés nem sikerül, a Szolgáltató értesíti a Vevőt, és a
kártyát a sikertelenséget követő **1., 3., 5. és 7. napon** újra megkísérli terhelni. A
szolgáltatás ez alatt is elérhető; ha a díj a **14. napig** nem fizethető meg, a szolgáltatás
korlátozott (csak olvasható) módban érhető el, a **30. napon** pedig az előfizetés megszűnik. A
Vevő a kártyacserével (5.4. pont) bármikor rendezheti a tartozást.

5.6. **Számla.** A Szolgáltató minden terhelésről elektronikus számlát állít ki (Számlázz.hu), és
e-mailben küldi meg.

## 6. Csomagváltás

6.1. **Magasabb csomagra** a Vevő bármikor válthat; a váltás azonnal érvényes. A periódus hátralévő
napjaira eső különbözetet a Szolgáltató napra arányosítva a **következő periódus** számláján
számolja el.

6.2. **Alacsonyabb csomagra** a Vevő a periódus végére válthat; ekkor a váltás a következő
periódustól érvényes, külön elszámolás nélkül. Ha a szolgáltatás felülete periódus közbeni
váltást is lehetővé tesz, a különbözet jóváírása a következő periódus számláján jelenik meg.

## 7. Lemondás és megszűnés

7.1. A Vevő az előfizetést **bármikor lemondhatja** a szolgáltatás felületén. A lemondás a
**folyamatban lévő periódus végén** lép hatályba; addig a szolgáltatás elérhető, és újabb
terhelés nincs. A már megfizetett periódus díját — a 8. pontban írt eset kivételével — a
Szolgáltató nem téríti vissza.

7.2. A periódus végéig a lemondás visszavonható.

7.3. A Szolgáltató az előfizetést azonnali hatállyal megszüntetheti, ha a Vevő a szolgáltatás
felhasználási feltételeit súlyosan megszegi; ilyenkor a megfizetett díj nem jár vissza.

7.4. Ha a periódus közbeni csomagváltás (6. pont) után az előfizetés megszűnik, és így nincs
következő számla, a különbözetet a Szolgáltató külön számlával, illetve jóváírással rendezi.

## 8. Elállási jog (fogyasztóknak)

8.1. A fogyasztó a szerződéstől a megkötését követő **14 napon belül** indokolás nélkül elállhat
(45/2014. (II. 26.) Korm. rendelet 20. §). Az elállási nyilatkozatot az 1. pontban megadott
e-mail-címre kell elküldeni; a rendelet 2. melléklete szerinti nyilatkozatminta használható.

8.2. A fogyasztó a megrendeléskor **kifejezetten kéri a szolgáltatás azonnali megkezdését**, és
tudomásul veszi, hogy elállás esetén az elállásig nyújtott szolgáltatás **arányos díját** meg kell
fizetnie (25. §). Elálláskor a Szolgáltató a megfizetett díj és az arányos díj különbözetét
legkésőbb 14 napon belül, a fizetéskor használt kártyára téríti vissza.

## 9. Panaszkezelés, jogviták

9.1. Panaszt az 1. pontban megadott e-mail-címen lehet tenni; a Szolgáltató 30 napon belül
írásban válaszol.

9.2. A fogyasztó a lakóhelye vagy tartózkodási helye szerint illetékes, illetve a Szolgáltató
székhelye szerinti **békéltető testülethez** fordulhat. A Szolgáltató székhelye szerint illetékes
testület a Budapesti Békéltető Testület (1016 Budapest, Krisztina krt. 99. I. em. 111.; levelezési
cím: 1253 Budapest, Pf. 10.; e-mail: bekelteto.testulet@bkik.hu).

9.3. A szerződésre a magyar jog irányadó.

## 10. Adatkezelés

A számlázási és fizetési adatok kezelését a Szolgáltató adatkezelési tájékoztatója írja le, amely
az adott szolgáltatás felületén érhető el (a Vemoa-előfizetésnél: https://vemoa.app/adatvedelem).
A számlázási adatokat a Szolgáltató a számviteli törvény szerinti ideig
(8 év) őrzi meg. A fizetési partnernél (5.2. pont) tárolt ügyféladat (például az e-mail-cím) és a
mentett kártya adatai az ügyfél adatainak törlésekor sem törlődnek automatikusan a fizetési
partnernél (tulajdonosi döntés, 2026-10-13; 1.1-ben mindkét fizetési partnerre általánosítva); a
fizetési partner adatkezelése a fizetési partner saját tájékoztatója szerint történik.

## 11. A feltételek módosítása

A Szolgáltató a feltételeket egyoldalúan módosíthatja; a módosításról legalább **30 nappal** a
hatálybalépés előtt e-mailben értesíti a Vevőt. A díjakat érintő módosításra a 4.3. pont
vonatkozik. A módosított feltételek új verziószámot kapnak; a korábbi változatok a 2.3. pontban
írt címen elérhetők maradnak.

---

## A. melléklet — díjak (ventMail)

Havi díj, nettó, + ÁFA (tulajdonosi döntés, 2026-10-12, HUMAN-QUEUE #112):

| Csomag | HUF | EUR | USD |
|---|---|---|---|
| Pro | 5 990 | 16 | 18 |
| Business | 8 990 | 25 | 29 |

A Vemoa-előfizetés díjait és különös feltételeit a **C. melléklet** tartalmazza
(`docs/jog/aszf-vemoa-melleklet.md`; közzétéve: https://pay.ventureco.app/aszf/vemoa).

## B. melléklet — a fizetési oldal szövegei (belső, nem közzéteendő)

A fizetési oldalon három mondat jelenik meg. Mind ugyanarra a dokumentumra, **ennek a verziónak**
a feltételeire hivatkozik, így egy állítást tesznek:

| # | Hol | Szöveg | ÁSZF |
|---|---|---|---|
| 1 | a gomb előtt kipipálandó (ha a `VENTPAY_TERMS_URL` be van állítva) | „I accept the Terms of Service (version 1.0). I ask for the service to start now, and I acknowledge that if I withdraw within 14 days I pay for the part already provided." | 3.2., 8.2. |
| 2 | a gomb fölött; **ezt rögzíti a ventPay mandátumként** (`hosted-card-setup-2026-10d`; a 2026-10-13-as munkaverziót nevező `-10b` a már rögzített mandátumokon marad) | „By saving this card you allow the merchant to charge it for the subscription's recurring fees, at the times and in the amounts set out in the merchant's Terms of Service (version 1.0), until the subscription ends or the card is removed." | 5.1., 5.3. |
| 1–2 bérlői ÁSZF-fel (Vemoa) | a bérlő saját feltételeivel (`ventpay:set-tenant-terms`) a magyar mondat és a magyar mandátumszöveg (`hosted-card-setup-2026-10c`), a bérlő verziójával (`1.0`) | „Elfogadom az Általános Szerződési Feltételeket (1.0 verzió). …” | 3.2., 8.2., 5.3. |
| 3 | a Stripe saját mondata a gomb alatt (nem a mi szövegünk) — csak Stripe-bérlőnél | „By saving your payment information, you allow Venture CO Group Kft. to charge you for future payments in accordance with their terms." | „their terms" = ez a dokumentum |
| 3 (Elavon) | Elavon-bérlőnél a kártyát az Elavon fizetési oldala (EPG hosted payment page, teljes oldalas átirányítás, 3-D Secure 2) kéri be; az 1–2. mondat a ventPay oldalán, az átirányítás **előtt** jelenik meg és rögzül. ELLENŐRIZENDŐ: tesz-e az Elavon oldala saját hozzájárulási mondatot, és ha igen, milyen kereskedőnevet ír ki (a bérlő Elavon-kereskedői fiókjának nevét — a Vemoa-bérlőnél **Venture CO Group Kft.**). | — | — |

1.1-től (2026-11-01) a mondatokban szereplő verziószám a `config/ventpay.php` `terms.version`, illetve
a bérlői ÁSZF verziója szerint **1.1**; a már rögzített mandátumok a saját (1.0-s) szövegükön maradnak.

Ami a háromhoz még kell (tulajdonosi lépések):

1. ✅ Az ÁSZF közzétéve (2026-10-28): https://pay.ventureco.app/aszf (hatályos),
   https://pay.ventureco.app/aszf/1.0 (állandó); a Vemoa-melléklettel együtt:
   https://pay.ventureco.app/aszf/vemoa/1.0.
2. A Stripe Dashboard → Settings → Public details → **Terms of service** mezőbe:
   `https://pay.ventureco.app/aszf` — e nélkül a Stripe elutasítja a kipipálandó elfogadást.
   A Stripe-fiók nyilvános cégneve (Public business name): **Venture CO Group Kft.**
3. A Vemoa-bérlőre: `ops ventpay:set-tenant-terms vemoa --url=https://pay.ventureco.app/aszf/vemoa/1.0 --terms-version=1.0`.
   Más bérlőre (ha kell) a szerveren `VENTPAY_TERMS_URL=https://pay.ventureco.app/aszf/1.0`;
   ettől kezdve az 1. mondat megjelenik, és a Stripe a gombot csak elfogadás után engedi.
   1.1-től (2026-11-01): `ops ventpay:set-tenant-terms vemoa --url=https://pay.ventureco.app/aszf/vemoa/1.1 --terms-version=1.1`,
   illetve `VENTPAY_TERMS_URL=https://pay.ventureco.app/aszf/1.1`.
4. Angol nyelvű változat: a fizetési oldal szövegei angolok (a termék alapnyelve), az ÁSZF magyar
   — a jogász döntse el, kell-e angol ÁSZF a külföldi vevőknek.
