# Venture platform — mindig érvényes szabályok

## Egy képesség — egy gazda

| Képesség | Gazda | Amit ez az app NEM építhet |
|---|---|---|
| Identitás, login, MFA, token | ventSSO | jelszókezelés, login form, saját token-kibocsátás |
| E-mail, hírlevél | ventMail | saját Mailer, SMTP config, sablonok |
| Fájltárolás, titkosítás | ventVault | saját S3 kliens, feltöltő pipeline |
| Fizetés, számlázás, előfizetés | ventPay | saját gateway integráció, számlagenerálás |
| Cookie / GDPR consent | ventCookie | saját consent banner vagy tároló |
| E-aláírás | ventSign | saját aláírási folyamat, PAdES |
| Ticketing | ventSupport | saját ticket modell |
| Malware scan, SIEM, backup verify | ventSec | saját ClamAV bekötés |
| Link / QR + mérés | ventURL | saját rövidítő |
| Design tokenek, UI komponensek | @venture-co-group/design, @venture-co-group/ui | beégetett szín, spacing, font |
| Kripto primitívek | @venture/crypto-core, @venture/kms | saját kripto |

Ha a gazda még nem él: **log + `TODO ventX`**. Soha nem "ideiglenes saját megoldás".

ventHub kezdeményez, ventSSO materializál — a Hub identitást közvetlenül nem ír.

## Stack (zárt)

Laravel 12 (PHP 8.3+), moduláris monolit `app/Modules/<Name>` · Vue 3 + TS + Inertia · PostgreSQL 17
(+TimescaleDB csak valódi idősorra) · Redis + Horizon · Reverb · Meilisearch · Caddy · Docker Compose ·
Wasabi EU · Vultr EU.

## Modulhatár

Modulhatárt csak a másik modul **`Domain`** rétege keresztezi — szerződés, value object,
domain event, kivétel vagy Query. `Application`, `Infrastructure` és `Http` soha.
(Tulajdonosi döntés, 2026-09-18.)

## Blokkoló szabályok

- Titok soha a repóban. `env()` csak `config/*.php`-ban.
- Minden domain-írás auditba; ahol a spec kéri, hash-láncolva.
- Multi-tenant táblán minden lekérdezés scope-olt.
- `/v1` API: bővíteni szabad, változtatni nem.
- Erőforrást létrehozó `POST` fogad `Idempotency-Key`-t.
- `dev.*`: noindex + Basic Auth, valós adat soha.
- Teszt előbb. Piros teszt → kis lépés → zöld.
- Review-t más kontextus végzi, mint aki írta.
- Kripto / pénz / auth / PII → `venture-security` második reviewer; kriptónál KAT vektorok.
- PR igen. Auto-merge engedélyezve (tulajdonosi döntés, 2026-09-10): zöld CI mellett
  squash-merge. Közvetlen push az alapágra tilos.

## Nyelv

Kód, azonosítók, commit üzenetek: angol. Specifikáció, riportok, kommunikáció a tulajdonossal: magyar.
Termék UI: i18n, alapnyelv angol, lokalizáció HU/DE/FR/IT/ES/RU.
