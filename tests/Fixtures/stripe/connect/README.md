# Stripe Connect fixtures — DOKUMENTÁCIÓBÓL, NEM RÖGZÍTVE

Ezek a fájlok **nem** a Stripe sandboxból rögzítettek, hanem az API-referencia alakját követik
(`2025-08-27.basil`; [Account object](https://docs.stripe.com/api/accounts/object),
[Account Session](https://docs.stripe.com/api/account_sessions/object),
[Handle verification, v1](https://docs.stripe.com/connect/handling-api-verification?accounts-namespace=v1)).

**Miért:** 2026-12-12-én a platformfiók sandboxa a fióklétrehozást elutasította („You can only create new accounts if
you've signed up for Connect”): a Connect bekapcsolása a tulajdonos lépése (HUMAN-QUEUE #150), és vele a #148
(magyar connected account, HUF-elszámolás) is igazolatlan.

**Teendő a #150 után:** a fájlokat a `../README.md` A4-mintája szerint, a sandboxból újra kell rögzíteni
(`client_secret` helykitöltővel), és a rögzített változat lesz az igazság. Addig ezek a fájlok a teszt feltevései,
nem a szolgáltató szava — egy rögzítéskor talált eltérés az adaptert javítja, nem a rögzített fájlt.

## Connect V3b (2026-12-12)

- `account_unreachable.json`: a platform's read of an account that deauthorized it. The **shape is a guess from the
  documentation** ([Connect webhooks](https://docs.stripe.com/connect/webhooks?accounts-namespace=v1): after
  `account.application.deauthorized` the platform can no longer make API calls for the account); the exact `type`,
  `code` and HTTP status are to be recorded after #150. The adapter treats only `permission_error`, or
  `invalid_request_error` with `code: account_invalid`, as "unreachable" (→ `disconnected`, final); every other request
  error — `parameter_unknown`, `resource_missing`, a non-JSON 4xx from a proxy — fails the event instead, and
  `authentication_error` (the platform's own key) never disconnects. Compare the recorded answer against THIS rule.
- The event bodies in `tests/Feature/Webhooks/ConnectWebhookTest.php` follow the [Event object](https://docs.stripe.com/api/events/object)
  (top-level `account` on every Connect event); recorded events replace them after #150.
