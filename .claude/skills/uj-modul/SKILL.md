---
name: uj-modul
description: Scaffolds a new Laravel module in a Venture app following the modular monolith conventions. Use when starting a new bounded capability inside an app.
---

# Új modul

A Venture backend **moduláris monolit**: `app/Modules/<Name>`. Egy modul egy körülhatárolt képesség, saját teszttel és publikus felülettel.

## Előfeltétel

`venture-architect` ADR-je megvan, és a modulhatár jóváhagyott. Modul nem születik ADR nélkül.

## Szerkezet

```
app/Modules/<Name>/
├── Http/
│   ├── Controllers/
│   ├── Requests/          # minden validáció ide, kontrollerbe soha
│   ├── Resources/         # API kimenet alakja — a /v1 kontraktus
│   └── Middleware/
├── Models/
├── Services/              # üzleti logika
├── Actions/               # egy-egy művelet, egy publikus metódussal
├── Events/  Listeners/  Jobs/
├── Database/
│   ├── Migrations/
│   └── Factories/
├── Providers/<Name>ServiceProvider.php
├── Policies/
├── routes/{api.php,web.php}
└── Tests/{Feature,Unit}/
```

## Lépések

1. **Publikus felület először.** Írd le, mit hívhat más modul: melyik Service, melyik Action, melyik Event. Minden más belső.
2. Service provider regisztrálása, route-ok betöltése, migrációk útvonala.
3. Migráció `venture-db`-vel — tenant kulcs, index, audit.
4. **Piros tesztek** `venture-test`-tel, mielőtt bármi implementáció születne.
5. Implementáció `venture-backend`-del.
6. `/pr-kapu`.

## Szabályok

- **Modul nem nyúl más modul modelljébe.** Service vagy Event a határ. Ha közvetlen model-hozzáférés kell, a határ rossz — vissza az architecthez.
- Route prefix `/v1/<modul>`. A `Resources` osztály a kontraktus: mezőt elvenni vagy átnevezni benne breaking change.
- Minden modul saját `Tests/` könyvtárral indul. Üres teszt-könyvtárral nem indul modul.
- A modul nem implementálja újra egyik horizontális Venture szolgáltatást sem. Ha e-mail, fizetés, fájl vagy consent kell: API-hívás vagy `TODO ventX`.
- Config kulcs `config/<modul>.php`-ban, `env()` csak ott.
