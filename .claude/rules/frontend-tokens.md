---
paths: ["resources/**/*.vue", "resources/**/*.ts", "resources/**/*.css", "**/*.vue"]
---

# Frontend — design tokenek

- Beégetett szín, spacing, font **tilos**. Minden `@venture-co-group/design` tokenből jön.
- Új komponens előtt keress `@venture-co-group/ui`-ban. Ha hiányzik, jelentsd — ne gyárts csendben lokális párhuzamost.
- `@venture-co-group/design` és `@venture-co-group/ui` app-repóból nem szerkeszthető.
- Arculat: dark premium "liquid glass", accent `#5B7CFF`, háttér `#070A10` / `#0A0D13`,
  Space Grotesk (display), Inter (body), JetBrains Mono (kód/adat), 8pt rács.
  A glow-line az app saját variánsával jelenik meg. Ezek tokenként hivatkozandók, nem literálként.
- `<script setup lang="ts">`, tipizált props és emits, `any` nincs.
- Minden felhasználónak látszó szöveg i18n-en át megy.
- `npm run typecheck` zöld nélkül nincs kész — a type hiba piros teszt.
