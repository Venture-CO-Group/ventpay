# ventPay

Előfizetés- és számlázási motor a Venture családnak. Nem fizetési szolgáltató és nem
Stripe-klón: orchestrátor, ami gateway-eket és számlázókat rejt egy kontraktus mögé.

- Specifikáció: [`docs/ventpay-specifikacio.md`](docs/ventpay-specifikacio.md)
- Fázisterv: [`docs/ventpay-fejlesztesi-terv.md`](docs/ventpay-fejlesztesi-terv.md)
- Hol tartunk: [`PHASE.md`](PHASE.md) · Emberi kapuk: [`HUMAN-QUEUE.md`](HUMAN-QUEUE.md)
- Fejlesztési szabályok: [`CLAUDE.md`](CLAUDE.md)

## Indítás tiszta gépen

```bash
make init      # composer install → titkok → konténerek → DB role → migráció → npm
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
| http://localhost:7712 | Meilisearch (a generált kulcs kell hozzá) |
| ws://localhost:8093 | Reverb |

Minden port a loopbackre kötött. A tartomány ventPay-specifikus, hogy a többi Venture app
mellett is elinduljon; felülírható: `VENTPAY_HTTP_PORT`, `VENTPAY_DB_PORT`, `VENTPAY_REDIS_PORT`,
`VENTPAY_MEILI_PORT`, `VENTPAY_REVERB_PORT`.

A `DB_PASSWORD` a `.env`-ben él, a `ventpay:install` generálja, és a Postgres **csak a kötet
inicializálásakor** veszi át. Ha a `.env` újragenerálódik, a régi kötet jelszava nem fog egyezni:

```bash
make reset     # konténerek + kötetek törlése, majd init — a dev adat elveszik
```

A `dev.ventpay.app` hoston a Caddy noindexet **és** Basic Authot kényszerít
(`docker/caddy/Caddyfile.dev`); a hitelesítő adat env-ből jön (`DEV_BASIC_AUTH_USER`,
`DEV_BASIC_AUTH_HASH`), a repóban soha.

## Napi parancsok

```bash
make check     # pint + larastan 6 + titok-szkenner + pest  (a commit-kapu ezt futtatja)
make reset     # konténerek + kötetek újra a nulláról
make test      # csak a tesztek
make up        # konténerek fel, healthre várva
make down      # konténerek le
make secrets   # titok- és kártyaadat-szkenner
make human     # a nyitott emberi kapuk
make install   # fejlesztői titkok generálása/pótlása a .env-be
```

Ütemezett munkák (a scheduler indítja, kézzel is futtathatók):

```bash
php artisan ventpay:prune-kernel              # lejárt idempotencia-kulcs + kiszállított outbox
php artisan ventpay:refresh-ledger-balances   # a riportok egyenleg-snapshotja (15 percenként)
php artisan ventpay:human-queue               # a Null driverek szakasza a HUMAN-QUEUE.md-ben
```

A `prune-kernel` **owner kapcsolaton** fut: `DELETE` kell olyan táblákon, amiken az alkalmazás
role-jának szándékosan nincs. A `refresh-ledger-balances` az **alkalmazás kapcsolatán** hívja a
tulajdonos birtokolta `refresh_ledger_balances_snapshot()` SECURITY DEFINER függvényt (HUMAN-QUEUE
#11): a frissítés így tulajdonosként fut, a scheduler mégsem kapja meg a tulajdonos jelszavát. A
függvény leáll, ha a tulajdonos nem lát minden tenantot — különben csendben kiürítené a nézetet. A
blokkoló frissítés (`--blocking`) csak a tulajdonosé: `--connection=pgsql_owner`.

## Tenancy és identitás

Az izoláció **PostgreSQL Row Level Security**, adatbázis szinten. Két DB role van:

| Role | Mit tehet |
|---|---|
| `ventpay` (owner) | séma: migráció, tábla, policy. Az alkalmazás soha nem ezzel kapcsolódik. |
| `ventpay_app` | olvas és ír. **Nincs BYPASSRLS, nem superuser** — a Postgres a superusert minden policy alól kivonja, tehát azzal az izoláció csak dekoráció lenne. |

A role-t a `php artisan ventpay:provision-db` hozza létre (idempotens), a policyt a migráció.
Migrálni az owner kapcsolattal kell: `php artisan migrate --database=pgsql_owner` — az
alkalmazás role-ja szándékosan nem tud táblát létrehozni. Az **owner hitelesítő adata nincs
benne a futó konténerekben**: a Postgres a superusert minden policy alól kivonja, tehát egy
runtime `DB::connection('pgsql_owner')` az egész izolációt megkerülné.

Két dolog, ami könnyen megfog egy fejlesztőt:

- **A `tenants` táblán az app role nem `update`-elhet és nem `delete`-elhet.** A referenciális
  integritást a Postgres az RLS megkerülésével futtatja, tehát egy tenant törlése olyan sorokat
  kaszkádolna, amiket a role el sem tud olvasni. Tenantot törölni owner kapcsolattal, tudatosan.
- **A `FORCE ROW LEVEL SECURITY` a migrációkra is érvényes.** Egy `update workspace_members set …`
  backfill ownerként **nulla sort** érint, csendben. Backfill csak tenantonként (`runFor`), vagy
  `alter table … no force` + visszakapcsolás mellett — utóbbi külön review.
- **A materializált nézetre nem érvényes az RLS.** A PostgreSQL a matview olvasásakor nem
  alkalmaz policyt, ezért `ledger_balances_snapshot` **owner-only**, és az alkalmazás a
  `ledger_balances` nézeten olvas, ami ugyanarra a session-változóra szűr. Új matview csak így —
  szerződéses teszt fogja meg (ADR 0002).
- **Connection pooler:** a tenant a DB *session* változójában él. Pgbouncer `transaction`
  pool_mode-ban a szerverkapcsolat tranzakciók között más klienshez kerül, és a változó vele
  utazik — ez cross-tenant olvasás. `pool_mode = session` kötelező, vagy kérésenkénti
  tranzakció `is_local = true`-val.
A tenantot a `tenant.scope` middleware köti be, és a `set_config` révén a DB is tudja —
így a nyers SQL is ugyanazon a határon áll meg, mint az Eloquent.

Identitás: **ventSSO**. A `sso_sub` az egyetlen identitás-hivatkozás, jelszó és token
nincs a sémában. Amíg a ventSSO nincs bekötve, a token-ellenőrzés fejlesztői seam
(`Dev*TokenVerifier`), ami **megtagadja a futást**, ha issuer van beállítva vagy éles a
környezet — `TODO ventSSO`.

## Külső szolgáltatók — Null driverek

Mind az öt külső képesség mögött Null implementáció áll, és a rendszer **nulla
hitelesítő adattal** felépül, elindul és lefuttatja a teljes tesztkészletet.

| Képesség | Kontraktus | Null | Kapcsoló | Éles adapter |
|---|---|---|---|---|
| Fizetés | `Payments\Domain\Contracts\PaymentGateway` | `NullGateway` | `PAYMENTS_LIVE` | Stripe, M2 |
| Számlázás | `Invoicing\Domain\Contracts\Invoicer` | `NullInvoicer` | `INVOICING_LIVE` | Számlázz.hu, M3 |
| Árfolyam | `Fx\Domain\Contracts\FxProvider` | `NullFxProvider` | `FX_LIVE` | MNB, M3 |
| E-mail | `Platform\Domain\Contracts\Mailer` | `NullMailer` | `VENTMAIL_ENABLED` | ventMail |
| Fájl | `Platform\Domain\Contracts\FileStore` | `NullFileStore` | `VENTVAULT_ENABLED` | ventVault |

Amit érdemes tudni róluk:

- **A feloldás gyárakon megy** (`GatewayFactory`, `InvoicerFactory`, `FxProviderFactory`).
  Nem-null drivert kapcsoló nélkül kérni `LiveDriverDisabled`. A kapcsolót kódból billenteni
  tilos, és szerződéses teszt fogja meg.
- **A Null driver unalmas, nem „majdnem éles".** Determinisztikus, az azonosítók az
  idempotencia-kulcsból származnak, hálózatra nem megy. A `NullGateway` webhookot **soha nem
  hitelesít** — aláírás-séma híján a „rendben" válasz azt tanítaná a rendszernek, hogy
  aláíratlan payloadban megbízhat.
- **A `NULL-INV-0001` nem fiskális sorszám**, és a válasz `isFiscal: false` mezője ki is mondja.
  Fiskális sorszámot a szolgáltató ad, a ventPay soha.
- **A HUMAN-QUEUE Null-driver szakaszát generátor írja** (`ventpay:human-queue`), a CI pedig
  `--check`-kel őrzi, hogy naprakész maradjon. Sérült markerre a parancs leáll és nem ír:
  egy árva marker különben a kézzel írt kapukat nyelné le.
- **A `NullFileStore` nem ír felül némán.** Egy számla PDF-je nyolc évig őrzendő; a
  felülírás külön `overwrite: true`. A `ventvault-pending/` a **lokális** diskre megy, ami
  konténeres deployon efemer — amíg a ventVault nincs bekötve, perzisztens kötet kell alá.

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

A `SESSION_DRIVER=database` nem támogatott: nyers IP-t tárolna (CLAUDE.md 4.12), és nincs
`sessions` tábla. Redist használj.

Teszt előbb, mindig. Pénzt számoló kódra property-based teszt, ledger-leképzésre
aranyminta-fixture. Külső hálózati hívás tesztből tilos — `Http::preventStrayRequests`
globálisan be van kapcsolva.
