<script setup lang="ts">
import { computed, ref } from 'vue'
import { Head, Link, router } from '@inertiajs/vue3'
import { VtDataTable, VtFilterBar, VtGlassPanel, VtTimeline } from '@venture-co-group/ui'
import type { VtDataColumn, VtFilter, VtFilterField, VtTimelineEvent } from '@venture-co-group/ui'
import { useI18n } from 'vue-i18n'
import AdminLayout from '../Layouts/AdminLayout.vue'

type Entry = {
  id: string
  at: string
  actorType: string
  actorId: string | null
  actorCountry: string | null
  action: string
  resourceType: string
  resourceId: string | null
  // As recorded, already redacted on the server. Shown, never interpreted:
  // an `amount_minor` here is the record's integer, not a figure to format.
  changes: Record<string, unknown> | null
  traceId: string | null
  // A sibling of `changes`, not part of it (HUMAN-QUEUE #72, #95 c;
  // coordinator SHOULD 4): one key per `*_ref` field `changes` carries
  // (`reason_ref`, `requested_by_ref`, `read_by_ref`, …), each mapped to the
  // text `Reasons::findMany()` still has for it — or null once it has been
  // pruned. Empty when the entry carries no `*_ref` field at all.
  refs: Record<string, string | null>
}

// Labelled, not shown by their raw field name: `reason_ref` reads as
// "Reason", `requested_by_ref`/`read_by_ref` as "who asked" — an unknown key
// (a future `*_ref` this screen has not been told about yet) falls back to
// itself rather than disappearing.
const REF_LABEL_KEYS: Record<string, string> = {
  reason_ref: 'audit.reason',
  requested_by_ref: 'audit.requestedBy',
  read_by_ref: 'audit.readBy',
}

const props = defineProps<{
  tenant: string | null
  filter?: { resourceType: string; resourceId: string } | null
  filters?: { actor: string | null; action: string | null; resource: string | null }
  entries: Entry[]
  nextCursor?: string | null
}>()

const { t } = useI18n()

// Displayed as text, not evaluated or rendered as markup: a value in an audit
// diff was written by whoever changed the record, and `{{ }}` escapes it.
function show(value: unknown): string {
  return typeof value === 'string' ? value : JSON.stringify(value)
}

function refLabel(key: string): string {
  const i18nKey = REF_LABEL_KEYS[key]

  return i18nKey ? t(i18nKey) : key
}

function historyOf(entry: Entry): string {
  return `/admin/audit?resourceType=${encodeURIComponent(entry.resourceType)}&resourceId=${encodeURIComponent(entry.resourceId ?? '')}`
}

// The filters live in the URL, so a page of results can be linked and the
// back button works. Text typed here only ever travels as a query value.
const FILTER_KEYS = ['actor', 'action', 'resource'] as const
type FilterKey = (typeof FILTER_KEYS)[number]

const fields = computed<VtFilterField[]>(() => FILTER_KEYS.map((key) => ({ key, label: t(`audit.filter.${key}`) })))
const operators = computed(() => [{ key: 'is', label: t('audit.filter.is') }])

const active = computed<VtFilter[]>(() =>
  FILTER_KEYS.flatMap((key) => {
    const value = props.filters?.[key]

    return value ? [{ field: key, operator: 'is', value }] : []
  }),
)

function queryOf(filters: VtFilter[], cursor?: string): Record<string, string> {
  const query: Record<string, string> = {}

  for (const filter of filters) {
    if (FILTER_KEYS.includes(filter.field as FilterKey) && filter.value !== '') query[filter.field] = filter.value
  }

  if (props.filter) {
    query.resourceType = props.filter.resourceType
    query.resourceId = props.filter.resourceId
  }

  if (cursor) query.cursor = cursor

  return query
}

function applyFilters(filters: VtFilter[]): void {
  router.get('/admin/audit', queryOf(filters), { preserveScroll: true })
}

const hasCursor = computed(() => new URLSearchParams(window.location.search).has('cursor'))

function older(): void {
  if (props.nextCursor) router.get('/admin/audit', queryOf(active.value, props.nextCursor))
}

function newer(): void {
  window.history.back()
}

type Row = Entry & Record<string, unknown> & { who: string; what: string }

const rows = computed<Row[]>(() =>
  props.entries.map((entry) => ({
    ...entry,
    who: t(`audit.actor.${entry.actorType}`, { id: entry.actorId ?? '—' }),
    what: entry.resourceId ? `${entry.resourceType} ${entry.resourceId}` : entry.resourceType,
  })),
)

const columns = computed<VtDataColumn<Row>[]>(() => [
  { key: 'at', label: t('audit.col.at'), mono: true },
  { key: 'action', label: t('audit.col.action'), mono: true },
  { key: 'who', label: t('audit.col.actor') },
  { key: 'what', label: t('audit.col.resource'), mono: true },
])

const opened = ref<string | null>(null)
const detail = computed(() => props.entries.find((entry) => entry.id === opened.value) ?? null)

function open(row: Row): void {
  opened.value = opened.value === row.id ? null : row.id
}

// One resource's history reads as a timeline: what happened to it, in order.
const timeline = computed<VtTimelineEvent[]>(() =>
  props.entries.map((entry) => ({
    id: entry.id,
    time: entry.at,
    datetime: entry.at,
    title: entry.action,
    description: t(`audit.actor.${entry.actorType}`, { id: entry.actorId ?? '—' }),
  })),
)
</script>

<template>
  <AdminLayout>
    <Head :title="t('nav.audit')" />

    <h1 class="audit__title">{{ t('nav.audit') }}</h1>

    <p v-if="!tenant" class="audit__empty">{{ t('dashboard.pickTenant') }}</p>

    <template v-else>
      <p v-if="filter" class="audit__filter">
        {{ t('audit.historyOf', { type: filter.resourceType, id: filter.resourceId }) }}
        <Link href="/admin/audit" class="audit__link">{{ t('audit.clear') }}</Link>
      </p>

      <VtFilterBar
        class="audit__bar"
        :model-value="active"
        :fields="fields"
        :operators="operators"
        :labels="{
          addFilter: t('audit.filter.add'),
          clearAll: t('audit.filter.clear'),
          remove: t('audit.filter.remove'),
          operator: t('audit.filter.operator'),
          value: t('audit.filter.value'),
          filters: t('audit.filter.label'),
        }"
        @update:model-value="applyFilters"
      />

      <VtTimeline v-if="filter && entries.length" class="audit__timeline" :events="timeline" :label="t('audit.timeline')" />

      <VtDataTable
        :columns="columns"
        :rows="rows"
        row-key="id"
        :caption="t('nav.audit')"
        clickable
        glass
        :has-next="Boolean(nextCursor)"
        :has-prev="hasCursor"
        :labels="{
          selectAll: t('table.selectAll'),
          selectRow: t('table.selectRow'),
          previous: t('audit.newer'),
          next: t('audit.older'),
          loading: t('table.loading'),
          empty: t('audit.none'),
          pagination: t('table.pagination'),
        }"
        @row-click="open"
        @next="older"
        @prev="newer"
      >
        <template #empty>
          <p class="audit__empty">{{ t('audit.none') }}</p>
        </template>
      </VtDataTable>

      <VtGlassPanel v-if="detail" class="audit__detail">
        <p class="audit__trace audit__code">
          <Link v-if="detail.resourceId" :href="historyOf(detail)" class="audit__link">{{ t('audit.historyLink') }}</Link>
          <span v-if="detail.actorCountry"> · {{ detail.actorCountry }}</span>
        </p>

        <dl v-if="detail.changes" class="audit__changes">
          <div v-for="(value, field) in detail.changes" :key="field" class="audit__change">
            <dt class="audit__code">{{ field }}</dt>
            <dd class="audit__code audit__value">{{ show(value) }}</dd>
          </div>
        </dl>

        <dl v-if="Object.keys(detail.refs).length" class="audit__changes">
          <div v-for="(text, key) in detail.refs" :key="key" class="audit__change">
            <dt class="audit__code">{{ refLabel(key) }}</dt>
            <dd class="audit__value">{{ text ?? t('audit.reasonDeleted') }}</dd>
          </div>
        </dl>

        <p v-if="detail.traceId" class="audit__trace audit__code">{{ t('audit.trace', { id: detail.traceId }) }}</p>
      </VtGlassPanel>
    </template>
  </AdminLayout>
</template>

<style scoped>
.audit__title {
  margin: 0 0 var(--vt-space-5);
  font-family: var(--vt-font-display);
  font-size: var(--vt-type-display-l-size);
  font-weight: var(--vt-weight-semibold);
}

.audit__filter {
  display: flex;
  flex-wrap: wrap;
  gap: var(--vt-space-3);
  margin-block-end: var(--vt-space-4);
  color: var(--vt-text-tertiary);
}

.audit__bar,
.audit__timeline {
  margin-block-end: var(--vt-space-4);
}

.audit__detail {
  display: flex;
  flex-direction: column;
  gap: var(--vt-space-2);
  margin-block-start: var(--vt-space-4);
  padding: var(--vt-space-4);
}

.audit__trace {
  margin: 0;
  color: var(--vt-text-tertiary);
  font-size: var(--vt-type-body-m-size);
}

.audit__code {
  font-family: var(--vt-font-mono);
  overflow-wrap: anywhere;
}

.audit__changes {
  display: flex;
  flex-direction: column;
  gap: var(--vt-space-1);
  margin: 0;
}

.audit__change {
  display: grid;
  grid-template-columns: minmax(0, 1fr) minmax(0, 3fr);
  gap: var(--vt-space-3);
}

.audit__value {
  margin: 0;
}

.audit__link {
  color: var(--vt-accent);
}

.audit__empty {
  color: var(--vt-text-tertiary);
}
</style>
