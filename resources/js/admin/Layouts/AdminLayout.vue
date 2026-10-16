<script setup lang="ts">
// The admin shell, in the family's shape (ventSec, ventMail): a sticky glass
// top bar — no sidebar. Brand on the left, the screens in four dropdown
// groups, then the tenant in view, test/live, language and the avatar menu
// on the right. A thin red bar tops the page while payments are live. Below
// the compact breakpoint the groups fold into one menu behind a button.
//
// EVERY VALUE IS A TOKEN, or a calc() of tokens. Not one colour, spacing step
// or font is written here as a literal, and a contract test fails the build
// if one appears.
import { Link, router, usePage } from '@inertiajs/vue3'
import { computed, nextTick, onBeforeUnmount, onMounted, ref, watch } from 'vue'
import { useI18n } from 'vue-i18n'
import { VtMenu, VtModeBanner, type VtMenuItem } from '@venture-co-group/ui'
import ShellCommandPalette from '../Components/Shell/ShellCommandPalette.vue'
import ShellMenu from '../Components/Shell/ShellMenu.vue'
import ShellNotificationBell from '../Components/Shell/ShellNotificationBell.vue'
import { useNotifications } from '../Composables/useNotifications'

type Identity = { name?: string | null; email?: string | null; isOwner?: boolean; isAdmin?: boolean } | null
type Shell = {
  version: string
  mode: 'live' | 'test'
  paymentsLive: boolean
  tenant: { id: string; slug: string } | null
  tenants: { id: string; slug: string; offboarded: boolean }[]
  palette: { go: { key: string; href: string }[]; actions: { key: string }[] }
} | null

const { t, locale } = useI18n()
const page = usePage()

const identity = computed(() => page.props.identity as Identity)
const shell = computed(() => page.props.shell as Shell)
const current = computed(() => page.url.split('?')[0] ?? '/admin')

// Sign-out and the tenant switch are plain form POSTs, so they carry the token themselves.
const csrfToken = document.querySelector<HTMLMetaElement>('meta[name="csrf-token"]')?.content ?? ''

// ADR 0003: the wizard's item disappears with its switch off, and for a role
// below `admin` that would only ever meet a 403 on it.
const wizardReachable = computed(() => page.props.wizardEnabled === true && identity.value?.isAdmin === true)

type Item = { key: string; href: string; visible?: () => boolean }
type Group = { key: 'overview' | 'customers' | 'money' | 'setup'; items: Item[] }

// The eleven screens of specifikáció 20.1, grouped the way a person works
// them: what to look at, who the customers are, where the money is, and how
// the system is set up. The platform view is the owner's alone.
const groups: Group[] = [
  {
    key: 'overview',
    items: [
      { key: 'dashboard', href: '/admin' },
    ],
  },
  {
    key: 'customers',
    items: [
      { key: 'subscriptions', href: '/admin/subscriptions' },
      { key: 'customers', href: '/admin/customers' },
    ],
  },
  {
    key: 'money',
    items: [
      { key: 'documents', href: '/admin/documents' },
      { key: 'payments', href: '/admin/payments' },
      { key: 'dunning', href: '/admin/dunning' },
      { key: 'ledger', href: '/admin/ledger' },
      { key: 'tokens', href: '/admin/tokens' },
    ],
  },
  {
    key: 'setup',
    items: [
      { key: 'catalog', href: '/admin/catalog' },
      { key: 'connectors', href: '/admin/connectors' },
      { key: 'integrations', href: '/admin/integrations', visible: () => wizardReachable.value },
      { key: 'customerNotifications', href: '/admin/customer-notifications', visible: () => identity.value?.isAdmin === true },
      // UI v2 U9: the member mirror (admin) and the per-role money limits (owner).
      { key: 'members', href: '/admin/members', visible: () => identity.value?.isAdmin === true },
      { key: 'roleLimits', href: '/admin/settings/role-limits', visible: () => identity.value?.isOwner === true },
      { key: 'audit', href: '/admin/audit' },
      { key: 'developer', href: '/admin/developer' },
    ],
  },
]

const itemsOf = (group: Group): Item[] => group.items.filter((item) => item.visible?.() ?? true)

// The dashboard owns `/admin` exactly; every other screen owns its subtree
// (a customer's page lights up "Customers").
const itemActive = (item: Item): boolean =>
  item.href === '/admin' ? current.value === '/admin' : current.value === item.href || current.value.startsWith(`${item.href}/`)

const groupActive = (group: Group): boolean => itemsOf(group).some(itemActive)

const initials = computed(() => {
  const source = identity.value?.name ?? identity.value?.email?.split('@')[0] ?? ''
  const parts = source.split(/[\s._-]+/).filter((part) => part !== '')
  const letters = parts.length >= 2 ? `${parts[0]?.[0] ?? ''}${parts[parts.length - 1]?.[0] ?? ''}` : (parts[0] ?? '').slice(0, 2)

  return letters === '' ? '?' : letters.toUpperCase()
})

const role = computed(() => {
  if (identity.value?.isOwner) return t('shell.role.owner')
  if (identity.value?.isAdmin) return t('shell.role.admin')

  return t('shell.role.member')
})

// The profile menu (VtMenu). "Administrator settings" is where the screens
// that used to sit in the bar for the owner live now: the platform view for
// the owner, the audit trail for an administrator; nothing for lower roles.
const settingsHref = computed(() => {
  if (identity.value?.isOwner) return '/admin/platform'
  if (identity.value?.isAdmin) return '/admin/audit'

  return null
})

const profileItems = computed<VtMenuItem[]>(() => {
  const who = identity.value
  const items: VtMenuItem[] = [
    {
      key: 'who',
      label: who?.name ?? who?.email ?? '',
      description: [who?.name ? who.email : null, role.value].filter(Boolean).join(' · '),
      disabled: true,
    },
  ]

  if (settingsHref.value) items.push({ key: 'settings', label: t('shell.settings'), href: settingsHref.value })

  items.push({ key: 'logout', label: t('shell.signOut'), description: t('shell.signOutDesc'), danger: true })

  if (shell.value) items.push({ key: 'version', label: `ventPay ${shell.value.version}`, disabled: true })

  return items
})

const logoutForm = ref<HTMLFormElement | null>(null)

function onProfileSelect(item: VtMenuItem): void {
  if (item.key === 'logout') logoutForm.value?.requestSubmit()
}

// The command palette and the bell (U3).
const paletteOpen = ref(false)
const modeForm = ref<HTMLFormElement | null>(null)
const modeTarget = ref<'test' | 'live'>('live')
const { notifications, refresh: refreshNotifications, markRead, markAllRead } = useNotifications(
  () => shell.value !== null,
)

function onPaletteAction(key: string): void {
  if (key === 'markAllRead') {
    void markAllRead()
  } else if (key === 'switchMode' && shell.value) {
    modeTarget.value = shell.value.mode === 'test' ? 'live' : 'test'
    void nextTick(() => modeForm.value?.requestSubmit())
  }
}

const locales = ['hu', 'en'] as const

// The choice goes to the server (SetRequestLocale reads the cookie), so the
// page's language, the server's money formatting and its messages all
// follow it — a reload, not a client-side swap that would leave <html lang>
// and every server-written string behind.
function chooseLocale(code: (typeof locales)[number], close: (returnFocus?: boolean) => void): void {
  close(true)

  if (code === locale.value) return

  const secure = window.location.protocol === 'https:' ? '; Secure' : ''
  document.cookie = `ventpay_locale=${code}; Path=/; Max-Age=31536000; SameSite=Lax${secure}`
  window.location.reload()
}

const modeLabel = computed(() => `${t('shell.mode.label')}: ${t(`shell.mode.${shell.value?.mode ?? 'test'}`)}`)
// The world in view against the switch (ADR 0004 §10): the live world before
// payments are live is empty and read-only, and the hint says so.
const modeHint = computed(() => {
  if (!shell.value) return ''
  if (shell.value.mode === 'live' && !shell.value.paymentsLive) return t('shell.mode.liveReadOnlyHint')
  return t(`shell.mode.${shell.value.mode}Hint`)
})

const tenantLabel = computed(() => `${t('shell.tenant')}: ${shell.value?.tenant?.slug ?? t('shell.noTenant')}`)
const localeLabel = computed(() => `${t('shell.language')}: ${t(`shell.locale.${locale.value}`)}`)

// The phone menu: a landmark, Esc closes it, focus enters it and comes back,
// and any navigation closes it — what the desktop menus already do.
const mobileOpen = ref(false)
const burger = ref<HTMLButtonElement | null>(null)
const mobileMenu = ref<HTMLElement | null>(null)

watch(mobileOpen, async (open) => {
  if (!open) return

  await nextTick()
  mobileMenu.value?.querySelector<HTMLElement>('a')?.focus()
})

function closeMobile(returnFocus = false): void {
  mobileOpen.value = false

  if (returnFocus) void nextTick(() => burger.value?.focus())
}

let stopNavigate: (() => void) | undefined

onMounted(() => {
  stopNavigate = router.on('navigate', () => closeMobile())
})

onBeforeUnmount(() => stopNavigate?.())
</script>

<template>
  <div class="shell">
    <a class="shell__skip" href="#admin-main">{{ t('shell.skip') }}</a>
    <!-- The world in view, across the top of every screen (ADR 0004 §7):
         the design system's banner while looking at test, a red bar while
         real money moves. Switching is the existing POST /admin/mode. -->
    <VtModeBanner v-if="shell?.mode === 'test'" mode="test" :label="t('shell.modeBanner')" class="shell__banner" data-testid="mode-banner">
      <template #action>
        <form method="post" action="/admin/mode" class="shell__bannerform">
          <input type="hidden" name="_token" :value="csrfToken" />
          <input type="hidden" name="mode" value="live" />
          <button type="submit" class="shell__bannerbtn" data-testid="mode-banner-switch">{{ t('shell.modeBannerSwitch') }}</button>
        </form>
      </template>
    </VtModeBanner>
    <div v-else-if="shell?.mode === 'live' && shell.paymentsLive" class="shell__modebar shell__modebar--live" aria-hidden="true"></div>

    <form ref="modeForm" method="post" action="/admin/mode" hidden>
      <input type="hidden" name="_token" :value="csrfToken" />
      <input type="hidden" name="mode" :value="modeTarget" />
    </form>

    <header class="topbar">
      <div class="topbar__row">
        <button
          ref="burger"
          type="button"
          class="topbar__burger"
          :aria-label="t('shell.menu')"
          :aria-expanded="mobileOpen"
          aria-controls="admin-mobile-menu"
          @click="mobileOpen = !mobileOpen"
        >
          <span aria-hidden="true">☰</span>
        </button>

        <Link href="/admin" class="brand" :aria-label="t('shell.home')">
          <span class="brand__mark" aria-hidden="true">vP</span>
          <span class="brand__text">
            <b>ventPay</b>
            <small>{{ t('shell.tagline') }}</small>
          </span>
        </Link>

        <nav class="topbar__groups" :aria-label="t('shell.navigation')">
          <ShellMenu
            v-for="group in groups"
            :id="group.key"
            :key="group.key"
            :class="{ 'group--active': groupActive(group) }"
            :testid="`group-${group.key}`"
          >
            <template #trigger>
              <span class="group__label">{{ t(`shell.group.${group.key}`) }}</span>
              <span class="caret" aria-hidden="true">▾</span>
            </template>
            <template #default="{ close }">
              <Link
                v-for="item in itemsOf(group)"
                :key="item.key"
                :href="item.href"
                class="item"
                :class="{ 'item--on': itemActive(item) }"
                role="menuitem"
                :aria-current="itemActive(item) ? 'page' : undefined"
                :data-testid="`nav-${item.key}`"
                @click="close()"
              >
                <span class="item__title">{{ t(`nav.${item.key}`) }}</span>
                <span class="item__desc">{{ t(`shell.desc.${item.key}`) }}</span>
              </Link>
            </template>
          </ShellMenu>
        </nav>

        <span class="topbar__spacer"></span>

        <button
          v-if="shell"
          type="button"
          class="topbar__search"
          :aria-label="t('shell.searchHint')"
          :title="t('shell.searchHint')"
          data-testid="open-palette"
          @click="paletteOpen = true"
        >
          <span aria-hidden="true">⌕</span>
          <span class="topbar__searchtext">{{ t('shell.search') }}</span>
          <kbd class="topbar__kbd" aria-hidden="true">⌘K</kbd>
        </button>

        <div v-if="shell" class="topbar__bell" data-testid="notification-bell">
          <ShellNotificationBell
            :notifications="notifications"
            @open="refreshNotifications"
            @mark-read="markRead"
            @mark-all-read="markAllRead"
          />
        </div>

        <ShellMenu v-if="shell" id="mode" align="end" :label="modeLabel" testid="mode-switch">
          <template #trigger>
            <span
              class="mode"
              :class="shell.mode === 'live' ? 'mode--live' : 'mode--test'"
              :title="modeHint"
              data-testid="mode"
            >
              <span class="mode__long">{{ t(`shell.mode.${shell.mode}`) }}</span>
              <span class="mode__short" aria-hidden="true">{{ t(`shell.mode.${shell.mode}Short`) }}</span>
            </span>
          </template>
          <template #default>
            <form v-for="world in (['test', 'live'] as const)" :key="world" method="post" action="/admin/mode">
              <input type="hidden" name="_token" :value="csrfToken" />
              <input type="hidden" name="mode" :value="world" />
              <button
                type="submit"
                class="item item--row"
                :class="{ 'item--on': shell.mode === world }"
                role="menuitemradio"
                :aria-checked="shell.mode === world"
                :data-testid="`mode-${world}`"
              >
                <span class="item__title">{{ t(`shell.mode.${world}`) }}</span>
                <span v-if="shell.mode === world" class="item__tag" aria-hidden="true">✓</span>
              </button>
            </form>
          </template>
        </ShellMenu>

        <ShellMenu v-if="shell && shell.tenants.length > 0" id="tenant" align="end" :label="tenantLabel" testid="tenant-switch">
          <template #trigger>
            <span class="tenant">
              <span class="tenant__label">{{ t('shell.tenant') }}</span>
              <span class="tenant__slug">{{ shell.tenant?.slug ?? t('shell.noTenant') }}</span>
              <span class="caret" aria-hidden="true">▾</span>
            </span>
          </template>
          <template #default>
            <form v-for="tenant in shell.tenants" :key="tenant.id" method="post" action="/admin/tenant">
              <input type="hidden" name="_token" :value="csrfToken" />
              <input type="hidden" name="tenant" :value="tenant.id" />
              <button
                type="submit"
                class="item item--row"
                :class="{ 'item--on': shell.tenant?.id === tenant.id }"
                role="menuitemradio"
                :aria-checked="shell.tenant?.id === tenant.id"
              >
                <span class="item__title">{{ tenant.slug }}</span>
                <span v-if="tenant.offboarded" class="item__tag">{{ t('shell.offboarded') }}</span>
                <span v-else-if="shell.tenant?.id === tenant.id" class="item__tag" aria-hidden="true">✓</span>
              </button>
            </form>
          </template>
        </ShellMenu>

        <ShellMenu id="locale" align="end" :label="localeLabel" testid="locale-switch">
          <template #trigger>
            <span class="lang">{{ locale.toUpperCase() }}</span>
          </template>
          <template #default="{ close }">
            <button
              v-for="code in locales"
              :key="code"
              type="button"
              class="item item--row"
              role="menuitemradio"
              :aria-checked="code === locale"
              :lang="code"
              @click="chooseLocale(code, close)"
            >
              <span class="item__title">{{ t(`shell.locale.${code}`) }}</span>
              <span class="item__tag" aria-hidden="true">{{ code === locale ? '✓' : '' }}</span>
            </button>
          </template>
        </ShellMenu>

        <VtMenu v-if="identity" :items="profileItems" align="end" :label="t('shell.userMenu')" @select="onProfileSelect">
          <template #trigger="slot">
            <button v-bind="slot" type="button" class="avatar" data-testid="user-menu">{{ initials }}</button>
          </template>
        </VtMenu>
        <form v-if="identity" ref="logoutForm" method="post" action="/auth/logout" hidden>
          <input type="hidden" name="_token" :value="csrfToken" />
        </form>
      </div>

      <nav
        v-if="mobileOpen"
        id="admin-mobile-menu"
        ref="mobileMenu"
        class="mobile"
        :aria-label="t('shell.navigation')"
        @keydown.esc="closeMobile(true)"
      >
        <template v-for="group in groups" :key="group.key">
          <p class="mobile__group">{{ t(`shell.group.${group.key}`) }}</p>
          <Link
            v-for="item in itemsOf(group)"
            :key="item.key"
            :href="item.href"
            class="mobile__item"
            :class="{ 'item--on': itemActive(item) }"
            :aria-current="itemActive(item) ? 'page' : undefined"
            @click="mobileOpen = false"
          >
            {{ t(`nav.${item.key}`) }}
          </Link>
        </template>
      </nav>

      <div class="topbar__glow" aria-hidden="true"></div>
    </header>

    <ShellCommandPalette
      v-if="shell"
      v-model:open="paletteOpen"
      :palette="shell.palette"
      :mode="shell.mode"
      @action="onPaletteAction"
    />

    <main id="admin-main" class="shell__main" tabindex="-1">
      <slot />
    </main>
  </div>
</template>

<style scoped>
.shell {
  min-block-size: 100vh;
  background: var(--vt-bg-base);
  color: var(--vt-text-primary);
  font-family: var(--vt-font-body);
  font-size: var(--vt-type-body-m-size);
}

.shell__skip {
  position: absolute;
  inset-block-start: var(--vt-space-4);
  inset-inline-start: var(--vt-space-4);
  z-index: var(--vt-z-toast);
  padding: var(--vt-space-2) var(--vt-space-3);
  border-radius: var(--vt-radius-sm);
  background: var(--vt-bg-raised);
  color: var(--vt-text-primary);
  clip-path: inset(50%);
}

.shell__skip:focus-visible {
  clip-path: none;
}

/* The world in view: the design system's banner for test (below); while real
   money moves, a danger-coloured bar across the very top of every screen. */
.shell__modebar {
  position: fixed;
  inset: 0 0 auto;
  z-index: calc(var(--vt-z-sticky) + 1);
  block-size: calc(var(--vt-space-1) / 2);
}

.shell__modebar--live {
  background: var(--vt-status-danger);
}

.shell__bannerform {
  margin: 0;
}

.shell__bannerbtn {
  padding: 0;
  border: 0;
  background: transparent;
  color: inherit;
  font: inherit;
  text-decoration: underline;
  cursor: pointer;
}

.shell__bannerbtn:focus-visible,
.topbar__search:focus-visible,
.avatar:focus-visible {
  outline: calc(var(--vt-space-1) / 2) solid var(--vt-accent);
  outline-offset: calc(var(--vt-space-1) / 2);
}

.topbar__search {
  display: inline-flex;
  align-items: center;
  gap: var(--vt-space-2);
  padding: var(--vt-space-1) var(--vt-space-3);
  border: thin solid var(--vt-border-strong);
  border-radius: var(--vt-radius-full);
  background: var(--vt-surface-1);
  color: var(--vt-text-secondary);
  font: inherit;
  cursor: pointer;
}

.topbar__search:hover {
  color: var(--vt-text-primary);
}

.topbar__kbd {
  color: var(--vt-text-tertiary);
  font-family: var(--vt-font-mono);
  font-size: var(--vt-type-caption-size);
}

.topbar__bell {
  display: flex;
  align-items: center;
}

.topbar {
  position: sticky;
  inset-block-start: 0;
  z-index: var(--vt-z-sticky);
  background: var(--vt-surface-1);
  backdrop-filter: blur(var(--vt-blur-md));
  -webkit-backdrop-filter: blur(var(--vt-blur-md));
}

.topbar__row {
  display: flex;
  align-items: center;
  gap: var(--vt-space-1);
  block-size: var(--vt-space-12);
  padding: 0 var(--vt-space-4);
}

/* The app's glow line under the bar — the family's bottom edge. */
.topbar__glow {
  block-size: calc(var(--vt-space-1) / 4);
  background: linear-gradient(
    90deg,
    transparent,
    var(--vt-color-cyan-400),
    var(--vt-accent),
    var(--vt-color-violet-500),
    transparent
  );
  opacity: 0.6;
}

.topbar__spacer {
  flex: 1;
}

.topbar__groups {
  display: contents;
}

.topbar__burger {
  display: none;
  place-items: center;
  inline-size: calc(var(--vt-space-8) + var(--vt-space-1));
  block-size: calc(var(--vt-space-8) + var(--vt-space-1));
  border: thin solid var(--vt-border-strong);
  border-radius: var(--vt-radius-md);
  background: transparent;
  color: var(--vt-text-primary);
  cursor: pointer;
}

.brand {
  display: flex;
  align-items: center;
  gap: calc(var(--vt-space-1) * 2.5);
  margin-inline-end: calc(var(--vt-space-1) * 3.5);
  color: var(--vt-text-primary);
  text-decoration: none;
  text-wrap: nowrap;
}

.brand__mark {
  display: grid;
  place-items: center;
  inline-size: var(--vt-space-8);
  block-size: var(--vt-space-8);
  border-radius: var(--vt-radius-md);
  background: linear-gradient(135deg, var(--vt-color-accent-500), var(--vt-color-violet-600));
  color: var(--vt-text-on-accent);
  font-family: var(--vt-font-display);
  font-size: var(--vt-type-caption-size);
  font-weight: var(--vt-weight-bold);
}

.brand__text b {
  display: block;
  font-family: var(--vt-font-display);
  font-size: var(--vt-type-body-m-size);
  font-weight: var(--vt-weight-bold);
  letter-spacing: -0.02em;
}

.brand__text small {
  display: block;
  color: var(--vt-text-tertiary);
  font-family: var(--vt-font-mono);
  font-size: var(--vt-type-caption-size);
  font-weight: var(--vt-weight-medium);
  letter-spacing: var(--vt-type-overline-tracking);
  text-transform: uppercase;
}

.group__label {
  font-weight: var(--vt-weight-medium);
}

.caret {
  font-size: var(--vt-type-caption-size);
  opacity: 0.7;
}

/* The group holding the current screen: brighter, with the glow underline. */
.group--active :deep(.menu__trigger) {
  position: relative;
  color: var(--vt-text-primary);
}

.group--active :deep(.menu__trigger)::after {
  content: '';
  position: absolute;
  inset-inline: var(--vt-space-3);
  inset-block-end: calc(var(--vt-space-2) * -1);
  block-size: calc(var(--vt-space-1) / 2);
  border-radius: var(--vt-radius-full);
  background: linear-gradient(90deg, var(--vt-color-cyan-400), var(--vt-accent), var(--vt-color-violet-500));
}

.item {
  display: grid;
  gap: calc(var(--vt-space-1) / 2);
  inline-size: 100%;
  padding: calc(var(--vt-space-1) * 2.25) calc(var(--vt-space-1) * 2.5);
  border: 0;
  border-radius: var(--vt-radius-md);
  background: transparent;
  color: var(--vt-text-primary);
  font: inherit;
  text-align: start;
  text-decoration: none;
  cursor: pointer;
}

.item--row {
  grid-template-columns: 1fr auto;
  align-items: center;
}

.item:hover,
.item:focus-visible {
  background: var(--vt-surface-1);
  outline: none;
}

.item--on {
  background: var(--vt-surface-1);
  box-shadow: inset calc(var(--vt-space-1) / 2) 0 0 var(--vt-accent);
}

.item__title {
  font-weight: var(--vt-weight-medium);
}

.item__desc {
  color: var(--vt-text-tertiary);
  font-size: var(--vt-type-caption-size);
}

.item__tag {
  color: var(--vt-text-tertiary);
  font-family: var(--vt-font-mono);
  font-size: var(--vt-type-caption-size);
  font-weight: var(--vt-weight-medium);
}

.mode {
  padding: var(--vt-space-1) calc(var(--vt-space-1) * 2.5);
  border-radius: var(--vt-radius-full);
  font-family: var(--vt-font-mono);
  font-size: var(--vt-type-caption-size);
  font-weight: var(--vt-weight-semibold);
  letter-spacing: 0.04em;
  text-transform: uppercase;
  text-wrap: nowrap;
}

.mode__short {
  display: none;
}

.mode--test {
  border: thin solid var(--vt-status-warning);
  background: var(--vt-surface-1);
  color: var(--vt-status-warning);
}

.mode--live {
  border: thin solid var(--vt-status-danger);
  background: var(--vt-surface-1);
  color: var(--vt-status-danger);
}

.tenant {
  display: flex;
  align-items: baseline;
  gap: var(--vt-space-2);
}

.tenant__label {
  color: var(--vt-text-tertiary);
  font-size: var(--vt-type-caption-size);
}

.tenant__slug {
  color: var(--vt-text-primary);
  font-family: var(--vt-font-mono);
  font-size: var(--vt-type-body-m-size);
  font-weight: var(--vt-weight-medium);
}

.lang {
  color: var(--vt-text-secondary);
  font-family: var(--vt-font-mono);
  font-size: var(--vt-type-caption-size);
  font-weight: var(--vt-weight-medium);
}

.avatar {
  padding: 0;
  border: 0;
  cursor: pointer;
  display: grid;
  place-items: center;
  inline-size: var(--vt-space-8);
  block-size: var(--vt-space-8);
  border-radius: var(--vt-radius-full);
  background: linear-gradient(135deg, var(--vt-color-accent-700), var(--vt-color-violet-700));
  color: var(--vt-text-on-accent);
  font-family: var(--vt-font-display);
  font-size: var(--vt-type-caption-size);
  font-weight: var(--vt-weight-semibold);
}

.who {
  display: grid;
  gap: calc(var(--vt-space-1) / 2);
  padding: calc(var(--vt-space-1) * 2.5) var(--vt-space-3) var(--vt-space-3);
  margin-block-end: calc(var(--vt-space-1) * 1.5);
  border-block-end: thin solid var(--vt-border);
}

.who span {
  color: var(--vt-text-tertiary);
  font-size: var(--vt-type-caption-size);
}

.version {
  display: flex;
  justify-content: space-between;
  padding: var(--vt-space-2) var(--vt-space-3) var(--vt-space-1);
  margin-block-start: calc(var(--vt-space-1) * 1.5);
  border-block-start: thin solid var(--vt-border);
  color: var(--vt-text-tertiary);
  font-family: var(--vt-font-mono);
  font-size: var(--vt-type-caption-size);
  font-weight: var(--vt-weight-regular);
}

.mobile {
  display: grid;
  gap: var(--vt-space-1);
  padding: var(--vt-space-2) var(--vt-space-4) var(--vt-space-4);
  border-block-start: thin solid var(--vt-border);
}

.mobile__group {
  margin: var(--vt-space-3) 0 var(--vt-space-1);
  color: var(--vt-text-tertiary);
  font-family: var(--vt-font-mono);
  font-size: var(--vt-type-caption-size);
  font-weight: var(--vt-weight-semibold);
  letter-spacing: var(--vt-type-overline-tracking);
  text-transform: uppercase;
}

.mobile__item {
  padding: calc(var(--vt-space-1) * 2.5) var(--vt-space-2);
  border-radius: var(--vt-radius-md);
  color: var(--vt-text-primary);
  text-decoration: none;
}

.shell__main {
  box-sizing: border-box;
  inline-size: 100%;
  max-inline-size: calc(calc(var(--vt-space-8) * 4) * 10);
  margin-inline: auto;
  padding: var(--vt-space-5) var(--vt-space-4) var(--vt-space-12);
  outline: none;
}

/*
 * One title size for every screen, the family's: each page used to set its
 * own h1 to the second heading step, which read as a poster next to the bar.
 */
.shell__main :deep(h1) {
  font-size: var(--vt-type-display-m-size);
  letter-spacing: -0.02em;
}

/* The groups fold into one menu before the bar runs out of room. */
@media (max-width: 68rem) {
  .topbar__row {
    padding: 0 var(--vt-space-4);
  }

  .topbar__groups,
  .tenant__label,
  .brand__text small {
    display: none;
  }

  .topbar__burger {
    display: grid;
  }
}

/* A phone: the brand keeps its mark; everything else stays, closer together. */
@media (max-width: 40rem) {
  .brand__text,
  .caret,
  .topbar__searchtext,
  .topbar__kbd {
    display: none;
  }

  /* The short word on screen; the long one stays for a screen reader. */
  .mode__short {
    display: inline;
  }

  .mode__long {
    position: absolute;
    clip-path: inset(50%);
    inline-size: calc(var(--vt-space-1) / 4);
    block-size: calc(var(--vt-space-1) / 4);
    overflow: hidden;
  }

  .topbar__row {
    gap: var(--vt-space-1);
    padding: 0 var(--vt-space-3);
  }

  .shell__main {
    padding-inline: var(--vt-space-4);
  }
}

@media (min-width: 68.0625rem) {
  .mobile {
    display: none;
  }
}
</style>
