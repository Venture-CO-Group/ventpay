<script setup lang="ts">
import { Head, Link, router } from '@inertiajs/vue3'
import { VtBadge, VtButton, VtCard, VtChip, VtDataTable, VtEmptyState, VtPageHeader, type VtBadgeTone, type VtDataColumn } from '@venture-co-group/ui'
import { computed } from 'vue'
import { useI18n } from 'vue-i18n'
import AdminLayout from '../Layouts/AdminLayout.vue'
import ListDrawer from '../Components/Lists/ListDrawer.vue'
import ListOpenButton from '../Components/Lists/ListOpenButton.vue'
import ListToolbar from '../Components/Lists/ListToolbar.vue'
import type { ListExtras } from '../Composables/lists'
import { listHref, useListNavigation } from '../Composables/useListNavigation'

type Status = 'draft' | 'open' | 'paid' | 'void' | 'uncollectible' | 'credited'

// Every amount is a formatted string from the server. Nothing on this page
// adds, subtracts or reformats money.
type Row = {
  id: string
  customerId: string
  customerName: string | null
  status: Status
  periodStart: string
  periodEnd: string
  finalizedAt: string | null
  total: string
  // Read per status on the server: null on a draft (not a claim yet) and on
  // a written-off document (another category, not zero).
  owed: string | null
  // A fact, not a to-do: whether it was paid back, the payments screen shows.
  owedLabel: 'not_yet' | 'written_off' | null
  creditedAfterPayment: string | null
  taxAwaitingReversal: string | null
}

const props = defineProps<
  {
    tenant: string | null
    status?: Status | null
    documents: Row[]
    nextCursor?: string | null
  } & ListExtras
>()

const navigation = useListNavigation('/admin/documents', 'documents')

const { t } = useI18n()

const stateOptions: Status[] = ['draft', 'open', 'paid', 'void', 'uncollectible', 'credited']

const moreHref = (): string => listHref('/admin/documents', props.filters, { cursor: props.nextCursor ?? null })

/** The status filter: a chip per state, each a server visit (the list is paged on the server). */
function filterBy(option: Status | null): void {
  router.visit(listHref('/admin/documents', props.filters, { status: option }))
}

// The status as a word and a tone: colour never carries it alone.
const TONE: Record<Status, VtBadgeTone> = {
  draft: 'neutral',
  open: 'warning',
  paid: 'success',
  void: 'neutral',
  uncollectible: 'danger',
  credited: 'neutral',
}

type TableRow = Row & { period: string; actions: string }
const rows = computed<TableRow[]>(() =>
  props.documents.map((row) => ({ ...row, period: t('documents.period', { from: row.periodStart, to: row.periodEnd }), actions: '' })),
)
const columns = computed<VtDataColumn<TableRow>[]>(() => [
  { key: 'customerName', label: t('document.customer'), width: '30%' },
  { key: 'period', label: t('document.period') },
  { key: 'total', label: t('documents.total'), align: 'right', mono: true },
  { key: 'owed', label: t('documents.owed'), align: 'right', mono: true },
  { key: 'status', label: t('documents.status') },
  { key: 'actions', label: t('documents.actions') },
])
</script>

<template>
  <AdminLayout>
    <Head :title="t('nav.documents')" />

    <VtPageHeader :title="t('nav.documents')" :description="t('documents.lede')" />

    <VtEmptyState v-if="!tenant" :heading-level="2" :title="t('dashboard.pickTenant')" icon="building" />

    <template v-else>
      <ListToolbar
        kind="documents"
        path="/admin/documents"
        :filters="filters"
        :filter-fields="filterFields"
        :views="views"
        :active-view-id="activeViewId"
      />

      <div class="docs__filters" role="group" :aria-label="t('documents.filter')">
        <VtChip :selected="!status" :aria-current="!status ? 'page' : undefined" @update:selected="filterBy(null)">{{ t('documents.all') }}</VtChip>
        <VtChip
          v-for="option in stateOptions"
          :key="option"
          :selected="status === option"
          :aria-current="status === option ? 'page' : undefined"
          @update:selected="filterBy(option)"
        >
          {{ t(`documentStatus.${option}`) }}
        </VtChip>
      </div>

      <VtCard flush>
        <VtDataTable :columns="columns" :rows="rows" row-key="id" role="region" :aria-label="t('nav.documents')" data-testid="documents">
          <template #empty><VtEmptyState :heading-level="2" :title="t('documents.none')" icon="file" /></template>
          <template #cell="{ row, column, value }">
            <span v-if="column.key === 'customerName'" class="docs__who">
              <Link :href="`/admin/documents/${row.id}`" class="docs__link">{{ row.customerName ?? t('documents.unknownCustomer') }}</Link>
            </span>
            <span v-else-if="column.key === 'owed'" class="docs__owed">
              <span>{{ row.owed ?? t(`documents.owedLabel.${row.owedLabel}`) }}</span>
              <span v-if="row.creditedAfterPayment" class="docs__note">{{ t('documents.creditedAfterPayment', { amount: row.creditedAfterPayment }) }}</span>
              <!-- Work for a person: the tax on a written-off claim waits for reversal. -->
              <span v-if="row.taxAwaitingReversal" class="docs__attention">{{ t('documents.taxAwaitingReversal', { amount: row.taxAwaitingReversal }) }}</span>
            </span>
            <VtBadge v-else-if="column.key === 'status'" :tone="TONE[row.status]" :data-status="row.status">{{ t(`documentStatus.${row.status}`) }}</VtBadge>
            <ListOpenButton v-else-if="column.key === 'actions'" :name="row.customerName" @open="navigation.open(row.id)" />
            <template v-else>{{ value }}</template>
          </template>
        </VtDataTable>
      </VtCard>

      <VtButton v-if="nextCursor" :as="Link" :href="moreHref()" variant="secondary" class="docs__more">{{ t('documents.more') }}</VtButton>

      <ListDrawer kind="documents" :open="open" :drawer="drawer" @close="navigation.close()" />
    </template>
  </AdminLayout>
</template>

<style scoped>
.docs__filters {
  display: flex;
  flex-wrap: wrap;
  gap: var(--vt-space-2);
}

.docs__link {
  color: var(--vt-text-primary);
  font: var(--vt-type-body-s-medium);
  text-decoration: none;
}

.docs__link:hover {
  color: var(--vt-accent-hover);
}

.docs__owed {
  display: inline-flex;
  flex-direction: column;
  align-items: flex-end;
  gap: var(--vt-space-1);
}

.docs__note,
.docs__attention {
  font: var(--vt-type-caption);
}

.docs__note {
  color: var(--vt-text-tertiary);
}

.docs__attention {
  color: var(--vt-status-warning);
}

.docs__more {
  align-self: flex-start;
}
</style>
