<script setup lang="ts">
import { Head, Link } from '@inertiajs/vue3'
import { VtGlassPanel } from '@venture-co-group/ui'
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

// The state pills and "load more" keep every other filter the URL holds.
const moreHref = (): string => listHref('/admin/payments', props.filters, { cursor: props.nextCursor ?? null })
</script>

<template>
  <AdminLayout>
    <Head :title="t('nav.payments')" />

    <h1 class="pays__title">{{ t('nav.payments') }}</h1>

    <p v-if="!tenant" class="pays__empty">{{ t('dashboard.pickTenant') }}</p>

    <template v-else>
      <ListToolbar
        kind="payments"
        path="/admin/payments"
        :filters="filters"
        :filter-fields="filterFields"
        :views="views"
        :active-view-id="activeViewId"
      />

      <nav class="pays__filters" :aria-label="t('payments.filter')">
        <Link :href="listHref('/admin/payments', filters, { state: null })" class="pays__filter" :aria-current="!state ? 'page' : undefined">
          {{ t('payments.all') }}
        </Link>
        <Link
          v-for="option in stateOptions"
          :key="option"
          :href="listHref('/admin/payments', filters, { state: option })"
          class="pays__filter"
          :aria-current="state === option ? 'page' : undefined"
        >
          {{ t(`paymentState.${option}`) }}
        </Link>
      </nav>

      <p v-if="!payments.length" class="pays__empty">{{ t('payments.none') }}</p>

      <ul v-else class="pays__list">
        <li v-for="row in payments" :key="row.id">
          <VtGlassPanel class="pays__row">
            <div class="pays__who">
              <Link :href="`/admin/payments/${row.id}`" class="pays__link">
                {{ row.customerName ?? t('payments.unknownCustomer') }}
              </Link>
              <span class="pays__meta">{{ row.createdAt }}</span>
              <ListOpenButton :name="row.customerName" @open="navigation.open(row.id)" />
            </div>
            <!-- The payment's state straight through: the rail maps, it never decides. -->
            <div class="pays__rail">
              <MoneyRail :state="row.state" lifecycle="payment" />
            </div>
            <div class="pays__amount">
              <span class="pays__value">{{ row.amount }}</span>
              <span v-if="row.settledAt" class="pays__meta">{{ t('payments.settled', { date: row.settledAt }) }}</span>
              <span v-if="row.failureCode" class="pays__meta">{{ t('payments.failure', { code: row.failureCode }) }}</span>
              <!-- The rail shows the payment's state; this says its money is
                   not all where that state implies. -->
              <span v-if="row.attention" class="pays__attention">{{ t('payments.attention') }}</span>
            </div>
          </VtGlassPanel>
        </li>
      </ul>

      <Link v-if="nextCursor" :href="moreHref()" class="pays__more">{{ t('payments.more') }}</Link>

      <ListDrawer kind="payments" :open="open" :drawer="drawer" @close="navigation.close()" />
    </template>
  </AdminLayout>
</template>

<style scoped>
.pays__title {
  margin: 0 0 var(--vt-space-5);
  font-family: var(--vt-font-display);
  font-size: var(--vt-type-display-l-size);
  font-weight: var(--vt-weight-semibold);
}

.pays__filters {
  display: flex;
  flex-wrap: wrap;
  gap: var(--vt-space-2);
  margin-block-end: var(--vt-space-5);
}

.pays__filter {
  padding: var(--vt-space-1) var(--vt-space-3);
  border-radius: var(--vt-radius-full);
  color: var(--vt-text-tertiary);
  font-size: var(--vt-type-body-m-size);
  text-decoration: none;
}

.pays__filter[aria-current='page'] {
  background: var(--vt-surface-1);
  color: var(--vt-text-primary);
}

.pays__list {
  display: flex;
  flex-direction: column;
  gap: var(--vt-space-3);
  margin: 0;
  padding: 0;
  list-style: none;
}

.pays__row {
  display: grid;
  grid-template-columns: minmax(0, 2fr) minmax(0, 3fr) minmax(0, 1fr);
  gap: var(--vt-space-4);
  align-items: center;
  padding: var(--vt-space-4);
}

.pays__who,
.pays__amount {
  display: flex;
  flex-direction: column;
  gap: var(--vt-space-1);
  min-inline-size: 0;
}

.pays__rail {
  min-inline-size: 0;
}

.pays__link {
  color: var(--vt-text-primary);
  font-weight: var(--vt-weight-semibold);
  text-decoration: none;
}

.pays__meta {
  color: var(--vt-text-tertiary);
  font-size: var(--vt-type-body-m-size);
}

.pays__value {
  font-variant-numeric: tabular-nums;
}

.pays__attention {
  color: var(--vt-status-warning);
  font-size: var(--vt-type-body-m-size);
}

.pays__empty {
  color: var(--vt-text-tertiary);
}

.pays__more {
  display: inline-block;
  margin-block-start: var(--vt-space-5);
  color: var(--vt-accent);
}

@media (max-width: 48rem) {
  .pays__row {
    grid-template-columns: minmax(0, 1fr);
  }
}
</style>
