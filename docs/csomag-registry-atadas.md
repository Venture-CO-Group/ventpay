# A három megosztott csomag publikálása — átadás

**HUMAN-QUEUE #56.** Tulajdonosi döntés, 2026-09-21: a `@venture-co-group/design`,
`@venture-co-group/ui` és `@venture-co-group/sdk` a **GitHub Packages**
npm-regiszterébe kerül, átnevezett scope-pal.

Ez a dokumentum azt írja le, ami **nem a ventPay repóban** történik. A ventPay
oldala kész: `.npmrc`, és a dokumentumok átnevezve.

---

## Miért nem én csináltam meg

A ventPay repó saját őre (`.claude/scripts/guard-write.sh`) blokkolja a
megosztott csomagok szerkesztését app-repóból:

> BLOKKOLVA: a(z) venture-design megosztott csomag app-repóból nem
> szerkeszthető. Ez külön repó, saját review-val.

Ez szándékos és helyes: a három csomagnak saját review-ja van, és egy
app-repóból indított szerkesztés megkerülné. **Az őrt nem kapcsoltam ki** — az
a szabály megkerülése lenne, nem a betartása. A tartalom itt áll, készen;
alkalmazni a csomagok saját repójában kell.

---

## Miért `@venture-co-group` és nem `@venture`

A GitHub Packages npm-regisztere megköveteli, hogy a csomag scope-ja a
**tulajdonos szervezet neve** legyen. A `@venture` scope-hoz egy `venture` nevű
GitHub szervezet kellene — az pedig **2015 óta létezik és nem a miénk** (nulla
publikus repó, lefoglalt név). Ezt ellenőriztem, nem feltételeztem.

Az npmjs-en a `@venture` scope üres, tehát ott megtartható lett volna a név —
de az fizetős szervezetet jelent, és a csomagok egy harmadik félnél ülnének.
A tulajdonos ezt mérlegelve az átnevezést választotta.

---

## 1. `venture-design` — a lánc alja

Ezzel kell kezdeni: a `venture-ui` erre épül.

### `package.json`

```diff
-  "name": "@venture/design",
+  "name": "@venture-co-group/design",
   "version": "0.1.0",
   "description": "…",
   "type": "module",
   "license": "UNLICENSED",
-  "private": true,
+  "repository": {
+    "type": "git",
+    "url": "git+https://github.com/Venture-CO-Group/venture-design.git"
+  },
+  "publishConfig": {
+    "registry": "https://npm.pkg.github.com"
+  },
```

A `private: true` **el kell hogy tűnjön**: az npm ettől bármelyik regiszterbe
való publikálást megtagad. Amit védett, azt a regiszter veszi át — egy GitHub
Packages csomag a szervezet jogosultságait örökli, tehát a tagoknak olvasható
és senki másnak. A `repository` mező nem díszlet: ez köti a csomagot a
repóhoz, és ebből lesz a jogosultság.

### `.github/workflows/publish.yml` (új)

```yaml
# Publikálás a GitHub Packagesbe, verzió-tagre.
#
# TAGRE ÉS NEM AZ ALAPÁGRA VALÓ PUSHRA, mert egy publikált verzió
# megváltoztathatatlan: az npm megtagadja a felülírását, tehát egy minden
# merge-re publikáló workflow a második olyan merge-nél elhasal, ami nem emelt
# verziót — és ez mindenkit megtanít arra, hogy a piros pipeline-t figyelmen
# kívül hagyja. A tag szándékos cselekedet, és a `v0.1.0` megmondja, melyik
# verzióról van szó.
#
# A TAG ÉS A MANIFEST EGYEZÉSÉT a job ELLENŐRZI, nem elhiszi. A `v0.2.0` tag
# egy 0.1.0-t mondó manifesttel vagy 0.1.0-t publikál egy mást állító tag
# alatt, vagy átláthatatlanul elhasal, mert a 0.1.0 már létezik. Egyiket sem
# utólag kell megtudni.
name: Publish

on:
  push:
    tags:
      - 'v*'

permissions:
  contents: read
  # Az egyetlen írás, amire ennek a workflow-nak szüksége van — és az ok,
  # amiért nem kell hozzá tárolt hitelesítő: a GITHUB_TOKEN a SAJÁT repója
  # csomagjait publikálhatja.
  packages: write

jobs:
  publish:
    name: Build and publish to GitHub Packages
    runs-on: ubuntu-latest

    steps:
      - uses: actions/checkout@11d5960a326750d5838078e36cf38b85af677262 # v4

      - uses: actions/setup-node@49933ea5288caeca8642d1e84afbd3f7d6820020 # v4
        with:
          node-version: '22'
          # Ez írja meg azt az .npmrc-t, ami a scope-ot a GitHub Packagesre
          # mutatja és a NODE_AUTH_TOKEN-t olvassa. Semmi belőle nem kerül a
          # repóba.
          registry-url: 'https://npm.pkg.github.com'
          scope: '@venture-co-group'

      - name: A tag és a manifest egyezik
        run: |
          tagged="${GITHUB_REF_NAME#v}"
          declared="$(node -p "require('./package.json').version")"
          if [ "$tagged" != "$declared" ]; then
            echo "A tag ${GITHUB_REF_NAME} szerint ${tagged}, a package.json szerint ${declared}." >&2
            echo "Emeld a manifestet és tagelj újra: egy publikált verzió nem cserélhető le." >&2
            exit 1
          fi

      - name: Install
        run: npm ci

      - name: Build
        run: npm run build

      - name: Test
        run: npm test

      - name: Publish
        run: npm publish
        env:
          NODE_AUTH_TOKEN: ${{ secrets.GITHUB_TOKEN }}
```

### Kiadás

```bash
git tag v0.1.0 && git push origin v0.1.0
```

---

## 2. `venture-ui` — ez a `design`-ra épül

Ugyanaz a `package.json` változás (`name` → `@venture-co-group/ui`, `private`
le, `repository` a `venture-ui`-ra, `publishConfig`), **plusz a függőség
átnevezése**:

```diff
   "peerDependencies": {
-    "@venture/design": "*"
+    "@venture-co-group/design": "^0.1.0"
   },
   "devDependencies": {
-    "@venture/design": "github:Venture-CO-Group/venture-design"
+    "@venture-co-group/design": "^0.1.0"
   }
```

A `*` helyett `^0.1.0`: egy peer, ami bármit elfogad, nem mond semmit — és pont
az a csomag, aminek a tokenjeire a komponensek épülnek.

**És ennek a repónak `.npmrc`-re is szüksége van**, mert nemcsak publikál,
hanem telepít is a regiszterből:

```
@venture-co-group:registry=https://npm.pkg.github.com
//npm.pkg.github.com/:_authToken=${NODE_AUTH_TOKEN}
```

A workflow ugyanaz, egy különbséggel: az `npm ci` lépésnek is kell a token,
mert a `@venture-co-group/design`-t a regiszterből húzza:

```yaml
      - name: Install
        run: npm ci
        env:
          NODE_AUTH_TOKEN: ${{ secrets.GITHUB_TOKEN }}
```

> A `GITHUB_TOKEN` itt **elég**, mert a `venture-design` csomag ugyanannak a
> szervezetnek a tulajdona — de a csomag beállításainál engedélyezni kell a
> `venture-ui` repó olvasási hozzáférését (Package settings → Manage Actions
> access → a repó hozzáadása). Enélkül az install 403-at kap.

---

## 3. `venture-sdk`

A legegyszerűbb: nincs `@venture` függősége. Csak a `package.json` változás
(`name` → `@venture-co-group/sdk`, `private` le, `repository`,
`publishConfig`) és ugyanaz a workflow. A `build` itt `tsup`, a `test`
lépést a repó saját scriptjéhez kell igazítani (ha nincs `test`, a lépés
elhagyandó — egy `npm test`, ami „missing script"-tel elhasal, olyan piros,
ami semmit nem mond).

---

## 4. A token, ami a tulajdonosé

A ventPay CI-jának **nem elég a `GITHUB_TOKEN`**: az csak annak a repónak a
csomagjait olvassa, amelyikben fut, ezek a csomagok pedig máshol élnek.

Kell egy szervezeti olvasó token:

- **Fine-grained personal access token** a szervezetre, `Packages: read-only`
  jogosultsággal — vagy egy GitHub App installation token, ha az App-ot amúgy
  is használjátok;
- a ventPay repóban `NPM_TOKEN` néven **repository secret**;
- és a fejlesztői gépeken ugyanez a shell profilból exportálva.

**Ez titok, tehát nem az én dolgom létrehozni, és soha nem kerül a repóba.**
A `.npmrc` a hitelesítés ALAKJÁT hordozza (`${NPM_TOKEN}`), a hitelesítőt
sosem.

Amikor megvan, a ventPay CI-ja kap egy Node lépést — ma nincs neki, mert
nincs frontend (az M5.1 ettől a kaputól függ):

```yaml
      - uses: actions/setup-node@49933ea5288caeca8642d1e84afbd3f7d6820020 # v4
        with:
          node-version: '22'
      - name: npm ci
        run: npm ci
        env:
          NPM_TOKEN: ${{ secrets.NPM_TOKEN }}
```

---

## 5. Ami még a régi nevet mondja

- **`.claude/agents/*.md`** — ezek a `venture-kit` plugin repójából jönnek, nem
  a ventPay-ből. Ott kell átírni őket, különben az agentek a nem létező
  `@venture/design`-t fogják keresni.
- **`@venture/kms`** — a negyedik npm csomag a családban, ugyanez a kezelés vár
  rá. Ma semmit nem blokkol, ezért nincs benne ebben a körben.
- **`venture-crypto-core`** — nem npm csomag (nincs `package.json` a
  gyökérben), tehát nem érinti.

---

## 6. A sorrend

1. `venture-design` PR → merge → `v0.1.0` tag → publikálva
2. `venture-ui` PR (a `design` már elérhető) → merge → tag
3. `venture-sdk` PR → merge → tag
4. `NPM_TOKEN` secret a ventPay repóban
5. **Ezután indulhat az M5.1** — és az első commitja az, ami a három
   függőséget beteszi a ventPay `package.json`-jába. Előbb nem: egy még nem
   publikált csomagra mutató függőség minden buildet azonnal eltörne.
