---
paths: ["app/Modules/Invoicing/**"]
---

# Fiskális számlázási szabályok

- A ventPay **nem oszt fiskális sorszámot** és **nem hív NAV-ot közvetlenül**. Ez az invoicer dolga.
- `billing_document` = belső számlázási dokumentum. `fiscal_document` = az invoicer bizonylata.
  A kettőt összekeverni jogi kockázat.
- **Tenantonként pontosan egy aktív invoicer**, részleges unique indexszel kikényszerítve.
- A fiskális kiállítás **soha nem blokkolja a fizetést**, és fordítva. Külön életciklus,
  külön retry.
- Minden kísérlet `fiscal_document_attempts` sort ír: payload hash, válasz, hibakód, időpont.
- Teljes visszatérítés → **sztornó**. Részleges vagy adatjavítás → **helyesbítő**.
  A döntés egy helyen él, tesztelve.
- A szolgáltató XML-je, mezőnevei és hibakódjai **kizárólag az adapterben**.
- PDF a ventVaultba (`VENTVAULT_ENABLED`), különben lokálisan `TODO: ventVault` jelöléssel.
- `INVOICING_LIVE=false` esetén NullInvoicer, `NULL-INV-` előtagú sorszámmal.
