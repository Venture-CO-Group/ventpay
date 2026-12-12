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

## Connect V4a (2026-12-12)

- `checkout_session_*.json`: a Checkout Session on a connected account (direct charge, `Stripe-Account` header), as
  the [Session object](https://docs.stripe.com/api/checkout/sessions/object) and
  [Create a Session](https://docs.stripe.com/api/checkout/sessions/create) describe it; the read-back expands
  `payment_intent` and `payment_intent.payment_method`. The `id` (and `url`) are set by the test. **Documentation-derived
  until #150**, with two open points to check against the recording:
  1. whether the read-back echoes `custom_text.submit.message` (the object page lists `custom_text` but does not
     document the echo) — the adapter compares the text only when it is echoed;
  2. a HUF `amount_total` in the two-decimal API form (`1200000` = 12 000 Ft, `StripeAmountMapper`) on a connected
     account — the #148 question.
