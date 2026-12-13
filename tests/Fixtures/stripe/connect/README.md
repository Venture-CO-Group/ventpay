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

## Connect V4b (2026-12-12)

- `payment_intent_*.json`, `refund_*.json`, `refunds_list.json`: an off-session charge and its refunds on a connected
  account, as the [PaymentIntent object](https://docs.stripe.com/api/payment_intents/object),
  [Create a PaymentIntent](https://docs.stripe.com/api/payment_intents/create) (`off_session=true`, `confirm=true`),
  the [Refund object](https://docs.stripe.com/api/refunds/object) and [List all refunds](https://docs.stripe.com/api/refunds/list)
  (`charge=`) describe them. The two `payment_intent_error_*` bodies follow [Error handling](https://docs.stripe.com/error-handling)
  and [Error codes](https://docs.stripe.com/error-codes): a card refusal carries the intent in `error.payment_intent`.
  **Documentation-derived until #150**, with open points to check against the recording:
  1. an OFF-session `authentication_required` leaves the intent in `requires_payment_method` (recorded on the platform's
     own account, HUMAN-QUEUE #21 — assumed the same on a connected account);
  2. the Refund object has no `livemode`: the adapter takes the world of the key it asked with (a test key cannot read a
     live object);
  3. HUF amounts in the two-decimal API form on a connected account (#148).

## Connect V4c (2026-12-12)

- `dispute_*.json`: a dispute on a connected account's charge, as the [Dispute object](https://docs.stripe.com/api/disputes/object)
  and [Disputes on Connect](https://docs.stripe.com/connect/disputes) describe it (direct charge: the dispute lives on the
  merchant's account and is read with `Stripe-Account`). The `evidence` block carries guest PII on purpose — the
  redaction test proves it never reaches `gateway_events`. **Documentation-derived until #150**, with open points to
  check against the recording:
  1. the `du_…` id shape on a connected account (the platform's own sandbox issued `du_…`, HUMAN-QUEUE #21);
  2. `balance_transactions` expanded on the dispute object as on the platform (the withdrawal is read from it);
  3. a HUF `amount` in the two-decimal API form (#148).

## Connect V6b (2026-12-13)

- `payment_method_cloned.json` / `payment_method_attached.json` / `customer_created.json`: the answers to
  [Clone a PaymentMethod](https://docs.stripe.com/connect/direct-charges-multiple-accounts) (`POST /v1/payment_methods`
  with `customer` and `payment_method` of the PLATFORM, `Stripe-Account` of the merchant),
  [Attach](https://docs.stripe.com/api/payment_methods/attach) and
  [Create a Customer](https://docs.stripe.com/api/customers/create) on the merchant's account. **Documentation-derived
  until #150.** The adapter takes the card's brand, last four and expiry (UI v2 D1) from the CLONE's answer — the provider's
  own object read at the moment of cloning, never a webhook payload. Open points for the recording: whether the clone's
  `card` object carries the same four facts the source had (it does in the documentation), and whether an on-session
  confirmation with `setup_future_usage=off_session` on a cloned-and-attached card needs a mandate of its own on the
  merchant's account (the adapter sends none: Stripe's `mandate_data` online acceptance carries an IP address and a
  user agent, and ventPay stores no raw IP — 12th prohibition).
