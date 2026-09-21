---
paths: ["resources/js/**", "resources/css/**"]
---

# Frontend szabályok

- Vue 3 + TypeScript + Inertia. Kizárólag `@venture-co-group/design` tokenek és `@venture-co-group/ui` komponensek.
- **Hardcode-olt szín, spacing, font tilos.** Hiányzó komponenst **jelenteni** kell,
  nem lokálisan legyártani.
- Pénzt a frontend **nem számol**. Minden összeg a backendtől jön, formázva is.
- A money rail állapota az előfizetés tényleges állapotából származik, nem külön logikából.
- `prefers-reduced-motion` esetén statikus állapotjelző. Mozgás **soha nem hordoz
  kizárólagos információt**.
- Titok soha nem olvasható vissza az admin felületen, csak cserélhető.
- Lokalizáció Vue I18n-nel, lazy-loaded csomagokkal. A bizonylat nyelve a **vevő** nyelve.
