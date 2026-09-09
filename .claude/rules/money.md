---
paths: ["app/Modules/**", "database/migrations/**", "resources/js/**"]
---

# Pénzkezelési szabályok

- Pénz kizárólag `Money` value objecttel: `amount_minor` (int) + `currency`. **Float sehol.**
- Migrációban pénzoszlop `BIGINT` + külön `CHAR(3)` currency. `DECIMAL`, `FLOAT`, `REAL` tilos.
- JSON-ban `{ "amount_minor": 12700, "currency": "EUR" }`. Soha nem `"127.00"`.
- HUF kitevője **0**. Aki forintot fillérben tárol, kétszer téved.
- Allokáció largest remainder módszerrel; a részek összege bitre egyenlő az egésszel.
- Egy összeg életében **egy** kerekítés van. Köztes kerekítés tilos.
- Devizakonverzió kizárólag az `Fx` modulból, és mindig eltárolja a felhasznált `fx_rate_id`-t.
- Pénzt számoló kódra **property-based teszt kötelező**.
- A frontend pénzt nem számol. Minden összeg a backendtől jön, formázva is.
