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
- B2C esetén **két, egymásnak nem ellentmondó bizonyíték** kell. Ellentmondás esetén a
  dokumentum nem véglegesíthető automatikusan — emberi elbírálás. „A legvalószínűbb" nem válasz.
- Bizonyíték között **nyers IP nincs**, csak országkód.
- VIES eredmény bizonyítékként rögzül. Kimaradás esetén a `VIES_CACHE_DAYS`-en belüli utolsó
  sikeres ellenőrzés használható; azon túl B2C-ként vagy emberi elbírálásra.
- Devizás bizonylaton a HUF ÁFA-érték a **teljesítés napi** MNB árfolyammal.
