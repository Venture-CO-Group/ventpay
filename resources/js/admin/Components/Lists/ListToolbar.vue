<script setup lang="ts">
// The filter bar, the saved views and the export of one list (U5). Everything
// here moves the URL or asks the server; nothing is computed or stored locally.
import { router, usePage } from '@inertiajs/vue3'
import {
  VtBanner,
  VtButton,
  VtFilterBar,
  VtSavedViews,
  type VtFilter,
  type VtFilterField,
  type VtFilterOperator,
} from '@venture-co-group/ui'
import { computed } from 'vue'
import { useI18n } from 'vue-i18n'
import type { ListFilters, ListKind, SavedView } from '../../Composables/lists'
import { useListExport } from '../../Composables/useListExport'
import { barToFilters, filtersToBar, useListNavigation, writeHeaders } from '../../Composables/useListNavigation'

const props = defineProps<{
  kind: ListKind
  path: string
  filters: ListFilters
  filterFields: string[]
  views: SavedView[]
  activeViewId: string | null
}>()

const { t } = useI18n()
const navigation = useListNavigation(props.path, props.kind)
const exporter = useListExport(props.path)

const fields = computed<VtFilterField[]>(() => props.filterFields.map((key) => ({ key, label: t(`lists.field.${key}`) })))
const operators = computed<VtFilterOperator[]>(() => [{ key: 'is', label: t('lists.operator.is') }])
const bar = computed<VtFilter[]>(() => filtersToBar(props.filters, props.kind))

const barLabels = computed(() => ({
  addFilter: t('lists.addFilter'),
  clearAll: t('lists.clearAll'),
  remove: t('lists.removeFilter'),
  operator: t('lists.operatorLabel'),
  value: t('lists.valueLabel'),
  filters: t('lists.filters'),
}))

const viewLabels = computed(() => ({
  title: t('lists.views.title'),
  saveCurrent: t('lists.views.saveCurrent'),
  namePlaceholder: t('lists.views.namePlaceholder'),
  save: t('lists.views.save'),
  cancel: t('lists.views.cancel'),
  rename: t('lists.views.rename'),
  delete: t('lists.views.delete'),
  empty: t('lists.views.empty'),
}))

// A refused view (taken name, the limit) or a filter the list did not accept
// comes back as validation errors on the redirect.
const errors = computed(() => (usePage().props.errors ?? {}) as Record<string, string>)
const viewError = computed(() => {
  const code = errors.value.name
  return code === 'taken' || code === 'limit' ? t(`lists.views.error.${code}`) : null
})
const filterError = computed(() => props.filterFields.concat(['state', 'status', 'open']).some((key) => errors.value[key] !== undefined))

const write = { preserveScroll: true }

function save(name: string): void {
  router.post('/admin/views', { list: props.kind, name, params: props.filters }, { ...write, headers: writeHeaders(), only: ['views', 'activeViewId', 'errors'] })
}

function rename(id: string, name: string): void {
  router.patch(`/admin/views/${id}`, { name }, { ...write, headers: writeHeaders(), only: ['views', 'activeViewId', 'errors'] })
}

function remove(id: string): void {
  router.delete(`/admin/views/${id}`, { ...write, headers: writeHeaders(), only: ['views', 'activeViewId', 'errors'] })
}

function select(id: string): void {
  const view = props.views.find((v) => v.id === id)
  if (view) navigation.selectView(view)
}
</script>

<template>
  <section class="ltb" :aria-label="t('lists.toolbar')">
    <VtBanner v-if="filterError" tone="warning" role="status">{{ t('lists.invalid') }}</VtBanner>

    <div class="ltb__row">
      <VtFilterBar
        class="ltb__bar"
        :model-value="bar"
        :fields="fields"
        :operators="operators"
        :labels="barLabels"
        @update:model-value="navigation.applyFilters(barToFilters($event, kind, filters))"
      />

      <div class="ltb__export">
        <VtButton variant="secondary" size="sm" :loading="exporter.state.value === 'working'" @click="exporter.start(filters)">
          {{ t('lists.export.csv') }}
        </VtButton>
        <!-- XLSX is not offered: it needs a spreadsheet library the project does not have yet. -->
        <p v-if="exporter.state.value === 'working'" class="ltb__status" role="status">{{ t('lists.export.preparing') }}</p>
        <VtButton v-else-if="exporter.state.value === 'ready' && exporter.download.value" as="a" variant="ghost" size="sm" icon="download" :href="exporter.download.value" download>
          {{ t('lists.export.download') }}
        </VtButton>
        <VtBanner v-else-if="exporter.state.value === 'failed'" tone="danger" role="alert">{{ t('lists.export.failed') }}</VtBanner>
      </div>
    </div>

    <VtSavedViews
      :views="views"
      :active-id="activeViewId"
      :labels="viewLabels"
      @select="select"
      @save="save"
      @rename="rename"
      @delete="remove"
    />
    <VtBanner v-if="viewError" tone="danger" role="alert">{{ viewError }}</VtBanner>
  </section>
</template>

<style scoped>
.ltb {
  display: flex;
  flex-direction: column;
  gap: var(--vt-space-3);
}

.ltb__row {
  display: flex;
  flex-wrap: wrap;
  gap: var(--vt-space-3);
  align-items: flex-start;
  justify-content: space-between;
}

.ltb__bar {
  flex: 1 1 auto;
  min-inline-size: 0;
}

.ltb__export {
  display: flex;
  flex-direction: column;
  gap: var(--vt-space-1);
  align-items: flex-end;
}

.ltb__status {
  margin: 0;
  color: var(--vt-text-tertiary);
  font: var(--vt-type-caption);
}
</style>
