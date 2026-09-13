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
