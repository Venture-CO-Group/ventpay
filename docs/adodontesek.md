# ventPay — adódöntések (HUMAN-QUEUE #4, #45)

**Dátum:** 2026-09-27 · **Döntéshozó:** ventPay (a tulajdonos 2026-09-24-i megbízásából:
„adótanácsadó: szeretném, ha te döntenél”)

> **Fenntartás.** Ez mérnöki döntés nyilvános jogforrások alapján, **nem szakmai
> adótanácsadói vélemény**. A tulajdonos kifejezetten így kérte. Ha később adótanácsadó
> nézi át, ez a dokumentum a kiindulópont: minden pont egy konfigurációs sorra vagy egy
> adatsorra mutat, tehát a javítás konfiguráció- vagy adatváltozás, nem kódváltozás.

## #45 — a döntési fa és a kulcstábla

| Pont | Döntés | Indok |
|---|---|---|
| (a) a `ventpay.tax.decision_tree` négy szabálya és sorrendje | **Elfogadva, változatlanul.** 1. EU-n kívül: `outside_scope`. 2. Belföld: `domestic`. 3. Uniós üzleti vevő VIES-ben megerősített számmal: `reverse_charge`. 4. Minden más uniós eset: `oss`. | Szolgáltatásnyújtás, üzleti vevőnek: a teljesítés helye a vevő székhelye (Áfa tv. 37. § (1), irányelv 44. cikk). Elektronikusan nyújtott szolgáltatás nem adóalany vevőnek: a teljesítés helye a vevő lakóhelye (Áfa tv. 46. § (2) c), irányelv 58. cikk). A sorrend azért helyes, mert a belföldet a fordított adózás ELŐTT kell elkapni: belföldön érvényes adószám mellett sincs fordított adózás. |
| (a/2) a 10 000 eurós küszöb | **Nem alkalmazzuk: az OSS az első eurótól megy.** | A küszöb alatt a belföldi ÁFA lehetőség, nem kötelezettség; az OSS-t az első eurótól választani szabad. A küszöb figyelése egy olyan számláló volna, amit semmi nem tart karban, és a küszöb átlépésekor visszamenőleg rossz számlákat hagyna. |
| (b) a `ventpay.tax.eu_member_states` lista | **Elfogadva.** A 27 tagállam, GR ISO-kóddal (a VAT-előtag EL, `vat_prefix_countries`). | Az Egyesült Királyság 2021 óta harmadik ország. Az XI (Észak-Írország, áru) szándékosan hiányzik: szolgáltatásra nem vonatkozik. |
| (c) a belföldi B2B nem fordított adózás | **Megerősítve.** | A belföldi fordított adózás (Áfa tv. 142. §) zárt ügyletkörre vonatkozik (építőipar, hulladék, munkaerő-kölcsönzés stb.), SaaS-előfizetésre nem. |
| (d) érvénytelen közösségi adószámú üzleti vevő = fogyasztó | **Megerősítve.** | A 282/2011/EU végrehajtási rendelet 18. cikke: érvényes azonosító hiányában a szolgáltató a vevőt nem adóalanynak tekintheti. Ez a biztonságos irány: így ÁFÁ-t számolunk fel, nem hagyunk el. |
| (e) a betöltendő kulcsok | **A 27 tagállami `standard` kulcs**, `valid_from 2026-01-01`, forrás: Európai Bizottság közzététele, ellenőrizve 2026-09-27. Az utóbbi két év változásai benne vannak: FI 25,5% (2024-09-01), SK 23% (2025-01-01), EE 24% (2025-07-01), RO 21% (2025-08-01). HU 27%. | A betöltő a `ventpay:load-tax-rates` parancs; **élesben a tulajdonos futtatja** (owner kapcsolat, emberi aktus). A `source` oszlop kimondja, hogy ez ventPay-döntés, nem szakmai vélemény. |
| (f) csak `standard` kulcsnem | **Megerősítve, és a magyar kedvezményes kulcsok (18%, 5%) NEM kerülnek be.** | Egyetlen termék sem jelöl kedvezményes kulcsot, és a séma országonként EGY `reduced` helyet ismer, Magyarországnak viszont kettő van. Bármelyiket betölteni találgatás lenne arról, melyik termék melyiket jelenti. Ha lesz ilyen termék, a sémának kell előbb két fajtát tudnia. |

## #4 — adótanácsadói kérdések

| Kérdés | Döntés | Ki csinálja |
|---|---|---|
| OSS-regisztráció | **Kell**, az uniós fogyasztói értékesítés első napja előtt (a (a/2) döntés miatt az első eurótól). | **Tulajdonos**: a NAV-nál, emberi aktus. A 6. tiltás miatt ventPay közvetlenül nem hív NAV-ot. |
| MNB-árfolyam választása | **Az MNB hivatalos devizaárfolyama** (a rendszer már ezt használja, `FX_LIVE`). | **Tulajdonos**: az Áfa tv. 80. § (2) szerinti **előzetes bejelentés** a NAV felé, mielőtt az első devizás számla kimegy. |
| Fordított adózás számlaszövege | **„Fordított adózás — 2006/112/EK irányelv 196. cikk, Áfa tv. 37. § (1)”** | Kész (`ventpay.invoicing.szamlazz.vat_notes.reverse_charge`). **Javítás:** a korábbi alapértelmezés az Áfa tv. 142. §-ra hivatkozott, ami a BELFÖLDI fordított adózás, tehát minden fordított adózású számla rossz jogalapot írt volna. |
| Területi hatályon kívüli számlaszöveg | **„Áfa területi hatályán kívüli”**, marad. | Kész. |
| Számlaszöveg-követelmények (Áfa tv. 169. §) | A kötelező elemeket a Számlázz.hu állítja elő (sorszám, kelt, felek, adószámok). ventPay felelőssége a teljesítési dátum, a kulcs, a nettó/ÁFA/bruttó és a jogalap szövege. Ezek adottak. | A devizás bizonylat forint-ÁFÁ-ja (#3 (d)) külön tétel, és nyitva marad. |

## #73 — a bekötésnél hozott döntések

- **Az adó EGYSZER kerekedik**, a bizonylat nettójára (fél felfelé). A sorok ennek a
  felosztását kapják (largest remainder módszer padló-osztással, `LineTax`). A számlázó egy tételt küld,
  a fej összegeivel.
- **Az adópont a sor saját adópontja**, a bérlő naptári napjaként (Budapest, nem UTC). Ha a
  bizonylat sorai különböző kulcs alá esnek (kulcsváltás a periódus közepén), a bizonylat
  **felülvizsgálatra megy**: egy kulcs mindkettőre hamis állítás lenne az egyikről.
- **Bizonyítékok:** a számlázási cím országa és a megbízás adásának országa (a kérés
  országa, spec 21.4). Határon átnyúló fogyasztónál a spec 11.2 kettőt kér: ha a vevőnek
  nincs megbízása, a bizonylat felülvizsgálatra megy. A kártya kibocsátó országa erősebb
  bizonyíték volna, de ma nincs tárolva (lásd #73).
- **Üzleti vevő:** akinek a billing profilja adóazonosítót nevez meg. A magyar adószám
  (nem közösségi formátum) belföldi üzleti vevő, a külföldi, nem közösségi formátumú
  azonosító felülvizsgálatra megy (`invalid_tax_identity`).
- **Ami nem dönthető el, arra nincs szám.** Cím nélkül, hiányzó kulccsal, ellentmondó
  bizonyítékkal a bizonylat draft marad a `tax_review_reason`-nel, döntés nem rögzül, és a
  véglegesítést a kód ÉS az adatbázis is megtagadja.
