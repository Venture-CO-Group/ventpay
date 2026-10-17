<script setup lang="ts">
import { Head, Link, router } from '@inertiajs/vue3'
import { VtCard, VtChip, VtDataTable, VtEmptyState, VtPageHeader, type VtDataColumn } from '@venture-co-group/ui'
import { computed } from 'vue'
import { useI18n } from 'vue-i18n'
import AdminLayout from '../Layouts/AdminLayout.vue'
import MoneyRail, { type PaymentRailState } from '../Components/MoneyRail.vue'
import ListDrawer from '../Components/Lists/ListDrawer.vue'
import ListOpenButton from '../Components/Lists/ListOpenButton.vue'
import ListToolbar from '../Components/Lists/ListToolbar.vue'
import type { ListExtras } from '../Composables/lists'
import { listHref, useListNavigation } from '../Composables/useListNavigation'

// Formatted amounts and plain facts. No provider reference reaches this page.
type Row = {
  id: string
  billingDocumentId: string
  customerId: string
  customerName: string | null
  state: PaymentRailState
  amount: string
  failureCode: string | null
  settledAt: string | null
  createdAt: string | null
  attention: boolean
}

const props = defineProps<
  {
    tenant: string | null
    state?: PaymentRailState | null
    payments: Row[]
    nextCursor?: string | null
  } & ListExtras
>()

const navigation = useListNavigation('/admin/payments', 'payments')

const { t } = useI18n()

const stateOptions: PaymentRailState[] = [
  'requires_payment_method',
  'requires_confirmation',
  'requires_action',
  'processing',
  'succeeded',
  'failed',
  'canceled',
  'unknown',
]

// The state chips and "load more" keep every other filter the URL holds.
const moreHref = (): string => listHref('/admin/payments', props.filters, { cursor: props.nextCursor ?? null })
const chooseState = (option: PaymentRailState | null): void => router.visit(listHref('/admin/payments', props.filters, { state: option }))

// Unified UI v2 (Figma "Pay · Payments"): one DataTable; the rail stays the state.
const columns = computed<VtDataColumn<Row>[]>(() => [
  { key: 'customerName', label: t('payments.colCustomer') },
  { key: 'state', label: t('payments.colState') },
  { key: 'amount', label: t('payments.amount'), align: 'right' },
])
</script>

<template>
  <AdminLayout>
    <Head :title="t('nav.payments')" />

    <VtPageHeader :title="t('nav.payments')" :description="t('payments.lede')" />

    <VtEmptyState v-if="!tenant" :title="t('dashboard.pickTenant')" icon="card" :heading-level="2" />

    <template v-else>
      <ListToolbar
        kind="payments"
        path="/admin/payments"
        :filters="filters"
        :filter-fields="filterFields"
        :views="views"
        :active-view-id="activeViewId"
      />

      <div class="pays__filters" role="group" :aria-label="t('payments.filter')">
        <VtChip :selected="!state" @update:selected="chooseState(null)">{{ t('payments.all') }}</VtChip>
        <VtChip v-for="option in stateOptions" :key="option" :selected="state === option" @update:selected="chooseState(option)">
          {{ t(`paymentState.${option}`) }}
        </VtChip>
      </div>

      <VtEmptyState v-if="!payments.length" :title="t('payments.none')" icon="card" :heading-level="2" />

      <VtCard v-else flush>
        <VtDataTable :columns="columns" :rows="payments" row-key="id" role="region" :aria-label="t('nav.payments')">
          <template #cell="{ row, column }">
            <div v-if="column.key === 'customerName'" class="pays__who">
              <Link :href="`/admin/payments/${row.id}`" class="pays__link">
                {{ row.customerName ?? t('payments.unknownCustomer') }}
              </Link>
              <span class="pays__meta">{{ row.createdAt }}</span>
              <ListOpenButton :name="row.customerName" @open="navigation.open(row.id)" />
            </div>
            <!-- The payment's state straight through: the rail maps, it never decides. -->
            <div v-else-if="column.key === 'state'" class="pays__rail">
              <MoneyRail :state="row.state" lifecycle="payment" />
            </div>
            <div v-else class="pays__amount">
              <span class="pays__value">{{ row.amount }}</span>
              <span v-if="row.settledAt" class="pays__meta">{{ t('payments.settled', { date: row.settledAt }) }}</span>
              <span v-if="row.failureCode" class="pays__meta">{{ t('payments.failure', { code: row.failureCode }) }}</span>
              <!-- The rail shows the payment's state; this says its money is
                   not all where that state implies. -->
              <span v-if="row.attention" class="pays__attention">{{ t('payments.attention') }}</span>
            </div>
          </template>
        </VtDataTable>
      </VtCard>

      <Link v-if="nextCursor" :href="moreHref()" class="pays__more">{{ t('payments.more') }}</Link>

      <ListDrawer kind="payments" :open="open" :drawer="drawer" @close="navigation.close()" />
    </template>
  </AdminLayout>
</template>

<style scoped>
.pays__filters {
  display: flex;
  flex-wrap: wrap;
  gap: var(--vt-space-2);
}

.pays__who,
.pays__amount {
  display: flex;
  flex-direction: column;
  gap: var(--vt-space-1);
  min-inline-size: 0;
}

.pays__who {
  align-items: flex-start;
}

.pays__amount {
  align-items: flex-end;
  text-align: end;
}

.pays__rail {
  min-inline-size: calc(var(--vt-space-12) * 5);
}

.pays__link {
  color: var(--vt-text-primary);
  font: var(--vt-type-body-s-medium);
  text-decoration: none;
}

.pays__link:hover {
  color: var(--vt-accent-hover);
}

.pays__meta {
  color: var(--vt-text-secondary);
  font: var(--vt-type-caption);
}

.pays__value {
  font: var(--vt-type-body-s-medium);
  font-variant-numeric: tabular-nums;
}

.pays__attention {
  color: var(--vt-status-warning);
  font: var(--vt-type-caption);
}

.pays__more {
  align-self: flex-start;
  color: var(--vt-accent);
  font: var(--vt-type-body-s-medium);
}
</style>
