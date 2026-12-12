<script setup lang="ts">
import { Head, Link, router } from '@inertiajs/vue3'
import { VtBadge, VtCard, VtChip, VtDataTable, VtEmptyState, VtPageHeader, type VtBadgeTone, type VtDataColumn } from '@venture-co-group/ui'
import { computed } from 'vue'
import { useI18n } from 'vue-i18n'
import AdminLayout from '../Layouts/AdminLayout.vue'
import ListDrawer from '../Components/Lists/ListDrawer.vue'
import ListOpenButton from '../Components/Lists/ListOpenButton.vue'
import ListToolbar from '../Components/Lists/ListToolbar.vue'
import type { ListExtras } from '../Composables/lists'
import { listHref, useListNavigation } from '../Composables/useListNavigation'

// Connect V6a: the tenant's merchants in the world in view. Read-only; no
// provider name or account id reaches this page. Requirements are counts.
type Status = 'not_started' | 'in_progress' | 'pending_verification' | 'active' | 'restricted' | 'rejected' | 'disconnected'
type Row = {
  id: string
  externalRef: string
  displayName: string
  status: Status
  chargesEnabled: boolean
  payoutsEnabled: boolean
  currentlyDue: number
  pastDue: number
  eventuallyDue: number
  pendingVerification: number
  createdAt: string
}

const props = defineProps<
  {
    tenant: string | null
    merchants: Row[]
    nextCursor?: string | null
  } & ListExtras
>()

const navigation = useListNavigation('/admin/merchants', 'merchants')

const { t } = useI18n()

const statuses: Status[] = ['not_started', 'in_progress', 'pending_verification', 'active', 'restricted', 'rejected', 'disconnected']
const current = computed<string | null>(() => props.filters.state ?? null)
const chooseState = (option: Status | null): void => router.visit(listHref('/admin/merchants', props.filters, { state: option }))

const tone = (status: Status): VtBadgeTone =>
  status === 'active' ? 'success' : status === 'restricted' || status === 'rejected' ? 'danger' : status === 'disconnected' ? 'neutral' : 'warning'

const columns = computed<VtDataColumn<Row>[]>(() => [
  { key: 'displayName', label: t('merchants.colMerchant') },
  { key: 'status', label: t('merchants.colStatus') },
  { key: 'currentlyDue', label: t('merchants.colRequirements') },
])
</script>

<template>
  <AdminLayout>
    <Head :title="t('nav.merchants')" />

    <VtPageHeader :title="t('nav.merchants')" :description="t('merchants.lede')" />

    <VtEmptyState v-if="!tenant" :title="t('dashboard.pickTenant')" icon="briefcase" :heading-level="2" />

    <template v-else>
      <ListToolbar
        kind="merchants"
        path="/admin/merchants"
        :filters="filters"
        :filter-fields="filterFields"
        :views="views"
        :active-view-id="activeViewId"
      />

      <div class="mer__filters" role="group" :aria-label="t('merchants.filter')">
        <VtChip :selected="!current" @update:selected="chooseState(null)">{{ t('merchants.all') }}</VtChip>
        <VtChip v-for="option in statuses" :key="option" :selected="current === option" @update:selected="chooseState(option)">
          {{ t(`merchantStatus.${option}`) }}
        </VtChip>
      </div>

      <VtEmptyState v-if="!merchants.length" :title="t('merchants.none')" icon="briefcase" :heading-level="2" />

      <VtCard v-else flush>
        <VtDataTable :columns="columns" :rows="merchants" row-key="id" role="region" :aria-label="t('nav.merchants')">
          <template #cell="{ row, column }">
            <div v-if="column.key === 'displayName'" class="mer__who">
              <Link :href="`/admin/merchants/${row.id}`" class="mer__link">{{ row.displayName }}</Link>
              <code class="mer__code">{{ row.externalRef }}</code>
              <ListOpenButton :name="row.displayName" @open="navigation.open(row.id)" />
            </div>
            <div v-else-if="column.key === 'status'" class="mer__state">
              <VtBadge :tone="tone(row.status)">{{ t(`merchantStatus.${row.status}`) }}</VtBadge>
              <span class="mer__meta">{{ row.chargesEnabled ? t('merchants.chargesOn') : t('merchants.chargesOff') }}</span>
            </div>
            <div v-else class="mer__state">
              <VtBadge v-if="row.pastDue > 0" tone="danger">{{ t('merchants.pastDue', { n: row.pastDue }) }}</VtBadge>
              <VtBadge v-if="row.currentlyDue > 0" tone="warning">{{ t('merchants.currentlyDue', { n: row.currentlyDue }) }}</VtBadge>
              <span v-if="row.pastDue === 0 && row.currentlyDue === 0" class="mer__meta">{{ t('merchants.nothingDue') }}</span>
            </div>
          </template>
        </VtDataTable>
      </VtCard>

      <Link v-if="nextCursor" :href="listHref('/admin/merchants', props.filters, { cursor: nextCursor })" class="mer__more">{{ t('merchants.more') }}</Link>

      <ListDrawer kind="merchants" :open="open" :drawer="drawer" @close="navigation.close()" />
    </template>
  </AdminLayout>
</template>

<style scoped>
.mer__filters {
  display: flex;
  flex-wrap: wrap;
  gap: var(--vt-space-2);
}

.mer__who {
  display: flex;
  flex-direction: column;
  align-items: flex-start;
  gap: var(--vt-space-1);
  min-inline-size: 0;
}

.mer__link {
  color: var(--vt-text-primary);
  font: var(--vt-type-body-s-medium);
  text-decoration: none;
}

.mer__link:hover {
  color: var(--vt-accent-hover);
}

.mer__code {
  color: var(--vt-text-secondary);
  font: var(--vt-type-mono-s);
}

.mer__state {
  display: flex;
  flex-wrap: wrap;
  align-items: center;
  gap: var(--vt-space-2);
}

.mer__meta {
  color: var(--vt-text-secondary);
  font: var(--vt-type-caption);
}

.mer__more {
  align-self: flex-start;
  color: var(--vt-accent);
  font: var(--vt-type-body-s-medium);
}
</style>
