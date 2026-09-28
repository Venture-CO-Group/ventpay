# Stripe fixtures

**Ezek a válaszok NEM éles sandboxból rögzítettek.** A Stripe API kulcs emberi
kapun áll (HUMAN-QUEUE #2), tehát a mezőnevek és az alakok a **publikus Stripe
API-dokumentációból** származnak, nem egy valódi hívás naplójából.

Ez különbség, ami számít: egy kitalált fixture a saját feltételezésünket
méri vissza, nem a szolgáltatót. A `PAYMENTS_LIVE` billentése előtt ezeket a
fájlokat **újra kell rögzíteni** egy valódi sandbox hívásból, és a különbséget
külön review-nak kell megnéznie — HUMAN-QUEUE #21.

Amíg ez nem történt meg, a fixture-ök arra jók, amire a fázisterv szánja őket:
az adapter *saját* logikáját mérik (összegleképzés, hibaleképzés,
idempotencia-kulcs, aláírás-ellenőrzés), nem azt, hogy a Stripe tényleg ezt
küldi.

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

A fixture `status: requires_action` értéket ad: ez az ON-session megerősítés
alakja (a vevő jelen van, 3DS-t kell teljesítenie). Egy OFF-session
(`off_session=true`) megerősítésnél a Stripe az `authentication_required`
elutasítás után az intentet `requires_payment_method` állapotban hagyja — ezt
a `ScaAndMitTest` `stripe_decline()` segédje adja, és a retry-őr tesztjei arra
épülnek. A két alak nem ellentmondás, hanem két út; új tesztnél azt válaszd,
amelyik a mért útnak megfelel.

## `dispute_*.json` — a vita (HUMAN-QUEUE #28/#35)

A publikus dokumentáció dispute-objektumából, szintén NEM rögzítve. Az
adapter ebből ezt olvassa: `payment_intent`, `amount`/`currency`, `status`,
`reason`, `evidence_details.due_by`, és a `balance_transactions` tömb
negatív (elvitt) és pozitív (visszaadott) tételének `created` időpontját —
ez utóbbi a rekonciliáció napja. A #21 újrarögzítésekor külön nézendő, hogy a
`balance_transactions` a GET válaszban kibontva érkezik-e.
