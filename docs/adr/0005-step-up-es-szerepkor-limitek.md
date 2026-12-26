# ADR 0005 — 2FA step-up és szerepkör-limitek

**Állapot:** Elfogadva (2026-10-14) · **Megvalósítva (`v1.20.0`, 2026-10-28, tulajdonosi döntés D8, HUMAN-QUEUE #125)** — a ventSSO v1.6.1 óta adja a step-upot.

> **A megvalósítás eltérései az alábbi szövegtől (2026-10-28):** (1) az `amr`-ből csak az `mfa` számít (a ventSSO saját
> útmutatása: `otp` önmagában nem elég, e-mailes kód soha nem faktor); (2) az `acr` a `urn:venture:acr:mfa` vagy a `phr`
> (passkey) lehet; (3) a ventSSO a MEGLÉVŐ `/auth/callback`-re tér vissza (a step-up `state`-je alapján a
> `SignInController` továbbadja a `/admin/step-up/complete`-nek), így nem kell új redirect URI; (4) az admin felület a
> megerősítést új ablakban nyitja, és utána ugyanazzal a kulccsal küldi újra a kérést; (5) a
> `ventpay.identity.step_up.enabled` (`VENTPAY_STEP_UP_ENABLED`, alap `true`) csak bezárni tud; (6) a challenge a
> `step_up_challenges` táblában él (bérlő + világ RLS), a kulcsot SHA-256 lenyomatként tárolja, 90 nap után a
> `ventpay:prune-kernel` törli; (7) a kötésbe az erőforrás (típus és azonosító) is bekerül a törzs-hashsel együtt;
> (8) kérésenként legfeljebb egy élő (pending/satisfied) challenge (részleges egyedi index), a lejárt `expired` lesz;
> (9) a challenge megnyitása előtti belépés (`auth_time` < `created_at` − 60 s) nem teljesíti.

**Kapcsolódó:** `docs/plans/ui-v2.md` D2, D6, D10, U9; prompt §2.3, §2.4; spec 14.4; HUMAN-QUEUE #125, #128; ADR 0004
**Érinti:** Identity, Platform, Admin, Payments, Billing, Ledger, Fx

## Kontextus

Az admin felületről indított visszatérítés, jóváírás és kézi ledger-kiigazítás valódi pénzt
mozgat. A spec R4 pontja eredetileg második jóváhagyót kért, a módosított változat friss MFA-t.
A 2FA **a ventSSO-é**: saját TOTP vagy saját 2FA-tábla a 8. tiltásba ütközne. A `VentSsoOidc`
ma ellenőrzi az aláírást, az `iss`, `aud`, `azp`, `exp` claimet és a nonce-t, de az `amr`-t és
az `auth_time`-ot nem olvassa. A ventSSO a step-up kérést még nem támogatja (HUMAN-QUEUE #125,
„később").

A tulajdonos döntése (D6, HUMAN-QUEUE #128): a küszöb és a tranzakciós limit **100 000 Ft
ellenérték (MNB)**, mindenkinek, kivéve az `owner`-t. Az `owner`-re összeghatár nincs, de a
küszöb felett a step-up nála is kötelező. A napi limit értéke nyitott.

## Döntés

**Hatály.** Emberi admin-műveletek: visszatérítés, jóváírás, kézi ledger-tétel jóváhagyása. A
`/v1` gépi hívásait a scope-ok szabályozzák, nem ez az ADR (lásd a nyitott kérdéseket).

**Összegfüggetlen műveletek.** Ezek összegtől függetlenül mindig step-upot kérnek, ugyanazzal a
kötéssel (művelet, törzs-hash, `Idempotency-Key`, mód) és ugyanúgy fail-closed (`step_up_unavailable`,
amíg a ventSSO step-up nem él):
- szerepkör- és tagság-írás (M7.9).

*(Módosítva 2026-12-26, ADR 0014 12.: a connector-titok cseréje **nem** step-up művelet — tulajdonosi döntés; a védelme `owner` szerep, bemeneti őrök és audit.)*

Ezek a packetek a step-up infrastruktúrára épülnek, nem építenek külön megoldást.

**Kiértékelési sorrend** (`Admin\Application\AuthorizeSensitiveOperation`):
1. **Jogosultság:** a `RoleRank` szerint egyáltalán indíthatja-e — változatlan.
2. **Referenciaösszeg:** HUF esetén maga az összeg; más devizánál az `Fx` modul MNB-konverziója
   a szokásos egy kerekítéssel, a felhasznált `fx_rate_id` rögzítésével. Ha nincs friss
   árfolyam: fail-closed, `fx_rate_unavailable`.
3. **Limit** (nem `owner` esetén): tranzakció > limit → 403 `limit_exceeded`; a napi összeg és
   az új tétel együtt > napi limit → 403 `daily_limit_exceeded`. Step-up ilyenkor nem ajánlható
   fel. **A 2FA soha nem írja felül a limitet.**
4. **Step-up:** referenciaösszeg > 100 000 Ft (szigorúan nagyobb) → teljesített challenge kell;
   ha nincs, 403 `step_up_required`.
5. **Végrehajtás:** egy tranzakcióban a művelet, a challenge elhasználása és a napi számláló
   növelése.

*Következmény:* mivel a küszöb egyenlő a limittel, nem-`owner` soha nem jut el a step-upig.
Ma a step-up gyakorlatilag csak az `owner`-é. Ha egy szerepkör limitje később a küszöb fölé
emelkedik, a sávban automatikusan érvényes lesz.

**A step-up folyamat:**
- 403, RFC 7807 hiba: `type: https://ventpay.app/problems/step_up_required`, kiterjesztésként
  `challenge_id`, `step_up_url`, `expires_at`.
- **Ez a válasz nem kerül az idempotencia-tárba.** Az ellenőrzés még a művelet indulása előtt
  fut, a kulcs elhasználatlan marad, így a UI a step-up után **ugyanazzal az
  `Idempotency-Key`-jel** megismétli a kérést, és a művelet pontosan egyszer fut le.
  Szerződéses teszt őrzi.
- Az `/admin/step-up/{challenge}` OIDC-kérést indít `max_age=0`-val (illetve
  `prompt=login`-nal) és `acr_values=<ventpay.identity.step_up.acr>`-rel, friss nonce-szal és
  PKCE-vel; a `state` a challenge-hez köt.
- A visszatérő ID tokent ugyanúgy ellenőrizzük, mint a belépésnél, és ezen felül:
  - `sub` = a session alanya;
  - `auth_time` létezik, és legfeljebb 300 másodperce volt;
  - `amr` tartalmaz legalább egy MFA-értéket a `ventpay.identity.step_up.mfa_amr` listából
    (alap: `mfa`, `otp`, `hwk`, RFC 8176);
  - ha be van állítva, az `acr` egyezik.
- **A challenge műveleti kötésű:** tenant, mód, `sso_sub`, művelet, `Idempotency-Key` és a
  kéréstörzs SHA-256 lenyomata. **A törzs kanonikus alakja:** JSON, az objektumkulcsok
  lexikografikusan rendezve minden szinten, UTF-8, jelentés nélküli whitespace nélkül; a
  tömbök sorrendje megmarad. Bármelyik kötési mező eltérése (művelet, törzs-hash,
  `Idempotency-Key`, mód) → elutasítás. Egyszer használható, és az `auth_time + 5 perc`-kel lejár. Egy
  step-up tehát egyetlen konkrét kérést enged át.

**Fail-closed.** Amíg a `ventpay.identity.step_up.enabled` hamis, a küszöb feletti művelet 403
`step_up_unavailable`, és a UI a HUMAN-QUEUE #125-re hivatkozik. Bekapcsolt állapotban is
fail-closed: ha a tokenből hiányzik az `amr` vagy az `auth_time`, az elutasítás. Ez
képességjelző, nem éles kapcsoló, de beállítani csak ember állíthatja, env-ből.

**Négy szem (spec 14.4) változatlan.** A kézi ledger-tételhez kell `created_by ≠ approved_by`
és legalább `finance` szint (a „`billing_admin`+" a D2 szerint). A step-up soha nem váltja ki
a második embert; a küszöb felett a jóváhagyónak step-up is kell. A visszatérítésnél és a
jóváírásnál a step-up váltja ki a második jóváhagyót (prompt §2.3).

**Audit**, a pénzügyi műveletek hash-láncolt naplójába, ahol a spec ezt kéri:
`step_up.requested`, `step_up.satisfied`, `step_up.rejected` (`amr_missing`,
`auth_time_stale`, `subject_mismatch`), `step_up.consumed`, `limit.denied`. A naplóban: ki,
mikor, melyik művelethez, a referenciaösszeg és az `fx_rate_id`. Token soha.

## Modulhatárok

- **Identity:** Domain-szerződés `StepUpVerifier`, value object `StepUpEvidence`
  (`sub`, `auth_time`, `amr`, `acr`); Infrastructure: a `VentSsoOidc` `beginStepUp` és
  `completeStepUp` metódust kap.
- **Platform (`Domain\Authorization`):** `RoleLimits` szerződés a `RoleRank` mellett.
- **Admin:** Application `AuthorizeSensitiveOperation`; Http: step-up controller és
  problem-válaszok.
- **Fx (Domain Query):** konverzió. **Payments, Billing, Ledger:** a meglévő Domain-műveletek,
  az engedélyezés után.

## Adatmodell

- **`role_limits`** (tenant-scoped, módfüggetlen):
  - oszlopok: `tenant_id`, `role` CHECK `in ('admin','finance','support','readonly')` — az
    `owner` CHECK-kel kizárva; `per_transaction_limit_minor bigint`, `daily_limit_minor bigint`,
    `currency char(3)` CHECK `= 'HUF'`, `updated_by_sub`, időbélyegek;
  - `unique (tenant_id, role)`;
  - **alapérték:** 100 000; a napi limit a #128 döntéséig egyenlő a tranzakciós limittel (a
    legszigorúbb ésszerű érték);
  - több szerepkörnél a legmagasabb rangú szerepkör sora számít; sor nélkül a limit 0
    (fail-closed);
  - szerkeszteni csak az `owner` tudja, auditálva.
- **`role_limit_usages`** (mód-scoped):
  - PK: `(tenant_id, livemode, sso_sub, day)`; `used_minor bigint`, HUF;
  - a nap Europe/Budapest szerint számít;
  - `SELECT … FOR UPDATE` a művelet tranzakciójában, így két párhuzamos visszatérítés nem
    csúszhat át együtt;
  - a PSP-n később elbukó művelet nem csökkenti a számlálót (konzervatív irány).
- **`step_up_challenges`** (mód-scoped): a fenti kötés mezői, állapot
  (`pending`, `satisfied`, `consumed`, `expired`), `auth_time`, `amr`, `expires_at`. Megőrzés:
  90 nap; a tényt az audit őrzi tovább.

## Integrációk

**ventSSO (HUMAN-QUEUE #125):** a `max_age` / `prompt=login` és az `acr_values` tiszteletben
tartása, valamint az `auth_time` és az `amr` kiadása az ID tokenben. Amíg ez nincs meg,
**fail-closed**. Saját MFA nem épül.

## Következmények

- **100 000 Ft feletti admin-visszatérítés ma senkinek nem lehetséges**: nem-`owner`-nél a
  limit, `owner`-nél a fail-closed step-up zárja.
- A napi limit személyenként és tenantonként számol.

## Kockázatok

- A ventSSO „megjegyzett eszköz" MFA-ja friss második faktor nélkül is `amr: mfa`-t adhat. A
  ventSSO-nak garantálnia kell a friss faktort `max_age=0` mellett.
- Óraeltérés az `auth_time`-ban: a meglévő 60 másodperces leeway érvényes, ennél több nem.
- Kerülőút a Stripe Dashboardon: a ventPay ezt nem tudja megakadályozni, csak a rekonciliáció
  veszi észre.

## Nyitott kérdések (a tulajdonos dönti el)

1. A napi limit értéke szerepkörönként (#128; javaslat: a tranzakciós limit ötszöröse).
2. Tenantonként vagy platform-szinten számoljon a napi limit? (A szerepkörök ma
   platform-szintűek.)
3. ~~Legyen-e vészút 100 000 Ft feletti visszatérítésre, amíg a ventSSO step-up nem él?~~
   **Eldőlt (tulajdonos, 2026-10-14): nincs vészút** — egyelőre tiltva marad (fail-closed).
   A ventSSO-oldali fejlesztés leírása: `ventsso/docs/handoff/ventpay-step-up.md`.
4. ~~Érvényes legyen-e limit és step-up a `/v1` gépi visszatérítéseire?~~ **Eldőlt (tulajdonos,
   2026-10-14): nem** — a szerepkör-limit és a step-up az admin felület emberi műveleteire
   vonatkozik; a `/v1` gépi visszatérítéseit a szolgáltatás-kliens scope-ja és az idempotencia
   védi (HUMAN-QUEUE #133 lezárva).
5. A limitek módosítása kérjen-e step-upot, ha az már elérhető?

## Mérlegelt alternatívák

- **Saját TOTP:** a 8. tiltásba ütközik. Elvetve.
- **Session-szintű ötperces ablak, műveleti kötés nélkül:** egy step-up más műveleteket is
  átengedne, és az audit nem tudná megmondani, melyikhez tartozott. Elvetve.
- **A limit mint ventSSO-claim:** pénzügyi szabály, nem identitás, és a ventSSO nem ismeri
  az MNB-t. Elvetve.
- **Napi összeg a visszatérítés- és jóváírás-táblákból:** versenyhelyzetes és modulokon
  átnyúló. Helyette számlálósor.
