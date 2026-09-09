---
name: pr-kapu
description: The full Venture gate sequence before a commit or PR — tests, review, contract check, security scans, and the crypto second-reviewer rule. Use before every commit and PR.
---

# PR-kapu

Minden kaput végig kell futtatni. Nincs "ez most kicsi, átugorjuk".

## A sorrend

### 1. Tesztek
```bash
composer test && npm run typecheck
npm run e2e          # ha a változás flow-t érint
```
Piros vagy skippelt teszt = megállás. A commit-hook ezt amúgy is blokkolja.

### 2. Formázás
```bash
./vendor/bin/pint
```

### 3. Kód-review — külön kontextusban
`venture-reviewer` a diffre. **Soha ne az az ágens review-zzon, amelyik írta.**
BLOKKOLÓ találat → vissza a 1. pontra.

### 4. Kontraktus
`venture-contract-guard` a diffre. Újraimplementált képesség vagy `/v1` breaking change → BLOKKOLÓ.

### 5. Biztonsági review — feltételes
Ha a diff érint: kriptót, pénzt, autentikációt, autorizációt vagy személyes adatot →
`venture-security` **kötelező második reviewer**. Kripto esetén KAT vektorok nélkül nincs átengedés.

### 6. Scannerek
```bash
aikido      # blokkoló
nightvision # blokkoló
```
Mindkettőnek tisztán kell lennie. A találatokat olvasd el — ne feltételezd, hogy false positive.

### 7. coderabbit
Kérj review-t, és a BLOKKOLÓ megjegyzéseket vezesd át.

### 8. Commit és push
```bash
git add -A
git commit -m "<típus>(<scope>): <mit és miért>"
git push -u origin feat/phaseN-<név>
```
- Branch: `feat/phaseN-<név>` — `main`-re közvetlenül soha.
- Commit üzenet angolul, leíró. Nem "fix", nem "wip".
- **Auto-merge soha.** PR igen, összefésülés emberi döntés.

## Definition of Done

- [ ] Tesztek zöld · [ ] pint lefutott · [ ] reviewer átment · [ ] contract-guard tiszta
- [ ] (ha releváns) security + KAT · [ ] aikido + nightvision tiszta · [ ] coderabbit átment
- [ ] Nincs beégetett titok · [ ] A spec érintett pontja teljesül · [ ] Dokumentáció szinkronban
