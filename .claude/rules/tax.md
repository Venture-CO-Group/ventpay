---
paths: ["app/Modules/Tax/**", "app/Modules/Billing/**"]
---

# Adószabályok

- Ez mérnöki keret, **nem adótanács**. A szabálykészlet **adatvezérelt** — a szabály
  módosítása konfiguráció, nem kódváltozás.
- Adókulcsot **kódba égetni tilos**. `tax_rates` tábla, érvényességi ablakkal.
  Kulcsváltozás = új sor, soha nem UPDATE.
- A bizonylat a konkrét `tax_rate_id`-t tárolja, nem a százalékot.
- Az adómeghatározás a `draft → open` átmenetkor fut és **rögzül**. Open dokumentumon
  utólag újraszámolni tilos.
- **Határon átnyúló uniós** B2C ügyletnél **két, egymásnak nem ellentmondó bizonyíték** kell
  (tulajdonosi döntés, 2026-09-15, HUMAN-QUEUE #46). Belföldön és az Unión kívül egy jelzés is
  elég, sőt jelzés nélkül is kiáll a bizonylat: a spec 11.2 szabálya arról szól, MELYIK tagállam
  kulcsa alkalmazandó, és ott a válasz a honos kulcs így is, úgy is — illetve nincs EU-ÁFA.
- A **KÖVETKEZETESSÉG** viszont mindenhol köt: ha van jelzés és az MÁS országba mutat, mint amit
  a vevő állít, a dokumentum nem véglegesíthető automatikusan — emberi elbírálás.
  „A legvalószínűbb" soha nem válasz.
  Kivétel (tulajdonosi döntés, 2026-10-15): belföldön és az Unión kívül a **kártya kibocsátó
  országa csak megerősítő** — ahol egyezik, számít, ahol eltér, nem ellentmondás (Revolut/Wise).
  Határon átnyúló uniós B2C-nél ellentmondás marad. A mérvadó a számlázási cím (B4 #107).
- Bizonyíték nélküli döntés alapja `customer_declaration`, nem `evidence`. Egy sor, ami
  bizonyítékra hivatkozik és nincs mögötte, hazugság abban a sorban, amit egy ellenőrzés olvas.
- Bizonyíték között **nyers IP nincs**, csak országkód.
- VIES eredmény bizonyítékként rögzül. Kimaradás esetén a `VIES_CACHE_DAYS`-en belüli utolsó
  sikeres ellenőrzés használható; azon túl **emberi elbírálás** (tulajdonosi döntés, 2026-09-15,
  HUMAN-QUEUE #44). A `ventpay.tax.vies_unavailable_treatment` kapcsolóval `oss`-re állítható,
  de akkor a kimaradás alatt kiállított bizonylatokat utólag helyesbíteni kell — ezért kapnak
  `review_reason = 'verification_unavailable'` jelölést.
- Devizás bizonylaton a HUF ÁFA-érték a **teljesítés napi** MNB árfolyammal.
