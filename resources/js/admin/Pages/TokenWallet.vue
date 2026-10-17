<script setup lang="ts">
import { Head, Link } from '@inertiajs/vue3'
import { VtBadge, VtCard, VtDataTable, VtEmptyState, VtPageHeader, type VtDataColumn } from '@venture-co-group/ui'
import { computed } from 'vue'
import { useI18n } from 'vue-i18n'
import AdminLayout from '../Layouts/AdminLayout.vue'

type Transaction = { kind: string; amount: number; expiresAt: string | null; createdAt: string }
// The DataTable keys its rows; a movement or a lot has no id of its own, so the position is it.
type TxRow = Transaction & { key: number }
type LotRow = Lot & { key: number }
// `expired`: past its expiry and not yet swept — waiting for a write-off.
type Lot = { purchased: number; remaining: number; expiresAt: string | null; purchasedAt: string; expired: boolean }

const props = defineProps<{
  wallet: {
    id: string
    customerId: string
    customerName: string | null
    productKey: string
    balance: number
    overdraftLimit: number
    lowBalanceThreshold: number | null
    lowBalance: boolean
  }
  // Newest first, a page at a time.
  transactions: Transaction[]
  nextCursor?: string | null
  // In the order they will be consumed — the write side's own FIFO order.
  lots: Lot[]
}>()

const { t } = useI18n()

const olderHref = computed(() =>
  props.nextCursor ? `/admin/tokens/${props.wallet.id}?cursor=${encodeURIComponent(props.nextCursor)}` : null,
)

const txColumns = computed<VtDataColumn<TxRow>[]>(() => [
  { key: 'createdAt', label: t('tokenWallet.at'), mono: true },
  { key: 'kind', label: t('tokenWallet.kind') },
  { key: 'amount', label: t('tokenWallet.amount'), align: 'right', mono: true },
  { key: 'expiresAt', label: t('tokenWallet.expires'), mono: true },
])

const txRows = computed<TxRow[]>(() => props.transactions.map((row, key) => ({ ...row, key })))
const lotRows = computed<LotRow[]>(() => props.lots.map((row, key) => ({ ...row, key })))

const lotColumns = computed<VtDataColumn<LotRow>[]>(() => [
  { key: 'purchasedAt', label: t('tokenWallet.purchasedAt'), mono: true },
  { key: 'purchased', label: t('tokenWallet.purchased'), align: 'right', mono: true },
  { key: 'remaining', label: t('tokenWallet.remaining'), align: 'right', mono: true },
  { key: 'expiresAt', label: t('tokenWallet.expires'), mono: true },
])
</script>

<template>
  <AdminLayout>
    <Head :title="t('nav.tokens')" />

    <Link href="/admin/tokens" class="tw__back">{{ t('tokenWallet.back') }}</Link>
    <VtPageHeader :title="wallet.customerName ?? t('tokens.unknownCustomer')">
      <template #description>
        <span class="tw__meta">
          <code class="tw__code">{{ wallet.productKey }}</code> · {{ t('tokens.balance', { n: wallet.balance }) }}
          <VtBadge v-if="wallet.lowBalance" tone="warning">{{ t('tokens.low') }}</VtBadge>
        </span>
      </template>
    </VtPageHeader>

    <VtCard :title="t('tokenWallet.lots')" :heading-level="2" :flush="lots.length > 0" :aria-label="t('tokenWallet.lots')">
      <VtEmptyState v-if="!lots.length" :title="t('tokenWallet.noLots')" icon="coins" />
      <VtDataTable v-else :columns="lotColumns" :rows="lotRows" row-key="key" role="region" :aria-label="t('tokenWallet.lots')">
        <template #cell="{ row, column, value }">
          <template v-if="column.key === 'expiresAt'">
            {{ value ?? t('tokenWallet.never') }}
            <VtBadge v-if="row.expired" tone="warning">{{ t('tokenWallet.expired') }}</VtBadge>
          </template>
          <template v-else>{{ value }}</template>
        </template>
      </VtDataTable>
    </VtCard>

    <VtCard :title="t('tokenWallet.transactions')" :heading-level="2" :flush="transactions.length > 0" :aria-label="t('tokenWallet.transactions')">
      <VtEmptyState v-if="!transactions.length" :title="t('tokenWallet.noTransactions')" icon="history" />
      <VtDataTable v-else :columns="txColumns" :rows="txRows" row-key="key" role="region" :aria-label="t('tokenWallet.transactions')">
        <template #cell="{ row, column, value }">
          <template v-if="column.key === 'kind'">{{ t(`tokenKind.${row.kind}`) }}</template>
          <template v-else>{{ value ?? '—' }}</template>
        </template>
      </VtDataTable>
      <template v-if="olderHref" #footer>
        <Link :href="olderHref" class="tw__older">{{ t('tokenWallet.older') }}</Link>
      </template>
    </VtCard>
  </AdminLayout>
</template>

<style scoped>
.tw__back,
.tw__older {
  align-self: flex-start;
  color: var(--vt-text-secondary);
  font: var(--vt-type-body-s);
}

.tw__older {
  color: var(--vt-accent);
}

.tw__meta {
  display: inline-flex;
  flex-wrap: wrap;
  align-items: center;
  gap: var(--vt-space-2);
}

.tw__code {
  font: var(--vt-type-mono-s);
}
</style>
