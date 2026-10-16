<script setup lang="ts">
import { computed, reactive, ref } from 'vue'
import { Head, Link, router, usePage } from '@inertiajs/vue3'
import { VtBadge, VtDataTable, VtGlassPanel, VtStatusButton } from '@venture-co-group/ui'
import type { VtDataColumn } from '@venture-co-group/ui'
import { useI18n } from 'vue-i18n'
import AdminLayout from '../Layouts/AdminLayout.vue'

type Tab = 'requests' | 'deliveries' | 'events'

// Every row arrives redacted and formatted by the server; nothing here is
// computed, and bodies are shown as text, never interpreted.
type Item = {
  id: string
  at: string
  [key: string]: unknown
}

const props = defineProps<{
  tenant: string | null
  tab: Tab
  filter?: string | null
  items?: Item[]
  nextCursor?: string | null
  replayed?: boolean
}>()

const { t } = useI18n()
const page = usePage()

const TABS: Tab[] = ['requests', 'deliveries', 'events']
const FILTERS: Record<Tab, string[]> = {
  requests: ['2xx', '4xx', '5xx'],
  deliveries: ['pending', 'delivered', 'dead_lettered'],
  events: ['pending', 'processed', 'ignored', 'failed', 'held'],
}

const isOwner = computed(() => Boolean((page.props.identity as { isOwner?: boolean } | null | undefined)?.isOwner))
const rows = computed(() => props.items ?? [])

const columns = computed<VtDataColumn<Item>[]>(() => {
  if (props.tab === 'requests') {
    return [
      { key: 'at', label: t('developer.col.at'), mono: true },
      { key: 'method', label: t('developer.col.method'), mono: true },
      { key: 'path', label: t('developer.col.path'), mono: true },
      { key: 'status', label: t('developer.col.status'), mono: true, align: 'right' },
      { key: 'latencyMs', label: t('developer.col.latency'), mono: true, align: 'right' },
      { key: 'idempotencyKey', label: t('developer.col.key'), mono: true },
      { key: 'requestId', label: t('developer.col.requestId'), mono: true },
    ]
  }

  if (props.tab === 'deliveries') {
    return [
      { key: 'at', label: t('developer.col.at'), mono: true },
      { key: 'eventName', label: t('developer.col.event'), mono: true },
      { key: 'status', label: t('developer.col.state') },
      { key: 'attempts', label: t('developer.col.attempts'), align: 'right', mono: true },
      { key: 'failure', label: t('developer.col.failure'), mono: true },
      { key: 'id', label: t('developer.col.action') },
    ]
  }

  return [
    { key: 'at', label: t('developer.col.at'), mono: true },
    { key: 'type', label: t('developer.col.event'), mono: true },
    { key: 'objectReference', label: t('developer.col.object'), mono: true },
    { key: 'state', label: t('developer.col.state') },
    { key: 'attempts', label: t('developer.col.attempts'), align: 'right', mono: true },
  ]
})

function tabHref(tab: Tab): string {
  return `/admin/developer?tab=${tab}`
}

function filterHref(value: string | null): string {
  return value ? `/admin/developer?tab=${props.tab}&filter=${encodeURIComponent(value)}` : tabHref(props.tab)
}

const hasCursor = computed(() => new URLSearchParams(window.location.search).has('cursor'))

function older(): void {
  if (!props.nextCursor) return
  const query: Record<string, string> = { tab: props.tab, cursor: props.nextCursor }
  if (props.filter) query.filter = props.filter
  router.get('/admin/developer', query)
}

function back(): void {
  window.history.back()
}

const opened = ref<string | null>(null)
const detail = computed(() => rows.value.find((row) => row.id === opened.value) ?? null)

function open(row: Item): void {
  opened.value = opened.value === row.id ? null : row.id
}

const text = (value: unknown): string => (typeof value === 'string' ? value : '')

// One Idempotency-Key per intention, kept across a retry of the same
// submission and renewed only once the write went through.
const keys = reactive<Record<string, string>>({})
const busy = ref<string | null>(null)
const replayError = computed(() => ((page.props.errors ?? {}) as Record<string, { replay?: string }>).replay?.replay ?? null)

function replay(id: string): void {
  keys[id] ??= crypto.randomUUID()
  busy.value = id
  router.post(`/admin/developer/deliveries/${id}/replay`, {}, {
    headers: { 'Idempotency-Key': keys[id] },
    errorBag: 'replay',
    preserveScroll: true,
    onSuccess: () => {
      keys[id] = crypto.randomUUID()
    },
    onFinish: () => {
      busy.value = null
    },
  })
}

function replayState(id: string): 'idle' | 'pending' {
  return busy.value === id ? 'pending' : 'idle'
}
</script>

<template>
  <AdminLayout>
    <Head :title="t('nav.developer')" />

    <h1 class="dev__title">{{ t('nav.developer') }}</h1>

    <p v-if="!tenant" class="dev__empty">{{ t('dashboard.pickTenant') }}</p>

    <template v-else>
      <nav class="dev__tabs" :aria-label="t('developer.tabs')">
        <Link
          v-for="name in TABS"
          :key="name"
          :href="tabHref(name)"
          class="dev__tab"
          :aria-current="name === tab ? 'page' : undefined"
        >
          {{ t(`developer.tab.${name}`) }}
        </Link>
      </nav>

      <p class="dev__hint">{{ t(`developer.hint.${tab}`) }}</p>

      <nav class="dev__filters" :aria-label="t('developer.filters')">
        <Link :href="filterHref(null)" class="dev__chip" :aria-current="!filter ? 'true' : undefined">{{ t('developer.all') }}</Link>
        <Link
          v-for="value in FILTERS[tab]"
          :key="value"
          :href="filterHref(value)"
          class="dev__chip"
          :aria-current="filter === value ? 'true' : undefined"
        >
          {{ t(`developer.filter.${value}`) }}
        </Link>
      </nav>

      <p v-if="replayed" class="dev__notice" role="status">{{ t('developer.replayed') }}</p>
      <p v-if="replayError" class="dev__error" role="alert">{{ t('developer.replayRefused') }}</p>

      <VtDataTable
        :columns="columns"
        :rows="rows"
        row-key="id"
        :caption="t(`developer.tab.${tab}`)"
        glass
        clickable
        :has-next="Boolean(nextCursor)"
        :has-prev="hasCursor"
        :labels="{
          selectAll: t('table.selectAll'),
          selectRow: t('table.selectRow'),
          previous: t('audit.newer'),
          next: t('audit.older'),
          loading: t('table.loading'),
          empty: t('developer.none'),
          pagination: t('table.pagination'),
        }"
        @row-click="open"
        @next="older"
        @prev="back"
      >
        <template #empty>
          <p class="dev__empty">{{ t('developer.none') }}</p>
        </template>

        <template #cell="{ row, column, value }">
          <template v-if="column.key === 'id' && tab === 'deliveries'">
            <VtStatusButton
              v-if="isOwner && row.replayable === true"
              :status="replayState(row.id)"
              :labels="{
                idle: t('developer.replay'),
                pending: t('developer.replaying'),
                success: t('developer.replayed'),
                error: t('developer.replayRefused'),
                disabled: t('developer.replay'),
              }"
              @click.stop="replay(row.id)"
            />
          </template>
          <template v-else-if="column.key === 'status' && tab === 'requests'">
            <VtBadge :tone="Number(value) >= 500 ? 'danger' : Number(value) >= 400 ? 'warning' : 'success'">{{ value }}</VtBadge>
          </template>
          <template v-else-if="column.key === 'state' || (column.key === 'status' && tab === 'deliveries')">
            <VtBadge :tone="value === 'processed' || value === 'delivered' ? 'success' : value === 'failed' || value === 'dead_lettered' ? 'danger' : 'neutral'">
              {{ t(`developer.state.${text(value)}`) }}
            </VtBadge>
            <VtBadge v-if="row.heldLive === true" tone="warning">{{ t('developer.heldLive') }}</VtBadge>
          </template>
          <template v-else>{{ value ?? '—' }}</template>
        </template>
      </VtDataTable>

      <VtGlassPanel v-if="detail" class="dev__detail">
        <template v-if="tab === 'requests'">
          <h2 class="dev__sub">{{ t('developer.request') }}</h2>
          <pre class="dev__body">{{ text(detail.requestBody) || t('developer.noBody') }}</pre>
          <h2 class="dev__sub">{{ t('developer.response') }}</h2>
          <pre class="dev__body">{{ text(detail.responseBody) || t('developer.noBody') }}</pre>
        </template>
        <template v-else-if="tab === 'events'">
          <h2 class="dev__sub">{{ t('developer.payload') }}</h2>
          <pre class="dev__body">{{ text(detail.payload) }}</pre>
        </template>
        <template v-else>
          <p class="dev__code">{{ t('developer.eventId', { id: text(detail.eventId) }) }}</p>
        </template>
      </VtGlassPanel>
    </template>
  </AdminLayout>
</template>

<style scoped>
.dev__title {
  margin: 0 0 var(--vt-space-5);
  font-family: var(--vt-font-display);
  font-size: var(--vt-type-display-l-size);
  font-weight: var(--vt-weight-semibold);
}

.dev__tabs,
.dev__filters {
  display: flex;
  flex-wrap: wrap;
  gap: var(--vt-space-3);
  margin-block-end: var(--vt-space-4);
}

.dev__tab,
.dev__chip {
  padding: var(--vt-space-2) var(--vt-space-3);
  border-radius: var(--vt-radius-md);
  color: var(--vt-text-tertiary);
  text-decoration: none;
}

.dev__tab:focus-visible,
.dev__chip:focus-visible {
  outline: var(--vt-space-1) solid var(--vt-accent);
  outline-offset: var(--vt-space-1);
}

.dev__tab[aria-current],
.dev__chip[aria-current] {
  color: var(--vt-accent);
  font-weight: var(--vt-weight-semibold);
}

.dev__hint,
.dev__empty {
  color: var(--vt-text-tertiary);
}

.dev__notice {
  color: var(--vt-status-success);
}

.dev__error {
  color: var(--vt-status-danger);
}

.dev__detail {
  display: flex;
  flex-direction: column;
  gap: var(--vt-space-2);
  margin-block-start: var(--vt-space-4);
  padding: var(--vt-space-4);
}

.dev__sub {
  margin: 0;
  font-size: var(--vt-type-body-m-size);
  font-weight: var(--vt-weight-semibold);
}

.dev__body,
.dev__code {
  margin: 0;
  font-family: var(--vt-font-mono);
  font-size: var(--vt-type-body-m-size);
  overflow-wrap: anywhere;
}
</style>
