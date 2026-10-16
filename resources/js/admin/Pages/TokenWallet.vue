<script setup lang="ts">
import { Head, Link } from '@inertiajs/vue3'
import { VtGlassPanel, VtTable, type VtColumn } from '@venture-co-group/ui'
import { computed } from 'vue'
import { useI18n } from 'vue-i18n'
import AdminLayout from '../Layouts/AdminLayout.vue'

type Transaction = { kind: string; amount: number; expiresAt: string | null; createdAt: string }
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

const txColumns = computed<VtColumn<Transaction>[]>(() => [
  { key: 'createdAt', label: t('tokenWallet.at'), mono: true },
  { key: 'kind', label: t('tokenWallet.kind') },
  { key: 'amount', label: t('tokenWallet.amount'), align: 'right', mono: true },
  { key: 'expiresAt', label: t('tokenWallet.expires'), mono: true },
])

const lotColumns = computed<VtColumn<Lot>[]>(() => [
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
    <h1 class="tw__title">{{ wallet.customerName ?? t('tokens.unknownCustomer') }}</h1>
    <p class="tw__meta">
      <span class="tw__code">{{ wallet.productKey }}</span> · {{ t('tokens.balance', { n: wallet.balance }) }}
      <span v-if="wallet.lowBalance" class="tw__expired">{{ t('tokens.low') }}</span>
    </p>

    <VtGlassPanel as="section" class="tw__panel" :aria-label="t('tokenWallet.lots')">
      <h2 class="tw__heading">{{ t('tokenWallet.lots') }}</h2>
      <p v-if="!lots.length" class="tw__meta">{{ t('tokenWallet.noLots') }}</p>
      <div v-else class="tw__scroll">
        <VtTable :columns="lotColumns" :rows="lots" :caption="t('tokenWallet.lots')">
          <template #cell="{ row, column, value }">
            <template v-if="column.key === 'expiresAt'">
              {{ value ?? t('tokenWallet.never') }}
              <span v-if="row.expired" class="tw__expired">{{ t('tokenWallet.expired') }}</span>
            </template>
            <template v-else>{{ value }}</template>
          </template>
        </VtTable>
      </div>
    </VtGlassPanel>

    <VtGlassPanel as="section" class="tw__panel" :aria-label="t('tokenWallet.transactions')">
      <h2 class="tw__heading">{{ t('tokenWallet.transactions') }}</h2>
      <p v-if="!transactions.length" class="tw__meta">{{ t('tokenWallet.noTransactions') }}</p>
      <div v-else class="tw__scroll">
        <VtTable :columns="txColumns" :rows="transactions" :caption="t('tokenWallet.transactions')">
          <template #cell="{ row, column, value }">
            <template v-if="column.key === 'kind'">{{ t(`tokenKind.${row.kind}`) }}</template>
            <template v-else>{{ value ?? '—' }}</template>
          </template>
        </VtTable>
      </div>
      <Link v-if="olderHref" :href="olderHref" class="tw__back">{{ t('tokenWallet.older') }}</Link>
    </VtGlassPanel>
  </AdminLayout>
</template>

<style scoped>
.tw__back {
  display: inline-block;
  margin-block-end: var(--vt-space-3);
  color: var(--vt-text-tertiary);
  font-size: var(--vt-type-body-m-size);
}

.tw__title {
  margin: 0 0 var(--vt-space-2);
  font-family: var(--vt-font-display);
  font-size: var(--vt-type-display-l-size);
  font-weight: var(--vt-weight-semibold);
}

.tw__panel {
  display: flex;
  flex-direction: column;
  gap: var(--vt-space-3);
  margin-block: var(--vt-space-4);
  padding: var(--vt-space-4);
}

.tw__heading {
  margin: 0;
  font-size: var(--vt-type-body-m-size);
  font-weight: var(--vt-weight-semibold);
}

.tw__code {
  font-family: var(--vt-font-mono);
}

.tw__meta {
  margin: 0;
  color: var(--vt-text-tertiary);
  font-size: var(--vt-type-body-m-size);
}

.tw__expired {
  margin-inline-start: var(--vt-space-2);
  color: var(--vt-status-warning);
  font-size: var(--vt-type-body-m-size);
  font-weight: var(--vt-weight-semibold);
}

.tw__scroll {
  overflow-x: auto;
}
</style>
