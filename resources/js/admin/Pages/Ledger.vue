<script setup lang="ts">
import { Head, Link } from '@inertiajs/vue3'
import { VtGlassPanel, VtTable, type VtColumn } from '@venture-co-group/ui'
import { computed } from 'vue'
import { useI18n } from 'vue-i18n'
import AdminLayout from '../Layouts/AdminLayout.vue'

type Balance = {
  account: string
  name: string | null
  type: string | null
  balance: string
  hufBalance: string
  lineCount: number
}
type Period = { month: string; closedAt: string; closedBy: string; reopenedAt: string | null }

// Formatted amounts from the server; the page adds nothing up.
defineProps<{
  tenant: string | null
  provisional?: boolean
  refreshedAt?: string | null
  balances: Balance[]
  periods?: Period[]
}>()

const { t } = useI18n()

const columns = computed<VtColumn<Balance>[]>(() => [
  { key: 'account', label: t('ledger.account'), mono: true },
  { key: 'name', label: t('ledger.name') },
  { key: 'type', label: t('ledger.type') },
  { key: 'balance', label: t('ledger.balance'), align: 'right', mono: true },
  { key: 'hufBalance', label: t('ledger.hufBalance'), align: 'right', mono: true },
  { key: 'lineCount', label: t('ledger.lines'), align: 'right', mono: true },
])
</script>

<template>
  <AdminLayout>
    <Head :title="t('nav.ledger')" />

    <h1 class="led__title">{{ t('nav.ledger') }}</h1>

    <p v-if="!tenant" class="led__empty">{{ t('dashboard.pickTenant') }}</p>

    <template v-else>
      <!-- Not decoration: a provisional figure gets quoted as the book of
           record unless the page says what it is. -->
      <p v-if="provisional" class="led__provisional">{{ t('notice.provisional') }}</p>
      <p v-if="refreshedAt" class="led__meta">{{ t('ledger.refreshed', { at: refreshedAt }) }}</p>

      <VtGlassPanel as="section" class="led__panel" :aria-label="t('ledger.balances')">
        <div class="led__head">
          <h2 class="led__heading">{{ t('ledger.balances') }}</h2>
          <Link href="/admin/ledger/journal" class="led__link">{{ t('ledger.journal') }}</Link>
        </div>
        <p v-if="!balances.length" class="led__meta">{{ t('ledger.none') }}</p>
        <div v-else class="led__scroll">
          <VtTable :columns="columns" :rows="balances" :caption="t('ledger.balances')">
            <template #cell="{ row, column, value }">
              <template v-if="column.key === 'type'">{{ row.type ? t(`accountType.${row.type}`) : '—' }}</template>
              <template v-else>{{ value ?? '—' }}</template>
            </template>
          </VtTable>
        </div>
      </VtGlassPanel>

      <VtGlassPanel as="section" class="led__panel" :aria-label="t('ledger.periods')">
        <h2 class="led__heading">{{ t('ledger.periods') }}</h2>
        <p v-if="!periods?.length" class="led__meta">{{ t('ledger.noPeriods') }}</p>
        <ul v-else class="led__periods">
          <li v-for="period in periods" :key="period.month" class="led__period">
            <span class="led__code">{{ period.month }}</span>
            <span :class="period.reopenedAt ? 'led__reopened' : 'led__closed'">
              {{ period.reopenedAt ? t('ledger.reopened', { at: period.reopenedAt }) : t('ledger.closed', { at: period.closedAt }) }}
            </span>
            <span class="led__meta">{{ t('ledger.by', { who: period.closedBy }) }}</span>
          </li>
        </ul>
      </VtGlassPanel>
    </template>
  </AdminLayout>
</template>

<style scoped>
.led__title {
  margin: 0 0 var(--vt-space-5);
  font-family: var(--vt-font-display);
  font-size: var(--vt-fs-h2);
  font-weight: var(--vt-weight-semibold);
}

.led__provisional {
  margin: 0 0 var(--vt-space-2);
  color: var(--vt-color-warning);
}

.led__panel {
  display: flex;
  flex-direction: column;
  gap: var(--vt-space-3);
  margin-block: var(--vt-space-4);
  padding: var(--vt-space-4);
}

.led__head {
  display: flex;
  flex-wrap: wrap;
  justify-content: space-between;
  gap: var(--vt-space-3);
}

.led__heading {
  margin: 0;
  font-size: var(--vt-fs-body);
  font-weight: var(--vt-weight-semibold);
}

.led__link {
  color: var(--vt-accent);
}

.led__scroll {
  overflow-x: auto;
}

.led__periods {
  display: flex;
  flex-direction: column;
  gap: var(--vt-space-2);
  margin: 0;
  padding: 0;
  list-style: none;
}

.led__period {
  display: flex;
  flex-wrap: wrap;
  gap: var(--vt-space-3);
  align-items: baseline;
}

.led__code {
  font-family: var(--vt-font-mono);
}

.led__closed {
  color: var(--vt-text);
}

.led__reopened {
  color: var(--vt-color-warning);
}

.led__meta,
.led__empty {
  margin: 0;
  color: var(--vt-text-subtle);
  font-size: var(--vt-fs-body-sm);
}
</style>
