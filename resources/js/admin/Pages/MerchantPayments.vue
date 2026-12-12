<script setup lang="ts">
import { Head, Link } from '@inertiajs/vue3'
import { VtBadge, VtCard, VtDataTable, VtEmptyState, VtPageHeader, type VtDataColumn } from '@venture-co-group/ui'
import { computed } from 'vue'
import { useI18n } from 'vue-i18n'
import AdminLayout from '../Layouts/AdminLayout.vue'
import ListDrawer from '../Components/Lists/ListDrawer.vue'
import ListOpenButton from '../Components/Lists/ListOpenButton.vue'
import ListToolbar from '../Components/Lists/ListToolbar.vue'
import type { ListExtras } from '../Composables/lists'
import { listHref, useListNavigation } from '../Composables/useListNavigation'
import { merchantPaymentTone, type MerchantPaymentRow } from '../Composables/merchantPayments'

// Connect V6a: every guest payment to a merchant of the tenant, in the world
// in view. Formatted amounts from the server; no provider reference.
const props = defineProps<
  {
    tenant: string | null
    payments: MerchantPaymentRow[]
    nextCursor?: string | null
  } & ListExtras
>()

const navigation = useListNavigation('/admin/merchant-payments', 'merchant_payments')

const { t } = useI18n()

const columns = computed<VtDataColumn<MerchantPaymentRow>[]>(() => [
  { key: 'id', label: t('merchantPayments.colPayment') },
  { key: 'status', label: t('merchantPayments.colStatus') },
  { key: 'amount', label: t('merchantPayments.colAmount'), align: 'right' },
])
</script>

<template>
  <AdminLayout>
    <Head :title="t('nav.merchantPayments')" />

    <VtPageHeader :title="t('nav.merchantPayments')" :description="t('merchantPayments.lede')" />

    <VtEmptyState v-if="!tenant" :title="t('dashboard.pickTenant')" icon="wallet" :heading-level="2" />

    <template v-else>
      <ListToolbar
        kind="merchant_payments"
        path="/admin/merchant-payments"
        :filters="filters"
        :filter-fields="filterFields"
        :views="views"
        :active-view-id="activeViewId"
      />

      <VtEmptyState v-if="!payments.length" :title="t('merchantPayments.none')" icon="wallet" :heading-level="2" />

      <VtCard v-else flush>
        <VtDataTable :columns="columns" :rows="payments" row-key="id" role="region" :aria-label="t('nav.merchantPayments')">
          <template #cell="{ row, column }">
            <div v-if="column.key === 'id'" class="mps__who">
              <Link :href="`/admin/merchant-payments/${row.id}`" class="mps__link">{{ t(`merchantPurpose.${row.purpose}`) }}</Link>
              <span class="mps__meta">{{ row.createdAt }}</span>
              <ListOpenButton :name="null" @open="navigation.open(row.id)" />
            </div>
            <div v-else-if="column.key === 'status'" class="mps__state">
              <VtBadge :tone="merchantPaymentTone(row.status)">{{ t(`merchantPaymentStatus.${row.status}`) }}</VtBadge>
              <VtBadge v-if="row.disputed" tone="danger">{{ t('merchantPayments.disputed') }}</VtBadge>
              <span v-if="row.offSession" class="mps__meta">{{ t('merchantPayments.offSession') }}</span>
            </div>
            <div v-else class="mps__amount">
              <span class="mps__value">{{ row.amount }}</span>
              <span v-if="row.failureCode" class="mps__meta">{{ t('merchantPayments.failure', { code: t(`merchantFailureCode.${row.failureCode}`) }) }}</span>
            </div>
          </template>
        </VtDataTable>
      </VtCard>

      <Link v-if="nextCursor" :href="listHref('/admin/merchant-payments', props.filters, { cursor: nextCursor })" class="mps__more">{{ t('merchantPayments.more') }}</Link>

      <ListDrawer kind="merchant_payments" :open="open" :drawer="drawer" @close="navigation.close()" />
    </template>
  </AdminLayout>
</template>

<style scoped>
.mps__who,
.mps__amount {
  display: flex;
  flex-direction: column;
  gap: var(--vt-space-1);
  min-inline-size: 0;
}

.mps__who {
  align-items: flex-start;
}

.mps__amount {
  align-items: flex-end;
}

.mps__link {
  color: var(--vt-text-primary);
  font: var(--vt-type-body-s-medium);
  text-decoration: none;
}

.mps__link:hover {
  color: var(--vt-accent-hover);
}

.mps__state {
  display: flex;
  flex-wrap: wrap;
  align-items: center;
  gap: var(--vt-space-2);
}

.mps__value {
  font: var(--vt-type-body-s-medium);
  font-variant-numeric: tabular-nums;
}

.mps__meta {
  color: var(--vt-text-secondary);
  font: var(--vt-type-caption);
}

.mps__more {
  align-self: flex-start;
  color: var(--vt-accent);
  font: var(--vt-type-body-s-medium);
}
</style>
