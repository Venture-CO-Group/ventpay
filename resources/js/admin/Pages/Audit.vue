<script setup lang="ts">
import { Head, Link } from '@inertiajs/vue3'
import { VtGlassPanel } from '@venture-co-group/ui'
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

function moreHref(): string {
  const filter = props.filter
    ? `&resourceType=${encodeURIComponent(props.filter.resourceType)}&resourceId=${encodeURIComponent(props.filter.resourceId)}`
    : ''

  return `/admin/audit?cursor=${props.nextCursor}${filter}`
}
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

      <p v-if="!entries.length" class="audit__empty">{{ t('audit.none') }}</p>

      <ol v-else class="audit__list">
        <li v-for="entry in entries" :key="entry.id">
          <VtGlassPanel class="audit__entry">
            <div class="audit__head">
              <span class="audit__action">{{ entry.action }}</span>
              <time class="audit__at" :datetime="entry.at">{{ entry.at }}</time>
            </div>

            <p class="audit__who">
              {{ t(`audit.actor.${entry.actorType}`, { id: entry.actorId ?? '—' }) }}
              <span v-if="entry.actorCountry"> · {{ entry.actorCountry }}</span>
            </p>

            <p class="audit__what">
              {{ entry.resourceType }}
              <Link v-if="entry.resourceId" :href="historyOf(entry)" class="audit__link audit__code">
                {{ entry.resourceId }}
              </Link>
            </p>

            <dl v-if="entry.changes" class="audit__changes">
              <div v-for="(value, field) in entry.changes" :key="field" class="audit__change">
                <dt class="audit__code">{{ field }}</dt>
                <dd class="audit__code audit__value">{{ show(value) }}</dd>
              </div>
            </dl>

            <dl v-if="Object.keys(entry.refs).length" class="audit__changes">
              <div v-for="(text, key) in entry.refs" :key="key" class="audit__change">
                <dt class="audit__code">{{ refLabel(key) }}</dt>
                <dd class="audit__value">{{ text ?? t('audit.reasonDeleted') }}</dd>
              </div>
            </dl>

            <p v-if="entry.traceId" class="audit__trace audit__code">{{ t('audit.trace', { id: entry.traceId }) }}</p>
          </VtGlassPanel>
        </li>
      </ol>

      <Link v-if="nextCursor" :href="moreHref()" class="audit__more">{{ t('audit.older') }}</Link>
    </template>
  </AdminLayout>
</template>

<style scoped>
.audit__title {
  margin: 0 0 var(--vt-space-5);
  font-family: var(--vt-font-display);
  font-size: var(--vt-fs-h2);
  font-weight: var(--vt-weight-semibold);
}

.audit__filter {
  display: flex;
  flex-wrap: wrap;
  gap: var(--vt-space-3);
  margin-block-end: var(--vt-space-4);
  color: var(--vt-text-subtle);
}

.audit__list {
  display: flex;
  flex-direction: column;
  gap: var(--vt-space-3);
  margin: 0;
  padding: 0;
  list-style: none;
}

.audit__entry {
  display: flex;
  flex-direction: column;
  gap: var(--vt-space-2);
  padding: var(--vt-space-4);
}

.audit__head {
  display: flex;
  flex-wrap: wrap;
  justify-content: space-between;
  gap: var(--vt-space-3);
}

.audit__action {
  font-weight: var(--vt-weight-semibold);
}

.audit__at,
.audit__who,
.audit__what,
.audit__trace {
  margin: 0;
  color: var(--vt-text-subtle);
  font-size: var(--vt-fs-body-sm);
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

.audit__link,
.audit__more {
  color: var(--vt-accent);
}

.audit__more {
  display: inline-block;
  margin-block-start: var(--vt-space-5);
}

.audit__empty {
  color: var(--vt-text-subtle);
}
</style>
