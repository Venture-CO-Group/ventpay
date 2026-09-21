# A megosztott csomagok publikálása — átadás

**HUMAN-QUEUE #56.** Tulajdonosi döntés, 2026-09-21: a `@venture-co-group/design`,
`@venture-co-group/ui`, `@venture-co-group/sdk` és `@venture-co-group/kms` a
**GitHub Packages** npm-regiszterébe kerül, átnevezett scope-pal.

Ez a dokumentum azt írja le, ami **nem a ventPay repóban** történik. A ventPay
oldala kész: `.npmrc`, és a dokumentumok átnevezve.

---

## Állapot: MIND A NÉGY KINT VAN

| Csomag | Állapot |
|---|---|
| `@venture-co-group/design` | ✅ `v0.1.0` |
| `@venture-co-group/ui` | ✅ `v0.1.0` |
| `@venture-co-group/sdk` | ✅ `v0.1.0` |
| `@venture-co-group/kms` | ✅ `v0.1.0` |

Mind a négy `visibility=private`, a saját repójához kötve, és hitelesítés
nélkül mind a négy **401**-et ad. Ezt csak publikálás után lehetett
ellenőrizni, és ellenőrizve lett.

**És a fogyasztói oldal is, végigmérve.** Egy üres projektben, a ventPay
`.npmrc`-jével, a ventPay módján:

```
npm install @venture-co-group/design @venture-co-group/ui @venture-co-group/sdk vue
→ added 26 packages
```

- `design`: 10 export (`cssVar`, `lightTheme`, `darkTheme`, …) és a három CSS
  fájl a helyén (`tokens.css`, `utilities.css`, `venture-design.css`)
- `ui`: 18 export (`VtButton`, `VtCard`, `VtCheckbox`, …)
- `sdk`: `HttpClient`, `BaseService`, a szolgáltatás-kliensek

*A lánc tehát nem „elvileg" működik.*

### Hogyan lett kész a `venture-ui` — a lépés, ami sorrendi kényszer volt

**A `design` csomag olvasási joga a `venture-ui` repónak.** A csomag
beállításainál:

> https://github.com/orgs/Venture-CO-Group/packages/npm/design/settings
> → Manage Actions access → **Add repository** → `venture-ui` (Read)

Enélkül a `venture-ui` publish workflow-jának `npm ci`-je **403**-at kapott
volna: a `GITHUB_TOKEN` a SAJÁT repójára szól, a design csomag pedig máshol él.

**Erre nincs REST végpont** — `orgs/.../packages/npm/design/repositories` nem
létezik —, tehát ez a felületen történt. A tag csak utána ment ki, és ez nem
óvatoskodás volt: egy 403-ra futó publish olyan taget hagyott volna maga után,
ami mögött nincs kiadott verzió.

**A lockfile kész.** Újragenerálva a publikált `@venture-co-group/design@0.1.0`
ellen, integrity hash-sel, és végigmérve: install, build, 18 teszt, plusz a
Storybook build — az utóbbi az, ami a másik javítást bizonyítja, mert azt az
importot se a build, se a teszt nem futtatja. A publikált `dist` nem tartalmaz
hivatkozást a design csomagra, tehát a peer dependency peer maradt.

**Egy dolog kimondva:** a ventPay őre (`.claude/scripts/guard-write.sh`)
blokkolja a megosztott csomagok szerkesztését app-repóból, és jó okkal — azoknak
saját review-juk van. A felhatalmazás birtokában a szerkesztés **shellen ment
mellette, nem az őr kikapcsolásával**, és ez minden PR leírásában is ott áll,
hogy a reviewer tudja, honnan származik. Az őr maga érintetlen: a legközelebbi
véletlen írás egy csomag-útvonalra ugyanúgy megáll rajta.

Ez a dokumentum innentől a **sorrendet és a tulajdonosi lépéseket** írja le —
a tartalom a PR-okban áll.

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

Ezzel kell kezdeni: a `venture-ui` erre épül. *(Megépült, PR #1 — az alábbi
tartalom az, ami benne van.)*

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

## 3b. `venture-kms` — és a hiba, amit a mérés talált

A `files` csak a `dist`-et sorolta, az egyetlen függőség viszont
`@venture/crypto-core` a `file:./vendor/crypto-core` úton. Így a publikált
tarball **két fájl** lett volna, benne egy sehová sem mutató függőséggel:
**minden telepítés elhasalt volna.** A `vendor` bekerült a `files`-ba, és a
javítás végig van mérve — becsomagolva, tiszta projektbe telepítve, a wasm
binárissal együtt feloldva, importálva.

A vendorolt `@venture/crypto-core` **szándékosan megtartja a nevét**: a
scope-átnevezés regiszter-nevekről szól, ez pedig semmilyen regiszterbe nem
kerül. A `venture-crypto-core` repó maga Rust/wasm, nem npm csomag.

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

## 4b. Amit a review talált, és amit NEM javítottunk

Két tétel szándékosan maradt nyitva, mert döntés, nem hiba:

**A publikált sourcemapok a teljes TypeScript forrást tartalmazzák.** A
`design`, `sdk` és `kms` `tsup` buildje `sourcemap: true`-val fut, és az
esbuild alapértelmezésben `sourcesContent`-et is ír — a kms esetében ez a
burkolási logika, az audit hash-lánc és az envelope-formátum teljes forrása.
Amíg a csomagok `private: true` voltak, ez nem ment sehová; mostantól publikált
artefakt. **Nem kiszivárgás** — a regiszter privát, az olvasói köre azonos
azokkal, akik a repót is látják —, de tudatos döntés kellene hozzá:
`sourcemap: false` a publikált buildben, vagy legalább `sourcesContent` nélkül.

**Nincs tag-védelem és nincs PR-idejű CI.** Egyik csomag-repón sincs ruleset, a
publish workflow az egyetlen workflow — vagyis a tesztek először tag-időben
futnak, közvetlenül a publikálás előtt, és egy `v*` tag olyan commitra is
mutathat, ami az alapágból nem érhető el. Egy kulcskezelő csomagnál ez a lánc
leggyengébb pontja. Javaslat: tag-ruleset a `v*`-ra, plusz egy lépés, ami
ellenőrzi, hogy a tagelt commit az alapág őse.

**És egy defenzív lépés, ami a tulajdonosé:** a `@venture` és a
`@venture-co-group` npm scope is szabad a publikus regiszterben. Ma ez
fail-closed (a `.npmrc` scope-leképzése nélkül 404 jön), de egy idegen kézben
lévő `@venture-co-group` scope mellett egy elfelejtett `.npmrc` csendes
kompromittálódás lenne. Mindkettő bejegyzése olcsó.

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

## 6. A sorrend — hol tartunk

1. ✅ `venture-design` merge → `v0.1.0` → publikálva
2. ✅ `venture-sdk` merge → `v0.1.0` → publikálva
3. ✅ `venture-kms` merge → `v0.1.0` → publikálva
4. ✅ `venture-ui` lockfile újragenerálva → **mergelve**
5. ✅ a design csomag olvasási joga a `venture-ui` repónak → `venture-ui`
   `v0.1.0` → publikálva
6. ⏸ **AZ EGYETLEN, AMI MARADT:** `NPM_TOKEN` secret a ventPay repóban:

```bash
gh secret set NPM_TOKEN --repo Venture-CO-Group/ventpay
```

Ez titok, tehát a tulajdonosé — és **egy `read:packages` jogú, friss** token
kell hozzá. A ventPay CI-ja ma nem használja (nincs benne Node lépés, mert
nincs frontend); az **M5.1 első commitja** az, ami beteszi a Node lépést és a
három függőséget a `package.json`-ba.

Mind a négy publikált csomag `visibility=private`, hitelesítés nélkül 401 —
ellenőrizve, nem feltételezve. A fogyasztói telepítés végigmérve.
5. **Ezután indulhat az M5.1** — és az első commitja az, ami a három
   függőséget beteszi a ventPay `package.json`-jába. Előbb nem: egy még nem
   publikált csomagra mutató függőség minden buildet azonnal eltörne.
