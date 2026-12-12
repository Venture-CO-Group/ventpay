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
