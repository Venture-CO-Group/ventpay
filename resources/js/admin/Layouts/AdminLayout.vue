<script setup lang="ts">
// The admin shell — the family AppShell (Unified UI v2, Figma "11 · ventPay",
// rule 1): a 248 px VtSidebar (ventPay, the tenant in view and its switch, the
// screens in their groups, the signed-in member) and a 60 px VtTopbar
// (breadcrumb, ⌘K, the test/live world, the bell, language, account menu)
// under the `app/pay` glow line. Below 1024 px the sidebar is a drawer. The
// world in view tops every screen (ADR 0004 §7): the design system's banner
// for test, a danger bar while real money moves.
//
// EVERY VALUE IS A TOKEN, or a calc() of tokens. Not one colour, spacing step
// or font is written here as a literal, and a contract test fails the build
// if one appears.
import { Link, router, usePage } from '@inertiajs/vue3'
import { computed, nextTick, provide, ref } from 'vue'
import { useI18n } from 'vue-i18n'
import { VtAppShell, VtAvatar, VtBadge, VtDropdown, VtDropdownItem, VtIcon, VtModeBanner, VtNavGroup, VtNavItem, VtSidebar, VtToast, VtTopbar, useToast, type VtIconName } from '@venture-co-group/ui'
import ShellCommandPalette from '../Components/Shell/ShellCommandPalette.vue'
import ShellNotificationBell from '../Components/Shell/ShellNotificationBell.vue'
import { notificationText } from '../Composables/notificationText'
import { UNREAD_ALARMS } from '../Composables/unreadAlarms'
import { useNotifications, type RaisedNotification, type RealtimeConfig } from '../Composables/useNotifications'

type Identity = { name?: string | null; email?: string | null; isOwner?: boolean; isAdmin?: boolean } | null
type Shell = {
  version: string
  mode: 'live' | 'test'
  paymentsLive: boolean
  tenant: { id: string; slug: string } | null
  tenants: { id: string; slug: string; offboarded: boolean }[]
  palette: { go: { key: string; href: string }[]; actions: { key: string }[] }
  // M7.2: where the bell may open a socket; null while Reverb is off (the bell polls).
  realtime: RealtimeConfig | null
} | null

const { t, te, locale } = useI18n()
const page = usePage()

const identity = computed(() => page.props.identity as Identity)
const shell = computed(() => page.props.shell as Shell)
const current = computed(() => page.url.split('?')[0] ?? '/admin')

// Sign-out and the tenant switch are plain form POSTs, so they carry the token themselves.
const csrfToken = document.querySelector<HTMLMetaElement>('meta[name="csrf-token"]')?.content ?? ''

// ADR 0003: the wizard's item disappears with its switch off, and for a role
// below `admin` that would only ever meet a 403 on it.
const wizardReachable = computed(() => page.props.wizardEnabled === true && identity.value?.isAdmin === true)

type Item = { key: string; href: string; icon: VtIconName; visible?: () => boolean }
type Group = { key: 'customers' | 'money' | 'configure' | 'platform'; items: Item[] }

// Home, then the screens grouped the way a person works them (Figma order):
// who the customers are, where the money is, how the system is configured,
// and the owner's platform view. Screens the Figma frame does not show sit at
// the end of their group, never removed.
const home: Item = { key: 'dashboard', href: '/admin', icon: 'home' }
const groups: Group[] = [
  {
    key: 'customers',
    items: [
      { key: 'customers', href: '/admin/customers', icon: 'users' },
      { key: 'subscriptions', href: '/admin/subscriptions', icon: 'repeat' },
      { key: 'tokens', href: '/admin/tokens', icon: 'coins' },
    ],
  },
  {
    key: 'money',
    items: [
      { key: 'payments', href: '/admin/payments', icon: 'card' },
      { key: 'documents', href: '/admin/documents', icon: 'file' },
      { key: 'dunning', href: '/admin/dunning', icon: 'refresh' },
      { key: 'ledger', href: '/admin/ledger', icon: 'book' },
      // M7.10: the accounting report (trial balance, VAT, fiscal documents, close).
      { key: 'reports', href: '/admin/reports', icon: 'file' },
      // Connect V6a: the merchants and the guests' payments to them, read-only.
      { key: 'merchants', href: '/admin/merchants', icon: 'briefcase' },
      { key: 'merchantPayments', href: '/admin/merchant-payments', icon: 'wallet' },
    ],
  },
  {
    key: 'configure',
    items: [
      { key: 'catalog', href: '/admin/catalog', icon: 'tag' },
      // M7.5 (ADR 0009): save offers and the cancellation statistics.
      { key: 'retention', href: '/admin/retention', icon: 'activity' },
      { key: 'connectors', href: '/admin/connectors', icon: 'plug' },
      { key: 'audit', href: '/admin/audit', icon: 'history' },
      { key: 'integrations', href: '/admin/integrations', icon: 'link', visible: () => wizardReachable.value },
      { key: 'customerNotifications', href: '/admin/customer-notifications', icon: 'mail', visible: () => identity.value?.isAdmin === true },
      // UI v2 U9: the member mirror (admin) and the per-role money limits (owner).
      { key: 'members', href: '/admin/members', icon: 'user-check', visible: () => identity.value?.isAdmin === true },
      // The ventPay operator team, in ventSSO (HUMAN-QUEUE #126): admin and owner.
      { key: 'team', href: '/admin/team', icon: 'building', visible: () => identity.value?.isAdmin === true },
      { key: 'roleLimits', href: '/admin/settings/role-limits', icon: 'sliders', visible: () => identity.value?.isOwner === true },
      { key: 'developer', href: '/admin/developer', icon: 'code' },
    ],
  },
  {
    key: 'platform',
    items: [{ key: 'platform', href: '/admin/platform', icon: 'building', visible: () => identity.value?.isOwner === true }],
  },
]

const itemsOf = (group: Group): Item[] => group.items.filter((item) => item.visible?.() ?? true)

// The dashboard owns `/admin` exactly; every other screen owns its subtree
// (a customer's page lights up "Customers").
const itemActive = (item: Item): boolean =>
  item.href === '/admin' ? current.value === '/admin' : current.value === item.href || current.value.startsWith(`${item.href}/`)

const role = computed(() => {
  if (identity.value?.isOwner) return t('shell.role.owner')
  if (identity.value?.isAdmin) return t('shell.role.admin')

  return t('shell.role.member')
})

// The command palette and the bell (U3).
const paletteOpen = ref(false)
const modeForm = ref<HTMLFormElement | null>(null)
const modeTarget = ref<'test' | 'live'>('live')
const { toast } = useToast()

// A notification that arrives by socket (M7.2): one toast in the shared queue
// (the words from our own catalogue — the broadcast carries only the kind),
// and, on the dashboard, a partial reload of the figures an alarm can move.
// The bell's list and counter refresh in the composable. Nothing here
// calculates anything: every figure is read again from the server.
function onRaised(raised: RaisedNotification): void {
  const text = notificationText(raised.kind, t, te)
  toast({ title: text.title, description: text.body, variant: 'warning', duration: 8000 })

  if (current.value === '/admin') {
    router.reload({ only: ['dunning', 'fx'] })
  }
}

const { notifications, unread, refresh: refreshNotifications, markRead, markAllRead } = useNotifications(
  () => shell.value !== null,
  { realtime: () => shell.value?.realtime ?? null, onRaised },
)

provide(UNREAD_ALARMS, unread)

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
function chooseLocale(code: (typeof locales)[number]): void {
  openMenu.value = null

  if (code === locale.value) return

  const secure = window.location.protocol === 'https:' ? '; Secure' : ''
  document.cookie = `ventpay_locale=${code}; Path=/; Max-Age=31536000; SameSite=Lax${secure}`
  window.location.reload()
}

const visibleGroups = computed(() => groups.map((group) => ({ ...group, items: itemsOf(group) })).filter((group) => group.items.length > 0))

/** Breadcrumb: ventPay / the screen in view. */
const crumbPage = computed(() => {
  const all = [home, ...groups.flatMap((group) => itemsOf(group))]
  const item = all.find(itemActive)

  return item ? t(`nav.${item.key}`) : ''
})

// The account menu: "Administrator settings" (the platform view for the owner,
// the audit trail for an administrator), sign-out, the build.
const settingsHref = computed(() => {
  if (identity.value?.isOwner) return '/admin/platform'
  if (identity.value?.isAdmin) return '/admin/audit'

  return null
})

const logoutForm = ref<HTMLFormElement | null>(null)

// The tenant switch: the existing POST /admin/tenant, from the sidebar's workspace menu.
const tenantForm = ref<HTMLFormElement | null>(null)
const tenantTarget = ref('')

function switchTenant(id: string): void {
  if (id === shell.value?.tenant?.id) return
  tenantTarget.value = id
  void nextTick(() => tenantForm.value?.requestSubmit())
}

function switchMode(world: 'test' | 'live'): void {
  if (world === shell.value?.mode) return
  modeTarget.value = world
  void nextTick(() => modeForm.value?.requestSubmit())
}

// One top-bar menu open at a time.
const openMenu = ref<'locale' | 'user' | null>(null)
function setMenu(menu: 'locale' | 'user', open: boolean): void {
  openMenu.value = open ? menu : openMenu.value === menu ? null : openMenu.value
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

</script>

<template>
  <VtAppShell app="pay" :main-label="crumbPage || t('shell.home')" main-id="admin-main" :skip-label="t('shell.skip')" data-testid="shell">
    <template #sidebar>
      <VtSidebar
        app="pay"
        :app-subtitle="t('shell.tagline')"
        :workspace="shell && shell.tenants.length > 0 ? (shell.tenant?.slug ?? t('shell.noTenant')) : undefined"
        :workspace-plan="shell ? t('shell.tenantPlan', { mode: t(`shell.mode.${shell.mode}Short`) }) : undefined"
        :workspace-menu-label="tenantLabel"
        :workspace-button-attrs="{ 'data-testid': 'tenant-switch' }"
        :user-name="identity?.name ?? identity?.email ?? undefined"
        :user-role="identity ? role : undefined"
        :sign-out-label="t('shell.signOut')"
        :nav-label="t('shell.navigation')"
        data-testid="sidebar"
        @signout="logoutForm?.requestSubmit()"
      >
        <template v-if="shell && shell.tenants.length > 0" #workspace-menu>
          <VtDropdownItem
            v-for="tenant in shell.tenants"
            :key="tenant.id"
            role="menuitemradio"
            :checked="shell.tenant?.id === tenant.id"
            :description="tenant.offboarded ? t('shell.offboarded') : undefined"
            :data-testid="`tenant-${tenant.slug}`"
            @select="switchTenant(tenant.id)"
          >
            {{ tenant.slug }}
          </VtDropdownItem>
        </template>

        <VtNavItem :as="Link" :href="home.href" :icon="home.icon" :label="t(`nav.${home.key}`)" :active="itemActive(home)" :data-testid="`nav-${home.key}`" />
        <VtNavGroup v-for="group in visibleGroups" :key="group.key" :label="t(`shell.group.${group.key}`)" :default-open="true" :data-testid="`group-${group.key}`">
          <VtNavItem
            v-for="item in group.items"
            :key="item.key"
            :as="Link"
            :href="item.href"
            :icon="item.icon"
            :label="t(`nav.${item.key}`)"
            :active="itemActive(item)"
            :data-testid="`nav-${item.key}`"
          />
        </VtNavGroup>
        <!-- The hidden POSTs the menus submit: here, not in <main>. -->
        <form v-if="identity" ref="logoutForm" method="post" action="/auth/logout" hidden>
          <input type="hidden" name="_token" :value="csrfToken" />
        </form>
        <form ref="tenantForm" method="post" action="/admin/tenant" hidden>
          <input type="hidden" name="_token" :value="csrfToken" />
          <input type="hidden" name="tenant" :value="tenantTarget" />
        </form>
        <form ref="modeForm" method="post" action="/admin/mode" hidden>
          <input type="hidden" name="_token" :value="csrfToken" />
          <input type="hidden" name="mode" :value="modeTarget" />
        </form>
      </VtSidebar>
    </template>

    <template #topbar>
      <VtTopbar
        section="ventPay"
        :page="crumbPage"
        :search-placeholder="t('shell.searchHint')"
        :locale="locale.toUpperCase()"
        :locale-menu-label="localeLabel"
        :locale-menu-open="openMenu === 'locale'"
        :locale-button-attrs="{ 'data-testid': 'locale-switch' }"
        :user-name="identity?.name ?? identity?.email ?? undefined"
        :user-menu-label="t('shell.userMenu')"
        :user-menu-open="openMenu === 'user'"
        :avatar-button-attrs="{ 'data-testid': 'user-menu' }"
        :menu-label="t('shell.menu')"
        data-testid="topbar"
        @search="paletteOpen = true"
        @update:locale-menu-open="setMenu('locale', $event)"
        @update:user-menu-open="setMenu('user', $event)"
      >
        <template v-if="!shell" #search><span hidden></span></template>
        <template #actions>
          <!-- The world in view, and its switch: the existing POST /admin/mode. -->
          <VtDropdown v-if="shell" align="end" mode="menu" :label="modeLabel">
            <template #trigger="trigger">
              <button type="button" class="mode" v-bind="trigger" :title="modeHint" data-testid="mode-switch">
                <VtBadge :tone="shell.mode === 'live' ? 'danger' : 'warning'" data-testid="mode">{{ t(shell.mode === 'live' ? 'shell.modeLiveBadge' : 'shell.modeTestBadge') }}</VtBadge>
              </button>
            </template>
            <VtDropdownItem
              v-for="world in (['test', 'live'] as const)"
              :key="world"
              role="menuitemradio"
              :checked="shell.mode === world"
              :data-testid="`mode-${world}`"
              @select="switchMode(world)"
            >
              {{ t(`shell.mode.${world}`) }}
            </VtDropdownItem>
          </VtDropdown>
          <div v-if="shell" data-testid="notification-bell">
            <ShellNotificationBell :notifications="notifications" @open="refreshNotifications" @mark-read="markRead" @mark-all-read="markAllRead" />
          </div>
        </template>
        <template #locale-menu>
          <VtDropdownItem v-for="code in locales" :key="code" role="menuitemradio" :checked="code === locale" :lang="code" :data-testid="`locale-${code}`" @select="chooseLocale(code)">
            <template #icon><code class="code">{{ code.toUpperCase() }}</code></template>
            {{ t(`shell.locale.${code}`) }}
          </VtDropdownItem>
        </template>
        <template #user-menu>
          <div class="usermenu" data-testid="user-menu-panel">
            <div class="usermenu__head">
              <VtAvatar :name="identity?.name ?? identity?.email ?? ''" size="lg" aria-hidden="true" />
              <div class="usermenu__who">
                <strong>{{ identity?.name ?? identity?.email }}</strong>
                <span class="usermenu__meta">{{ [identity?.name ? identity?.email : null, role].filter(Boolean).join(' · ') }}</span>
              </div>
            </div>
            <VtDropdownItem v-if="settingsHref" :as="Link" :href="settingsHref" role="menuitem" data-testid="menu-settings">
              <template #icon><VtIcon name="sliders" :size="16" /></template>
              {{ t('shell.settings') }}
            </VtDropdownItem>
            <VtDropdownItem role="menuitem" :description="t('shell.signOutDesc')" data-testid="menu-sign-out" @select="logoutForm?.requestSubmit()">
              <template #icon><VtIcon name="logout" :size="16" /></template>
              {{ t('shell.signOut') }}
            </VtDropdownItem>
            <p v-if="shell" class="usermenu__version">ventPay <code>{{ shell.version }}</code></p>
          </div>
        </template>
      </VtTopbar>
    </template>

    <!-- The world in view, across the top of every screen (ADR 0004 §7). -->
    <VtModeBanner v-if="shell?.mode === 'test'" mode="test" :label="t('shell.modeBanner')" data-testid="mode-banner">
      <template #action>
        <form method="post" action="/admin/mode" class="banner-form">
          <input type="hidden" name="_token" :value="csrfToken" />
          <input type="hidden" name="mode" value="live" />
          <button type="submit" class="banner-btn" data-testid="mode-banner-switch">{{ t('shell.modeBannerSwitch') }}</button>
        </form>
      </template>
    </VtModeBanner>
    <div v-else-if="shell?.mode === 'live' && shell.paymentsLive" class="livebar" aria-hidden="true" data-testid="live-bar"></div>

    <!-- The shared toast queue: live alarms (M7.2) land here. -->
    <VtToast v-if="shell" position="bottom-right" :close-label="t('notifications.closeToast')" data-testid="toast-queue" />

    <ShellCommandPalette v-if="shell" v-model:open="paletteOpen" :palette="shell.palette" :mode="shell.mode" @action="onPaletteAction" />

    <!-- The page wrapper: `display: contents`, so the shell's gap reaches the page's blocks. -->
    <div class="pay-page"><slot /></div>
  </VtAppShell>
</template>

<style scoped>
.pay-page {
  display: contents;
}

.pay-page > :deep(*) {
  flex-shrink: 0;
}

/* While real money moves: a danger bar across the very top of every screen. */
.livebar {
  position: fixed;
  inset: 0 0 auto;
  z-index: calc(var(--vt-z-sticky) + 1);
  block-size: calc(var(--vt-space-1) / 2);
  background: var(--vt-status-danger);
}

.mode {
  display: inline-flex;
  padding: 0;
  border: 0;
  border-radius: var(--vt-radius-full);
  background: none;
  cursor: pointer;
}

.mode:focus-visible,
.banner-btn:focus-visible {
  outline: calc(var(--vt-space-1) / 2) solid var(--vt-accent);
  outline-offset: calc(var(--vt-space-1) / 2);
}

.banner-form {
  margin: 0;
}

.banner-btn {
  padding: 0;
  border: 0;
  background: transparent;
  color: inherit;
  font: inherit;
  text-decoration: underline;
  cursor: pointer;
}

.code {
  color: var(--vt-text-secondary);
  font: var(--vt-type-mono-s);
}

.usermenu {
  display: flex;
  flex-direction: column;
  min-width: calc(var(--vt-space-12) * 5);
}

.usermenu__head {
  display: flex;
  align-items: center;
  gap: var(--vt-space-3);
  margin-bottom: var(--vt-space-1);
  padding: var(--vt-space-3);
  border-bottom: thin solid var(--vt-border-subtle);
}

.usermenu__who {
  display: flex;
  flex-direction: column;
  min-width: 0;
  font: var(--vt-type-body-s-medium);
}

.usermenu__meta {
  overflow-wrap: anywhere;
  color: var(--vt-text-secondary);
  font: var(--vt-type-caption);
}

.usermenu__version {
  margin: var(--vt-space-1) 0 0;
  padding: var(--vt-space-2) var(--vt-space-3) var(--vt-space-1);
  border-top: thin solid var(--vt-border-subtle);
  color: var(--vt-text-tertiary);
  font: var(--vt-type-caption);
}
</style>
