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
| (a/2) a 10 000 eurós küszöb | **Nem alkalmazzuk: a vevő tagállama az első eurótól (az irányelv 59c. cikke szerinti OPCIÓ).** | A küszöb alatt a teljesítés helye alapesetben Magyarország; a vevő tagállamát választani **opció**, amit be kell jelenteni, és **két naptári évre köt**. Bejelentés nélkül a küszöb alatt 27% volt esedékes, és a pl. 19%-os német számla hamis. A küszöb átlépése a túllépő ügylettől ELŐRE hat, nem visszamenőleg — a döntés oka nem ez, hanem hogy egy küszöbszámlálót semmi nem tart karban, és egy hibás számláló rossz országot írna a számlákra. **Feltétele: az opció bejelentése (#4, tulajdonosi lépés), az első uniós fogyasztói számla ELŐTT.** |
| (b) a `ventpay.tax.eu_member_states` lista | **Elfogadva.** A 27 tagállam, GR ISO-kóddal (a VAT-előtag EL, `vat_prefix_countries`). | Az Egyesült Királyság 2021 óta harmadik ország. Az XI (Észak-Írország, áru) szándékosan hiányzik: szolgáltatásra nem vonatkozik. |
| (c) a belföldi B2B nem fordított adózás | **Megerősítve.** | A belföldi fordított adózás (Áfa tv. 142. §) zárt ügyletkörre vonatkozik (építőipar, hulladék, munkaerő-kölcsönzés stb.), SaaS-előfizetésre nem. |
| (d) érvénytelen közösségi adószámú üzleti vevő = fogyasztó | **Megerősítve.** | A 282/2011/EU végrehajtási rendelet 18. cikke: érvényes azonosító hiányában a szolgáltató a vevőt nem adóalanynak tekintheti. Ez a biztonságos irány: így ÁFÁ-t számolunk fel, nem hagyunk el. |
| (e) a betöltendő kulcsok | **A 27 tagállami `standard` kulcs**, `valid_from 2026-01-01`, forrás: Európai Bizottság közzététele, ellenőrizve 2026-09-27. Az utóbbi két év változásai benne vannak: FI 25,5% (2024-09-01), SK 23% (2025-01-01), EE 24% (2025-07-01), RO 21% (2025-08-01). HU 27%. | A betöltő a `ventpay:load-tax-rates` parancs; **élesben a tulajdonos futtatja** (owner kapcsolat, emberi aktus). A `source` oszlop kimondja, hogy ez ventPay-döntés, nem szakmai vélemény. |
| (f) csak `standard` kulcsnem | **Megerősítve, és a magyar kedvezményes kulcsok (18%, 5%) NEM kerülnek be.** | Egyetlen termék sem jelöl kedvezményes kulcsot, és a séma országonként EGY `reduced` helyet ismer, Magyarországnak viszont kettő van. Bármelyiket betölteni találgatás lenne arról, melyik termék melyiket jelenti. Ha lesz ilyen termék, a sémának kell előbb két fajtát tudnia. |

## #4 — adótanácsadói kérdések

| Kérdés | Döntés | Ki csinálja |
|---|---|---|
| OSS-regisztráció **és az 59c. cikk szerinti opció bejelentése** | **Kell mindkettő**, az uniós fogyasztói értékesítés első napja előtt. Az opció két naptári évre köt. | **Tulajdonos**: a NAV-nál, emberi aktus. A 6. tiltás miatt ventPay közvetlenül nem hív NAV-ot. |
| MNB-árfolyam választása | **Az MNB hivatalos devizaárfolyama** (a rendszer már ezt használja, `FX_LIVE`). | **Tulajdonos**: az Áfa tv. 80. §-a szerinti választás — **hogy az MNB-árfolyamhoz kell-e előzetes bejelentés (vagy csak a hitelintézeti/EKB-árfolyamhoz), azt a tulajdonos ellenőrizze** a hatályos szövegen, mielőtt az első devizás számla kimegy. A második reviewer ezt másképp emlékezte, és egyikünk sem tudta hitelesen ellenőrizni. |
| Fordított adózás számlaszövege | **„Fordított adózás — 2006/112/EK irányelv 196. cikk, Áfa tv. 37. § (1)”** | Kész (`ventpay.invoicing.szamlazz.vat_notes.reverse_charge`). **Javítás:** a korábbi alapértelmezés az Áfa tv. 142. §-ra hivatkozott, ami a BELFÖLDI fordított adózás, tehát minden fordított adózású számla rossz jogalapot írt volna. |
| Területi hatályon kívüli számlaszöveg | **„Áfa területi hatályán kívüli”**, marad. | Kész. |
| Számlaszöveg-követelmények (Áfa tv. 169. §) | A kötelező elemeket a Számlázz.hu állítja elő (sorszám, kelt, felek, adószámok). ventPay felelőssége a teljesítési dátum, a kulcs, a nettó/ÁFA/bruttó és a jogalap szövege. Ezek adottak. | A devizás bizonylat forint-ÁFÁ-ja (#3 (d)) külön tétel, és nyitva marad. |

## #73 — a bekötésnél hozott döntések

- **Az adó EGYSZER kerekedik**, a bizonylat nettójára (fél felfelé). A sorok ennek a
  felosztását kapják (largest remainder módszer padló-osztással, `LineTax`). A számlázó egy tételt küld,
  a fej összegeivel.
- **A teljesítés napja EGY nap, és ugyanaz a kulcsnál és a számlán** (`SupplyDate`): a
  kiszolgált időszak utolsó napja a bérlő naptárában (folyamatos, időszakos elszámolás,
  Áfa tv. 58. §, irányelv 64. cikk). A kulcsot erre a napra kérdezzük, és a számlázó ezt írja
  ki `teljesitesDatum`-nak. **Javítás a második review nyomán:** az első változat a sor saját
  adópontjára (az alapdíjnál az időszak ELSŐ napjára) kérdezte a kulcsot, miközben a számla
  az időszak végét írta ki — kulcsváltáson átnyúló időszaknál rossz kulcs került volna a
  számlára. A sorok saját adópontjai ellenőrzésként maradnak: ha bármelyik más kulcs alá
  esik, mint a teljesítés napja, a bizonylat **felülvizsgálatra megy**.
  *Az 58. § pontos olvasatát (esedékesség vagy időszak vége, a 60 napos korlát) szakmai
  szem nem nézte meg.*
- **Bizonyítékok:** a számlázási cím országa és a megbízás adásának országa (a kérés
  országa, spec 21.4). Határon átnyúló fogyasztónál a spec 11.2 kettőt kér: ha a vevőnek
  nincs megbízása, a bizonylat felülvizsgálatra megy. A kártya kibocsátó országa erősebb
  bizonyíték volna, de ma nincs tárolva (lásd #73).
- **Üzleti vevő:** akinek a billing profilja adóazonosítót nevez meg. Nem közösségi
  formátumú azonosító: belföldi címmel és belföldi azonosítóval belföldi üzleti vevő; az
  Unión kívül kiáll (`outside_scope` úgyis); **másik tagállamban, vagy ha az azonosító
  országa eltér a címétől, felülvizsgálat** (`invalid_tax_identity`) — különben egy magyar
  adószámú, osztrák címes cég fogyasztóként, OSS-szel, 20%-kal ment volna ki.
- **Ami nem dönthető el, arra nincs szám.** Cím nélkül, hiányzó kulccsal, ellentmondó
  bizonyítékkal a bizonylat draft marad a `tax_review_reason`-nel, döntés nem rögzül, és a
  véglegesítést a kód ÉS az adatbázis is megtagadja.

## Nyitott kockázatok, amiket a második review talált (2026-09-27)

- **S1 — egy nem uniós cím önmagában 0%-ot ad** (a #46 tulajdonosi döntése, ez a PR tette
  élővé). A 282/2011/EU vhr. 24b–24f cikke a vevő helyét bizonyítékkal kéri, a „harmadik
  ország” állításnál is. **Ajánlásom:** az Unión kívüli fogyasztónál is legyen legalább egy,
  a vevőtől független bizonyíték (a megbízás országa vagy a kártya kibocsátó országa), és
  anélkül a bizonylat menjen felülvizsgálatra. Ez a #46 megfordítása, ezért **a tulajdonosé**
  (HUMAN-QUEUE #46, újranyitva). **LEZÁRVA (tulajdonosi döntés 2026-10-01, megépült
  2026-10-02):** az Unión kívüli fogyasztónál a 0%-hoz legalább egy, a vevőtől független
  bizonyíték kell (ma a megbízás országa; a kártya kibocsátó országa még nincs tárolva); a
  számlázási cím nem számít függetlennek, mert az maga a vevő állítása. Független bizonyíték
  nélkül a bizonylat felülvizsgálatra megy (`insufficient_evidence`), ellentmondásnál ugyanúgy
  (`contradicting_evidence`). Független csak a megbízás országa és a kártya kibocsátó országa
  (engedélyező lista). Ellenőrzött azonosítójú üzleti vevőt a döntés nem érint; a NEM ellenőrzött
  azonosítójú Unión kívüli „üzleti” vevő ugyanezen a kapun megy át (értelmezés, HUMAN-QUEUE #46).
  A VPN-kockázat és a kártyaország bekötése: HUMAN-QUEUE #107. Üzemeltetési ár: amíg nincs
  megbízás, minden Unión kívüli fogyasztói bizonylat emberi döntésre vár.
  (`RuleTaxEngine::evidenceProblem()`; a döntés tulajdonosi, nem szakmai adótanácsadás.)
- **S3 — fordított adózás név/cím egyeztetés nélkül.** A vhr. 18. cikk (1) a) a szám
  érvényessége MELLETT a név és cím megerősítését is kéri; ma egy fogyasztó bármely érvényes
  német adószámmal 0%-ot kaphat. **Ajánlásom:** a VIES-válasz nevét összevetni a számlázási
  névvel, eltérésnél felülvizsgálat (HUMAN-QUEUE #75).
