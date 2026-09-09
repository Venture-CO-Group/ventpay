---
paths: ["app/**/*.php", "database/**/*.php", "routes/**/*.php", "tests/**/*.php"]
---

# Backend — Laravel modul konvenciók

- Moduláris monolit: `app/Modules/<Name>/{Http,Models,Services,Actions,Events,Jobs,Database,Providers,Policies,routes,Tests}`.
- Modul nem nyúl más modul modelljébe — Service vagy Event a határ.
- Validáció Form Requestben, sose a kontrollerben.
- Az API kimenet alakját `Http/Resources` adja: ez a `/v1` kontraktus. Mezőt elvenni vagy átnevezni breaking change.
- `env()` csak `config/*.php`-ban.
- N+1 tilos: eager load, és ahol számít, query-count assert.
- Lassú munka queue-ba (Horizon), realtime Reverb.
- Migráció: expand → backfill jobban → constraint; destruktív lépés csak külön, jóváhagyással.
- Pénz `numeric`/minor unit egész, soha float. Idő `timestamptz`, UTC.
- Függőséget hozzáadni vagy verziót emelni csak a tulajdonos jóváhagyásával.
