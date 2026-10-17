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

// Tokens are units, not money: plain integers, shown as counts.
type Row = {
  id: string
  customerId: string
  customerName: string | null
  productKey: string
  balance: number
  overdraftLimit: number
  lowBalanceThreshold: number | null
  // Said by the backend, with the low-balance announcement's own `<=`.
  lowBalance: boolean
}

const props = defineProps<
  {
    tenant: string | null
    wallets: Row[]
    nextCursor?: string | null
  } & ListExtras
>()

const navigation = useListNavigation('/admin/tokens', 'tokens')

const { t } = useI18n()

// Unified UI v2 (Figma "Pay · Token wallets"): the wallets as a DataTable.
const columns = computed<VtDataColumn<Row>[]>(() => [
  { key: 'customerName', label: t('tokens.colWallet') },
  { key: 'balance', label: t('tokens.colBalance'), align: 'right' },
  { key: 'overdraftLimit', label: t('tokens.colLimits') },
])
</script>

<template>
  <AdminLayout>
    <Head :title="t('nav.tokens')" />

    <VtPageHeader :title="t('nav.tokens')" :description="t('tokens.lede')" />

    <VtEmptyState v-if="!tenant" :title="t('dashboard.pickTenant')" icon="coins" :heading-level="2" />

    <template v-else>
      <ListToolbar
        kind="tokens"
        path="/admin/tokens"
        :filters="filters"
        :filter-fields="filterFields"
        :views="views"
        :active-view-id="activeViewId"
      />

      <VtEmptyState v-if="!wallets.length" :title="t('tokens.none')" icon="coins" :heading-level="2" />

      <VtCard v-else flush>
        <VtDataTable :columns="columns" :rows="wallets" row-key="id" role="region" :aria-label="t('nav.tokens')">
          <template #cell="{ row, column }">
            <div v-if="column.key === 'customerName'" class="tok__who">
              <Link :href="`/admin/tokens/${row.id}`" class="tok__link">{{ row.customerName ?? t('tokens.unknownCustomer') }}</Link>
              <code class="tok__code">{{ row.productKey }}</code>
              <ListOpenButton :name="row.customerName" @open="navigation.open(row.id)" />
            </div>
            <span v-else-if="column.key === 'balance'" class="tok__balance" :data-negative="row.balance < 0">{{ t('tokens.balance', { n: row.balance }) }}</span>
            <div v-else class="tok__limits">
              <span v-if="row.overdraftLimit > 0" class="tok__meta">{{ t('tokens.overdraft', { n: row.overdraftLimit }) }}</span>
              <VtBadge v-if="row.lowBalance" tone="warning">{{ t('tokens.low') }}</VtBadge>
              <span v-if="row.overdraftLimit <= 0 && !row.lowBalance" class="tok__meta">—</span>
            </div>
          </template>
        </VtDataTable>
      </VtCard>

      <Link v-if="nextCursor" :href="listHref('/admin/tokens', props.filters, { cursor: nextCursor })" class="tok__more">{{ t('tokens.more') }}</Link>

      <ListDrawer kind="tokens" :open="open" :drawer="drawer" @close="navigation.close()" />
    </template>
  </AdminLayout>
</template>

<style scoped>
.tok__who {
  display: flex;
  flex-direction: column;
  align-items: flex-start;
  gap: var(--vt-space-1);
  min-inline-size: 0;
}

.tok__link {
  color: var(--vt-text-primary);
  font: var(--vt-type-body-s-medium);
  text-decoration: none;
}

.tok__link:hover {
  color: var(--vt-accent-hover);
}

.tok__code {
  color: var(--vt-text-secondary);
  font: var(--vt-type-mono-s);
}

.tok__balance {
  font: var(--vt-type-body-s-medium);
  font-variant-numeric: tabular-nums;
}

.tok__balance[data-negative='true'] {
  color: var(--vt-status-danger);
}

.tok__limits {
  display: flex;
  flex-wrap: wrap;
  align-items: center;
  gap: var(--vt-space-2);
}

.tok__meta {
  color: var(--vt-text-secondary);
  font: var(--vt-type-caption);
}

.tok__more {
  align-self: flex-start;
  color: var(--vt-accent);
  font: var(--vt-type-body-s-medium);
}
</style>
