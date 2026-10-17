<script setup lang="ts">
import { Head, Link } from '@inertiajs/vue3'
import { VtBadge, VtBanner, VtButton, VtCard, VtDataTable, VtEmptyState, VtPageHeader, type VtBadgeTone, type VtDataColumn } from '@venture-co-group/ui'
import { computed } from 'vue'
import { useI18n } from 'vue-i18n'
import AdminLayout from '../Layouts/AdminLayout.vue'

type Side = 'debit' | 'credit' | null
type Balance = {
  account: string
  name: string | null
  type: string | null
  // A magnitude with its side — never a minus sign a reader turns into a loss.
  balance: string
  side: Side
  hufBalance: string
  hufSide: Side
  lineCount: number
}
type Period = {
  id: string
  month: string
  closedAt: string
  closedBy: string
  reopenedAt: string | null
  reopenedBy: string | null
  reopenReason: string | null
}

// Formatted amounts from the server; the page adds nothing up.
const props = defineProps<{
  tenant: string | null
  provisional?: boolean
  refreshedAt?: string | null
  stale?: boolean
  built?: boolean
  balances: Balance[]
  periods?: Period[]
}>()

const { t } = useI18n()

// The account type as a word and a tone: colour never carries it alone.
const TYPE_TONE: Record<string, VtBadgeTone> = { asset: 'info', liability: 'neutral', equity: 'neutral', revenue: 'success', expense: 'warning' }

type BalanceRow = Balance & { key: string; sideLabel: string }
// One row per account AND currency (the snapshot's unique index): the position is the key.
const rows = computed<BalanceRow[]>(() => props.balances.map((row, index) => ({ ...row, key: String(index), sideLabel: row.side ? t(`ledger.side.${row.side}`) : '' })))
const columns = computed<VtDataColumn<BalanceRow>[]>(() => [
  { key: 'account', label: t('ledger.account'), mono: true },
  { key: 'name', label: t('ledger.name') },
  { key: 'type', label: t('ledger.type') },
  { key: 'balance', label: t('ledger.balance'), align: 'right', mono: true },
  { key: 'sideLabel', label: t('ledger.sideColumn') },
  { key: 'hufBalance', label: t('ledger.hufBalance'), align: 'right', mono: true },
  { key: 'lineCount', label: t('ledger.lines'), align: 'right', mono: true },
])
</script>

<template>
  <AdminLayout>
    <Head :title="t('nav.ledger')" />

    <VtPageHeader :title="t('nav.ledger')" :description="refreshedAt ? t('ledger.refreshed', { at: refreshedAt }) : t('ledger.lede')">
      <template v-if="tenant" #actions>
        <VtButton :as="Link" href="/admin/ledger/journal" variant="secondary" icon="book">{{ t('ledger.journal') }}</VtButton>
      </template>
    </VtPageHeader>

    <VtEmptyState v-if="!tenant" :heading-level="2" :title="t('dashboard.pickTenant')" icon="building" />

    <template v-else>
      <!-- Not decoration: a provisional figure gets quoted as the book of
           record unless the page says what it is. -->
      <VtBanner v-if="provisional" tone="warning" role="status" class="led__provisional">{{ t('notice.provisional') }}</VtBanner>
      <VtBanner v-if="stale" tone="warning" role="status" class="led__provisional">{{ t('ledger.stale') }}</VtBanner>

      <VtCard :title="t('ledger.balances')" :heading-level="2" :flush="built && balances.length > 0" :aria-label="t('ledger.balances')">
        <!-- Not built is not empty: "nothing booked" would be false for a
             tenant whose entries the snapshot has not taken in yet. -->
        <VtBanner v-if="!built" tone="warning" role="status" class="led__provisional">{{ t('ledger.notBuilt') }}</VtBanner>
        <p v-else-if="!balances.length" class="led__meta">{{ t('ledger.none') }}</p>
        <VtDataTable v-else :columns="columns" :rows="rows" row-key="key" role="region" :aria-label="t('ledger.balances')">
          <template #cell="{ row, column, value }">
            <VtBadge v-if="column.key === 'type' && row.type" :tone="TYPE_TONE[row.type] ?? 'neutral'" :dot="false">{{ t(`accountType.${row.type}`) }}</VtBadge>
            <template v-else-if="column.key === 'type'">—</template>
            <template v-else-if="column.key === 'hufBalance'">
              {{ row.hufBalance }} {{ row.hufSide ? t(`ledger.side.${row.hufSide}`) : '' }}
            </template>
            <template v-else>{{ value ?? '—' }}</template>
          </template>
        </VtDataTable>
      </VtCard>
      <p class="led__meta">{{ t('ledger.sides') }}</p>

      <VtCard :title="t('ledger.periods')" :heading-level="2" :aria-label="t('ledger.periods')">
        <p v-if="!periods?.length" class="led__meta">{{ t('ledger.noPeriods') }}</p>
        <ul v-else class="led__periods">
          <!-- Keyed by id: a reopened month has two rows. -->
          <li v-for="period in periods" :key="period.id" class="led__period">
            <span class="led__code">{{ period.month }}</span>
            <VtBadge tone="neutral" class="led__closed">{{ t('ledger.closed', { at: period.closedAt }) }}</VtBadge>
            <span class="led__meta">{{ t('ledger.closedBy', { who: period.closedBy }) }}</span>
            <VtBadge v-if="period.reopenedAt" tone="warning" class="led__reopened">
              {{ t('ledger.reopened', { at: period.reopenedAt, who: period.reopenedBy ?? '—' }) }}
            </VtBadge>
            <span v-if="period.reopenReason" class="led__meta">{{ t('ledger.reason', { reason: period.reopenReason }) }}</span>
          </li>
        </ul>
      </VtCard>
    </template>
  </AdminLayout>
</template>

<style scoped>
.led__meta {
  margin: 0;
  color: var(--vt-text-tertiary);
  font: var(--vt-type-caption);
}

.led__periods {
  display: flex;
  flex-direction: column;
  margin: 0;
  padding: 0;
  list-style: none;
}

.led__period {
  display: flex;
  flex-wrap: wrap;
  align-items: center;
  gap: var(--vt-space-3);
  padding-block: var(--vt-space-2);
  border-block-end: thin solid var(--vt-border-subtle);
}

.led__period:last-child {
  border-block-end: 0;
}

.led__code {
  font: var(--vt-type-mono-s);
}
</style>
