# ventPay

Előfizetés- és számlázási motor a Venture családnak. Nem fizetési szolgáltató és nem
Stripe-klón: orchestrátor, ami gateway-eket és számlázókat rejt egy kontraktus mögé.

- Specifikáció: [`docs/ventpay-specifikacio.md`](docs/ventpay-specifikacio.md)
- Fázisterv: [`docs/ventpay-fejlesztesi-terv.md`](docs/ventpay-fejlesztesi-terv.md)
- Hol tartunk: [`PHASE.md`](PHASE.md) · Emberi kapuk: [`HUMAN-QUEUE.md`](HUMAN-QUEUE.md)
- Fejlesztési szabályok: [`CLAUDE.md`](CLAUDE.md)

## Indítás tiszta gépen

```bash
make init      # composer install → fejlesztői titkok → konténerek → migráció → npm
```

`make init` **nulla hitelesítő adattal** végigfut. Minden éles kapcsoló hamis, minden
adapter null driveren áll, és a teljes tesztkészlet lefut szolgáltatói kulcs nélkül.

Szolgáltatói kulcsot (Stripe, Számlázz.hu, ventSSO) a `ventpay:install` **soha nem generál** —
azok emberi kapuk, lásd `HUMAN-QUEUE.md`.

| Cím | Mi |
|---|---|
| http://localhost:8092 | app Caddy mögött, `/up` a health endpoint |
| localhost:5444 | PostgreSQL 17 |
| localhost:6391 | Redis |
| http://localhost:7712 | Meilisearch |

A porttartomány ventPay-specifikus, hogy a többi Venture app mellett is elinduljon.
Felülírható: `VENTPAY_HTTP_PORT`, `VENTPAY_DB_PORT`, `VENTPAY_REDIS_PORT`, `VENTPAY_MEILI_PORT`.

## Napi parancsok

```bash
make check     # pint + larastan 6 + titok-szkenner + pest  (a commit-kapu ezt futtatja)
make test      # csak a tesztek
make up        # konténerek fel, healthre várva
make down      # konténerek le
make secrets   # titok- és kártyaadat-szkenner
make human     # a nyitott emberi kapuk
make install   # fejlesztői titkok generálása/pótlása a .env-be
```

## Felépítés

Laravel 12 modularizált monolit. Tizenhét modul a `app/Modules/<Név>` alatt, mindegyikben
`Domain / Application / Infrastructure / Http` réteg és egy `<Név>ServiceProvider`.

```
Http → Application → Domain ← Infrastructure
```

Modulhatárt csak `Domain/Contracts` interfész, domain event vagy read-model Query keresztez.
A `tests/Contract/` szerződéses tesztek ezt, a float-tilalmat, a „nincs `users` tábla" és a
„nincs fiskális sorszám-generálás" szabályt bukásra viszik.

Új modult létrehozni specifikációs döntés, nem implementációs részlet.

## Amit ez az app nem épít újra

| Képesség | Gazda |
|---|---|
| identitás, login, MFA, token | ventSSO |
| e-mail | ventMail |
| fájl, titkosítás | ventVault |
| consent | ventCookie |
| design tokenek, UI komponensek | `@venture/design`, `@venture/ui` |

Ha a gazda még nem él: `log + TODO ventX`. Ideiglenes saját megoldás nincs.

## Tesztelés

```bash
./vendor/bin/pest --parallel
./vendor/bin/pest --coverage --min=85    # pcov kell hozzá; a konténerben megvan
```

Teszt előbb, mindig. Pénzt számoló kódra property-based teszt, ledger-leképzésre
aranyminta-fixture. Külső hálózati hívás tesztből tilos — `Http::preventStrayRequests`
globálisan be van kapcsolva.
