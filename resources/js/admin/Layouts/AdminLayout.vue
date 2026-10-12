<script setup lang="ts">
import { Link, usePage } from '@inertiajs/vue3'
import { VtButton, VtGlassPanel } from '@venture-co-group/ui'
import { computed } from 'vue'
import { useI18n } from 'vue-i18n'

const { t } = useI18n()
const page = usePage()
// Sign-out is a plain form POST (ventSSO's end_session redirect follows it), so it carries the token itself.
const csrfToken = document.querySelector<HTMLMetaElement>('meta[name="csrf-token"]')?.content ?? ''

const identity = computed(
  () => page.props.identity as { name?: string; email?: string; isAdmin?: boolean } | null,
)
// ADR 0003 (owner decision, 2026-10-01): `WIZARD_ENABLED` off by default —
// the nav item disappears rather than linking to a 404, the same silence
// the route itself answers with (`RequireWizardEnabled`).
const wizardEnabled = computed(() => page.props.wizardEnabled === true)
// `admin.session:admin` is the wizard's own floor (owner satisfies it too,
// the usual hierarchy) — a readonly/finance/support identity sees no link
// that only ever answers 403 for them.
const wizardReachable = computed(() => wizardEnabled.value && identity.value?.isAdmin === true)

// The eleven screens of specifikáció 20.1, in the order the chapter lists
// them. The order is not decorative: it goes from what a person checks daily
// to what they open when something has gone wrong.
//
// Every entry is here from the start, including the ones whose screens do not
// exist yet — a navigation that grows as the screens land hides how much is
// missing, and the point of the list is that somebody can see it.
const screens = [
  { key: 'dashboard', href: '/admin', built: true },
  { key: 'subscriptions', href: '/admin/subscriptions', built: true },
  { key: 'customers', href: '/admin/customers', built: true },
  { key: 'catalog', href: '/admin/catalog', built: true },
  { key: 'documents', href: '/admin/documents', built: true },
  { key: 'payments', href: '/admin/payments', built: true },
  { key: 'dunning', href: '/admin/dunning', built: true },
  { key: 'ledger', href: '/admin/ledger', built: true },
  { key: 'tokens', href: '/admin/tokens', built: true },
  { key: 'connectors', href: '/admin/connectors', built: true },
  { key: 'audit', href: '/admin/audit', built: true },
  // Not among the eleven — ADR 0003's self-service wizard, entirely behind
  // `WIZARD_ENABLED`. Hidden outright when the switch is off (`wizardVisible`
  // below), not shown as a disabled placeholder: the other eleven ARE always
  // meant to exist and simply are not built yet, where this one is a
  // deliberate, reversible choice an environment makes — the two read
  // differently, so they look different here.
  { key: 'integrations', href: '/admin/integrations', built: true },
] as const

const wizardVisible = (key: string): boolean => key !== 'integrations' || wizardReachable.value

const current = computed(() => page.url.split('?')[0])
</script>

<template>
  <div class="admin">
    <VtGlassPanel as="nav" class="admin__nav" :aria-label="t('nav.dashboard')">
      <p class="admin__brand">ventPay</p>

      <ul class="admin__screens">
        <template v-for="screen in screens" :key="screen.key">
          <li v-if="wizardVisible(screen.key)">
            <Link
              v-if="screen.built"
              :href="screen.href"
              class="admin__screen"
              :aria-current="current === screen.href ? 'page' : undefined"
            >
              {{ t(`nav.${screen.key}`) }}
            </Link>
            <!--
              Not a link, and not hidden either. A disabled entry says the screen
              is planned and not here; removing it would make the interface look
              finished while nine elevenths of it is not.
            -->
            <span v-else class="admin__screen admin__screen--planned" aria-disabled="true">
              {{ t(`nav.${screen.key}`) }}
            </span>
          </li>
        </template>
      </ul>

      <form v-if="identity" class="admin__identity" method="post" action="/auth/logout">
        <span>{{ identity.name ?? identity.email }}</span>
        <input type="hidden" name="_token" :value="csrfToken" />
        <VtButton type="submit" variant="subtle" size="sm">{{ t('error.signOut') }}</VtButton>
      </form>
    </VtGlassPanel>

    <main class="admin__main">
      <slot />
    </main>
  </div>
</template>

<style scoped>
/*
 * EVERY VALUE IS A TOKEN. Not one colour, spacing step or font is written
 * here as a literal, and a contract test fails the build if one appears —
 * because the moment a screen owns a colour, the design system stops being
 * the design system and becomes a suggestion.
 */
.admin {
  display: grid;
  grid-template-columns: minmax(0, var(--vt-space-32)) minmax(0, 1fr);
  gap: var(--vt-space-6);
  min-block-size: 100vh;
  padding: var(--vt-space-6);
  background: var(--vt-bg);
  color: var(--vt-text);
  font-family: var(--vt-font-body);
}

.admin__nav {
  display: flex;
  flex-direction: column;
  gap: var(--vt-space-5);
  padding: var(--vt-space-5);
}

.admin__brand {
  margin: 0;
  font-size: var(--vt-fs-h5);
  font-weight: var(--vt-weight-semibold);
  letter-spacing: var(--vt-tracking-tight);
}

.admin__screens {
  display: flex;
  flex-direction: column;
  gap: var(--vt-space-1);
  margin: 0;
  padding: 0;
  list-style: none;
}

.admin__screen {
  display: block;
  padding: var(--vt-space-2) var(--vt-space-3);
  border-radius: var(--vt-radius-md);
  color: var(--vt-text-subtle);
  text-decoration: none;
}

.admin__screen[aria-current='page'] {
  background: var(--vt-surface);
  color: var(--vt-text);
}

.admin__screen--planned {
  color: var(--vt-text-muted);
  cursor: not-allowed;
}

.admin__identity {
  display: flex;
  flex-direction: column;
  gap: var(--vt-space-2);
  margin: auto 0 0;
  color: var(--vt-text-muted);
  font-size: var(--vt-fs-body-sm);
}

.admin__main {
  min-inline-size: 0;
}

/* The sidebar stops being a sidebar before it stops being usable. */
@media (max-width: 60rem) {
  .admin {
    grid-template-columns: minmax(0, 1fr);
  }
}
</style>
