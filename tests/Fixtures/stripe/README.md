# Stripe fixtures

## Rögzítve — 2026-10-15, valódi Stripe TEST sandboxból

Ezek a válaszok **rögzítettek** (HUMAN-QUEUE #21 / A4): 2026-10-15-én, a Stripe
test sandboxból, API-verzió `2025-08-27.basil`, egy rögzítő futtatással az
app-konténerben, ami élő kulcsot visszautasít. A korábbi, dokumentációból
kitalált fájlok helyére kerültek; a fixture innentől a szolgáltató igazsága —
**rögzített fájlt tesztek kedvéért szerkeszteni tilos** (aranyminta-szellem,
tiltás #14). Ha egy teszt nem fér össze vele, a teszt (vagy, valódi alakeltérésnél,
az adapter) változik.

Kézzel, a rögzítés után módosítva semmi nem lett; a felvétel *közben* kihagyott
(redaktált) mezők:

- `client_secret` — helykitöltő érték (lásd lent, miért);
- URL-ek query stringje (az átirányító címek capability-t hordozhatnak);
- minden `https://pay.stripe.com/…` cím egészben — a nyugta (`receipt_url`) a tokent
  az ÚTVONALBAN hordozza, nem a query stringben, így a csak query-t vágó redakció
  átengedte (security review, 2026-10-16). A két érintett fájl
  (`payment_intent_succeeded_expanded.json`, `payment_intent_settled_expanded.json`)
  ezért újra lett rögzítve, nem kézzel javítva;
- ujjlenyomatok (`fingerprint`) — helykitöltő;
- `request_log_url` — a dashboard naplóhivatkozása.

Mivel minden objektum a saját, valódi azonosítóját viseli, **a fájlok között nincs
közös id**: a vita `payment_intent`-je nem a `payment_intent_succeeded` id-je, a
`dispute_warning` és a `dispute_lost` két külön vita. Ahol egy teszt több
objektumot egy ügyletté kapcsol, azt `array_replace(...)`-szel, kimondottan,
a saját összekötéseként teszi (és a hívás mellett megjegyzi).

### A rögzítés során talált alakeltérések

- **`du_…`, nem `dp_…`:** a sandbox vitái `du_` előtagot kapnak. Az adapter
  `findDispute()` útvonal-őre csak `dp_`-t engedett, tehát minden valódi vitánál
  hibát dobott — javítva, mindkét alakot elfogadja (`StripeRecordedShapesTest`).
- **Off-session `authentication_required`:** a hiba `payment_intent.status` mezője
  `requires_payment_method` (a régi fixture `requires_action`-t mondott). Az adapter
  ettől egyszerű elutasításnak olvasta, `payment.requires_action` esemény nélkül —
  az ügyfelet senki nem kérte vissza. Javítva: az elutasítás OKA
  (`authentication_required`) dönt, az állapot `RequiresAction`.
- **`idempotency_error`:** nincs `code`, csak `type: idempotency_error`. A
  `StripeErrorMapper` típus alapján nem újrapróbálható elutasításra (`RequestRejected`)
  képezi.
- **Viták:** a `balance_transactions` kibontás nélkül, a vitában érkezik; az elvitel
  tétele `fee`-t (vitadíj, a vitás összegtől külön) és `net`-et hordoz; a megnyert
  vita pozitív `dispute_reversal`-tétele `status: pending`. Az adapter az `amount`-ot
  és a `created`-et a dokumentáltak szerint olvassa, a díjat az elvitel `fee`-jéből.
- **Elbukott visszatérítés:** `status: failed`, `failure_reason`,
  `failure_balance_transaction` — az adapter bukottként olvassa, a visszavonás
  napjával.
- **`payment_intent_succeeded_expanded.json`:** a `latest_charge.balance_transaction`
  `null` — a felvétel közvetlenül a megerősítés után készült
  (`capture_method: automatic_async`), a tétel még nem létezett. Az adapter ilyenkor a
  charge `created`-jét adja és díjat nem (ismeretlen, nem nulla). Egy korábbi intent
  kb. egy órával későbbi újraolvasása a `payment_intent_settled_expanded.json`:
  ott a balance transaction kitöltött (`fee` 106 150 század, `fee_details`,
  `exchange_rate: null`); az adapter a tétel `created`-jét és a díjat 1 062 Ft-ra
  (félnél felfelé kerekítve) olvassa.
- **`setup_intent_expanded.json`:** a kibontott `payment_method.card` hordozza a
  márkát, az utolsó négy számjegyet, az `exp_month`/`exp_year` értéket és az országot.
  Az adapter a márkát, az utolsó négyet, az országot és — UI v2 D1 óta — a
  lejáratot olvassa, KIZÁRÓLAG ebből a visszakérdezett objektumból (a webhook
  payloadjából soha; `CardExpiryTest`). Az ujjlenyomat és a többi kártyamező nem
  kerül a tárolásba.
- **`account.json`:** a `GET /v1/account` válasza `settings.dashboard.display_name`
  nélkül — a regisztráció tartalék nevet ad.

### `rate_limited.json` — még kitalált

A `rate_limited.json` **továbbra is szintetikus**: a sandboxon a korlát nem
provokálható ésszerű módon. A hibatest alakját a dokumentáció adja; ezt a
fájlt a szolgáltatótól rögzíteni nem lehet, és ez nem hiba.

## Miért nem hitelesítő-alakúak az értékek

A `client_secret` élesben **valódi titok**: vele a böngészőből be lehet fejezni
egy fizetést. Egy hitelesítő-alakú sztring a repóban akkor is találat egy
titok-szkennernek, ha kitalált — és jogosan, mert a szkenner nem tudja
megkülönböztetni. A fixture-ök ezért felismerhetően helykitöltő értékeket
használnak: az adapter csak annyit néz, hogy sztring-e és továbbadja-e, tehát a
mérés nem gyengül tőle.

Ugyanez vonatkozik a teszt-titkokra a `tests/Feature/Payments/` alatt. A
webhook-titkoknak nincs `whsec_` előtagjuk — a HMAC-nek a sztring alakja
közömbös. Az API-kulcs viszont **felismert alakú kell legyen**, mert az adapter
`sk_`/`rk_` és `_live_`/`_test_` előtagot követel, és bármi másra nem hív: ezért
`rk_test_placeholder`, két literálból összefűzve, alacsony entrópiával. A
különbség nem véletlen — ahol az alaknak jelentése van, ott az alakot kell
használni, ahol nincs, ott nem szabad hitelesítőnek látszani.

## `payment_intent_authentication_required.json` — melyik állapot?

A rögzített off-session (`off_session=true`) megerősítés `authentication_required`
elutasítása után az intent **`requires_payment_method`** állapotban marad (az ON-session
megerősítés ad `requires_action`-t, lásd `payment_intent_requires_action.json`). A két
alak két út; az adapter az off-session elutasításból is `RequiresAction` állapotot
képez, mert az ügyfél jelenléte a gyógyír, és az eseményt ez indítja.

## `dispute_*.json` — a vita (HUMAN-QUEUE #28/#35)

Rögzített sandbox-viták: `dispute_needs_response` és `dispute_won` ugyanaz a vita két
lépésben, `dispute_warning` és `dispute_lost` önálló viták. Az adapter ebből ezt
olvassa: `payment_intent`, `amount`/`currency`, `status`, `reason`,
`evidence_details.due_by`, és a `balance_transactions` negatív (elvitt) és pozitív
(visszaadott) tételének `created` időpontját — ez utóbbi a rekonciliáció napja —,
valamint az elvitel `fee` mezőjét (vitadíj).
