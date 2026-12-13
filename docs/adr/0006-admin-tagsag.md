# ADR 0006 — Admin tagság

**Állapot:** Elfogadva (2026-10-14)
**Kapcsolódó:** `docs/plans/ui-v2.md` D2, D10, U9; prompt §2.4; HUMAN-QUEUE #126; CLAUDE.md §13; `AdminScope` (tulajdonosi döntés, 2026-09-22)
**Érinti:** Identity, Admin, Platform

## Kontextus

Saját felhasználótábla nincs, és nem is lesz (8. tiltás). A jelenlegi állapot:
- **Szerepkörök:** a ventSSO access token `resource_access.<client>.roles` claimjéből jönnek
  (`RoleMapper`). Öt ventPay-szerepkör van (`owner`, `admin`, `finance`, `support`,
  `readonly`), aliasok: `superadmin→owner`, `viewer→readonly`.
- **Platform-szintűek:** a 2026-09-22-i döntés szerint minden admin minden tenantot lát
  (`AdminScope`).
- **A `workspace_members` tábla** (tenant-scoped: `sso_sub`, `email`, `name`, `roles jsonb`,
  `last_seen_at`) idempotens író-osztálya a `ProvisionWorkspaceMember`, de **az admin belépési
  út ma nem hívja** — a tükör a gyakorlatban üres.
- **A ventSSO-nak van** `organizations/{org}/members` admin API-ja, de a ventPay
  szolgáltatásként nem tudja hívni (HUMAN-QUEUE #126). A ventPay tenant és a ventSSO
  organization között ma nincs leképezés.

## Döntés

1. **Az igazság a ventSSO.** Engedélyezéskor a ventPay **soha nem olvassa a tükröt**, mindig
   az ellenőrzött access token szerepköreit (`RoleMapper` → `RoleRank`). A tükör megjelenítésre
   és audit-kontextusra szolgál.
2. **A tükör töltése.** Admin belépéskor és tenant-váltáskor az Identity Domain-szerződése
   (`WorkspaceMembers::record(SsoIdentity)`, implementációja a meglévő
   `ProvisionWorkspaceMember`) upsertel a kötött tenantba. A `roles` a legutóbb látott
   platform-szintű szerepkörök pillanatképe. Az admin identitást továbbra is egyedül a
   `SignInController` útja írja (CLAUDE.md §13).
3. **Read-only taglista (U9).** Név, e-mail, szerepkör (D2-címkékkel), utoljára látva, és egy
   „tükör — az igazság a ventSSO" jelölés. Meghívó, szerepkör-módosító és eltávolító gomb
   nincs: helyette egy letiltott vezérlő a magyarázattal, a kódban `TODO: ventSSO`
   (HUMAN-QUEUE #126).
4. **Írási út — megtervezve, nem építve.** A ventPay kezdeményez, a ventSSO materializál:
   - Identity Domain-szerződés: `MembershipAdmin` (`invite`, `changeRole`, `deactivate`);
   - ma egy null-implementáció mögött `MembershipAdminUnavailable`-t dob → a UI read-only;
   - később a `VentSsoMembershipAdmin` gépi hitelesítéssel hívja a ventSSO-t, `Idempotency-Key`-jel
     és auditálva;
   - a tükör a ventSSO **válaszából** frissül, nem a saját kérésből.
5. **Az utolsó `owner` védelme.** A ventPay nem kezdeményezheti annak eltávolítását vagy
   lefokozását, aki után nulla `owner` maradna. A számolás a ventSSO **élő válaszából** megy,
   nem a tükörből, mert a tükör elavulhat. Mivel a szerepkörök platform-szintűek, ez
   platform-szintű szabály. A ventSSO saját admin felülete megkerülheti a ventPay-t, ezért a
   szabályt a ventSSO-nak is ki kell kényszerítenie — erről handoff kell.
6. **Szerepkör-leképezés (D2).** Csak a terminológia igazodik:
   - `super_admin` = `owner`;
   - `billing_admin` = `admin` + `finance`;
   - `billing_viewer` = `support` + `readonly`.

   A konfigurált öt szerepkör és a `RoleRank` nem változik. A `billing_admin` és a
   `billing_viewer` **nem lesz** `role_aliases` bejegyzés, mert egy-a-többhöz leképezés nem
   alias. A spec 14.4 „`billing_admin`+" szabálya: `finance` vagy magasabb.

## Modulhatárok

- **Identity:** a tükör írója; Domain-szerződések: `WorkspaceMembers`, `MembershipAdmin`;
  Domain Query: `WorkspaceMemberDirectory`.
- **Admin:** csak a Domain Query-t és a `MembershipAdmin`-t használja; táblához nem nyúl.

## Adatmodell

A `workspace_members` sémája nem változik; módfüggetlen (ADR 0004). Új tábla nincs. Ha az
írási út él, jön egy `tenants.sso_organization_id` (nyitott kérdés). A tenant offboardolása
a tagokat ma is törli — ez változatlan.

## Integrációk

**ventSSO:** ma csak OIDC-belépés. Később az `organizations/{org}/members` vagy a
kliensszerepkör-kiosztó API, szolgáltatás-hitelesítéssel (HUMAN-QUEUE #126). Addig a lista
read-only, a kódban `TODO: ventSSO`. Kerülőút — helyi szerepkör-írás — nincs.

## Következmények

- A taglista csak azokat mutatja, akik az adott tenantban már jártak, és az utolsó
  belépéskori szerepkörükkel. A UI ezt kiírja.
- Új admin felvétele és szerepkör-változás ma is a ventSSO-ban történik.

## Kockázatok

- **Elavult tükör:** egy deaktivált ember `owner` szerepkörrel látszhat. Az „utoljára látva"
  és a „tükör" jelölés ezt kezeli; engedélyezés a tükörből nincs.
- **PII a tükörben** (név, e-mail) olyan emberekről, akik már nincsenek a csapatban.
  Megőrzési szabály kell.
- **Utolsó `owner` közvetlenül a ventSSO-ban:** a ventPay ezt nem tudja megakadályozni.

## Nyitott kérdések (a tulajdonos dönti el)

1. Melyik ventSSO API a helyes célpont: az organization-tagság vagy a ventpay-kliens
   szerepkör-kiosztása? Kell-e tenant↔organization leképezés?
2. Legyen-e tenantonkénti szerepkör-kiosztás? (Ez az `AdminScope`-ot szűkítené.)
3. A tükör megőrzése: mennyi idő után törlődjön, akit nem láttunk?
4. Kezeljen-e a ventPay egyáltalán szerepkört, vagy maradjon mindig a ventSSO-ban, egy
   deep linkkel?

## Mérlegelt alternatívák

- **Helyi felhasználótábla:** a 8. tiltásba ütközik. Elvetve.
- **Csak a tükröt író „írási" UI:** hazudna — a ventSSO és a token mást mondana. Elvetve.
- **Periodikus szinkron a ventSSO-ból:** ugyanazt a szolgáltatás-hitelesítést igényli, mint az
  írási út; az írási úttal együtt jön.

## Megvalósítás: az üzemeltetői csapat (`v1.34.0`, 2026-12-13)

A ventSSO `v1.15.0` szolgáltatás-tagkezelő API-ja (`/api/admin/v1/service/organizations/{org}/members…`, M2M kulcs,
`members:read`/`members:write`, szervezetenkénti grant) az 1. nyitott kérdésre az **organization-tagságot** nevezi meg.
A ventPay a **saját üzemeltetői szervezetének** csapatát kezeli vele (`VentSsoMembershipAdmin`, `/admin/team`), a bérlői
`workspace_members` tükör változatlanul read-only és bérlőnként más dolog. Elvek, amiket a kód tart:

- a lista a ventSSO-ból jön minden megtekintéskor, helyi másolat és helyi felhasználó nincs (8. tiltás);
- minden írás a belépett admin ventSSO-azonosítóját küldi `on_behalf_of`-ként, `reason`-nel, `Idempotency-Key`-jel;
- az indoklás zárt lista, mert a ventPay auditja nem őrizhet gépelt szöveget; az audit-sor a kiválasztott bérlő naplójába
  kerül (a ventPay naplója bérlőhöz kötött), a hash-láncolt igazság a ventSSO-é;
- az utolsó owner és minden owner védelme a ventSSO-é (`owner_protected`): a kulcs sem csinál, sem nem érint ownert;
- bekötés nélkül null driver: az oldal „nincs bekötve"-t mond, az írások tagadnak (HUMAN-QUEUE #173).

### Hova kerül az üzemeltetői csapat-írások audit-sora — TULAJDONOSI DÖNTÉS (2026-12-13)

A ventPay auditja bérlőkötött (`audit_logs.tenant_id NOT NULL`, RLS), az idempotencia-tár is bérlőnkénti; az `/admin/team`
írásai ezért `admin.tenant` mögött futnak, és az `operator_member.*` sor a **kiválasztott bérlő** naplójába kerül.
**A tulajdonos döntése: az audit bérlőnkénti marad**, nincs külön üzemeltetői/platform bérlő. A mérlegelt ár: egy
platform-esemény egy ügyfélbérlő naplójában látszik, és a bérlő kivezetésekor a sor vele törlődik; a nyereség: nincs új,
ügyfél nélküli bérlő (seed, kivezetés-védelem, riport-kizárás, RLS-vizsgálat). A hash-láncolt igazság mindkét esetben a
ventSSO auditja (a kulcs mint szereplő, `reason`, `on_behalf_of`).

Ugyanezen a napon: az `/admin/team` írásaihoz **nincs szükség step-upra**.

### Munkamenet deaktiválás/lefokozás után

A ventPay admin munkamenete a session-tárban él, session-azonosító szerint, nem ventSSO-alany szerint, ezért egy személy
munkamenetei olcsón nem találhatók meg és nem szakíthatók meg. Deaktiválás vagy `member`-re fokozás után a képernyő jelzi,
hogy a személy jelenlegi munkamenete legfeljebb `max_session_hours` (10) óráig él; a visszavonás BACKLOG-tétel.
