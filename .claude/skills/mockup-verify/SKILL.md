---
name: mockup-verify
description: The Playwright screenshot verification loop for Venture single-file HTML mockups. Use whenever a mockup is created or changed, before calling it finished.
---

# Mockup-verify

Egy mockup, amit nem néztél meg, nincs kész. Ez a hurok gépesíti a ránézést.

## Előfeltétel

A mockup egyfájlos HTML, dock-alapú képernyőváltóval, és a `go('screenId')` a konzolból hívható.

## A hurok

```bash
# 1. statikus szerver a mockup mellől
cd <mockup könyvtára> && python3 -m http.server 8765 &
```

```js
// 2. verify-mockup.mjs
import { chromium } from '@playwright/test';
const screens = ['login', 'dashboard', 'settings'];      // a dock elemei
const sizes = [[1440, 900], [390, 844]];                 // desktop + mobil
const browser = await chromium.launch();
for (const [w, h] of sizes) {
  const page = await browser.newPage({ viewport: { width: w, height: h } });
  await page.goto('http://localhost:8765/<fájl>.html');
  for (const s of screens) {
    await page.evaluate((id) => go(id), s);
    await page.waitForTimeout(400);                       // ~350ms fade + tartalék
    await page.screenshot({ path: `/tmp/mockup-${s}-${w}.png` });
  }
  await page.close();
}
await browser.close();
```

```bash
# 3. futtatás
node verify-mockup.mjs
```

## 4. Nézd meg a képeket

Olvasd be a `/tmp/mockup-*.png` fájlokat **egyenként**, és keresd:

- átfedő vagy levágott szöveg
- olvashatatlan kontraszt (üvegfelületen világos szöveg világos háttéren)
- elcsúszott rács, nem 8pt-re illeszkedő térköz
- vászonról kilógó elem, vízszintes görgetés
- olyan képernyő, ami **nem váltott** — ilyenkor a `go()` vagy az id hibás
- hiányzó glow-line, vagy nem az app témájú variánsa
- mobil nézetben szétesett elrendezés

## 5. Javíts és ismételd

Amíg minden képernyő mindkét méretben rendben nincs.

## 6. Jelentés

Írd meg magyarul: mely képernyőket ellenőrizted vizuálisan, milyen méreteken, mit javítottál, és mi maradt szándékosan kidolgozatlanul.

## Amit soha

- Soha ne jelentsd késznek úgy, hogy nem nézted meg a screenshotot.
- Soha ne csak desktopon ellenőrizz.
- Soha ne hagyd bent a `Lorem ipsum`-ot vagy a placeholder adatot — magyar, hihető minta kell.
