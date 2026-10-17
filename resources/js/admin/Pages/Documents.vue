<script setup lang="ts">
import { Head, Link } from '@inertiajs/vue3'
import { VtGlassPanel } from '@venture-co-group/ui'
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
</script>

<template>
  <AdminLayout>
    <Head :title="t('nav.documents')" />

    <h1 class="docs__title">{{ t('nav.documents') }}</h1>

    <p v-if="!tenant" class="docs__empty">{{ t('dashboard.pickTenant') }}</p>

    <template v-else>
      <ListToolbar
        kind="documents"
        path="/admin/documents"
        :filters="filters"
        :filter-fields="filterFields"
        :views="views"
        :active-view-id="activeViewId"
      />

      <nav class="docs__filters" :aria-label="t('documents.filter')">
        <Link :href="listHref('/admin/documents', filters, { status: null })" class="docs__filter" :aria-current="!status ? 'page' : undefined">
          {{ t('documents.all') }}
        </Link>
        <Link
          v-for="option in stateOptions"
          :key="option"
          :href="listHref('/admin/documents', filters, { status: option })"
          class="docs__filter"
          :aria-current="status === option ? 'page' : undefined"
        >
          {{ t(`documentStatus.${option}`) }}
        </Link>
      </nav>

      <p v-if="!documents.length" class="docs__empty">{{ t('documents.none') }}</p>

      <ul v-else class="docs__list">
        <li v-for="row in documents" :key="row.id">
          <VtGlassPanel class="docs__row">
            <div class="docs__who">
              <Link :href="`/admin/documents/${row.id}`" class="docs__link">
                {{ row.customerName ?? t('documents.unknownCustomer') }}
              </Link>
              <span class="docs__meta">{{ t('documents.period', { from: row.periodStart, to: row.periodEnd }) }}</span>
              <ListOpenButton :name="row.customerName" @open="navigation.open(row.id)" />
            </div>
            <!-- The status as a word and a class: colour never carries it alone. -->
            <span class="docs__status" :data-status="row.status">{{ t(`documentStatus.${row.status}`) }}</span>
            <div class="docs__amount">
              <span class="docs__label">{{ t('documents.total') }}</span>
              <span class="docs__value">{{ row.total }}</span>
            </div>
            <div class="docs__amount">
              <span class="docs__label">{{ t('documents.owed') }}</span>
              <span class="docs__value">
                {{ row.owed ?? t(`documents.owedLabel.${row.owedLabel}`) }}
              </span>
              <span v-if="row.creditedAfterPayment" class="docs__note">
                {{ t('documents.creditedAfterPayment', { amount: row.creditedAfterPayment }) }}
              </span>
              <!-- Work for a person: the tax on a written-off claim waits for reversal. -->
              <span v-if="row.taxAwaitingReversal" class="docs__attention">
                {{ t('documents.taxAwaitingReversal', { amount: row.taxAwaitingReversal }) }}
              </span>
            </div>
          </VtGlassPanel>
        </li>
      </ul>

      <Link v-if="nextCursor" :href="moreHref()" class="docs__more">{{ t('documents.more') }}</Link>

      <ListDrawer kind="documents" :open="open" :drawer="drawer" @close="navigation.close()" />
    </template>
  </AdminLayout>
</template>

<style scoped>
.docs__title {
  margin: 0 0 var(--vt-space-5);
  font-family: var(--vt-font-display);
  font-size: var(--vt-type-display-l-size);
  font-weight: var(--vt-weight-semibold);
}

.docs__filters {
  display: flex;
  flex-wrap: wrap;
  gap: var(--vt-space-2);
  margin-block-end: var(--vt-space-5);
}

.docs__filter {
  padding: var(--vt-space-1) var(--vt-space-3);
  border-radius: var(--vt-radius-full);
  color: var(--vt-text-tertiary);
  font-size: var(--vt-type-body-m-size);
  text-decoration: none;
}

.docs__filter[aria-current='page'] {
  background: var(--vt-surface-1);
  color: var(--vt-text-primary);
}

.docs__list {
  display: flex;
  flex-direction: column;
  gap: var(--vt-space-3);
  margin: 0;
  padding: 0;
  list-style: none;
}

.docs__row {
  display: grid;
  grid-template-columns: minmax(0, 3fr) minmax(0, 1fr) minmax(0, 1fr) minmax(0, 1fr);
  gap: var(--vt-space-4);
  align-items: center;
  padding: var(--vt-space-4);
}

.docs__who {
  display: flex;
  flex-direction: column;
  gap: var(--vt-space-1);
  min-inline-size: 0;
}

.docs__link {
  color: var(--vt-text-primary);
  font-weight: var(--vt-weight-semibold);
  text-decoration: none;
}

.docs__meta,
.docs__label {
  color: var(--vt-text-tertiary);
  font-size: var(--vt-type-body-m-size);
}

.docs__status {
  font-size: var(--vt-type-caption-size);
  letter-spacing: var(--vt-type-overline-tracking);
  text-transform: uppercase;
}

.docs__status[data-status='open'] { color: var(--vt-accent); }
.docs__status[data-status='paid'] { color: var(--vt-status-success); }
.docs__status[data-status='uncollectible'] { color: var(--vt-status-danger); }
.docs__status[data-status='void'],
.docs__status[data-status='credited'],
.docs__status[data-status='draft'] { color: var(--vt-text-secondary); }

.docs__amount {
  display: flex;
  flex-direction: column;
  gap: var(--vt-space-1);
}

.docs__value {
  font-variant-numeric: tabular-nums;
}

.docs__note {
  color: var(--vt-text-tertiary);
  font-size: var(--vt-type-body-m-size);
}

.docs__attention {
  color: var(--vt-status-warning);
  font-size: var(--vt-type-body-m-size);
}

.docs__empty {
  color: var(--vt-text-tertiary);
}

.docs__more {
  display: inline-block;
  margin-block-start: var(--vt-space-5);
  color: var(--vt-accent);
}

@media (max-width: 48rem) {
  .docs__row {
    grid-template-columns: minmax(0, 1fr);
  }
}
</style>
