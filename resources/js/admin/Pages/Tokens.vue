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
</script>

<template>
  <AdminLayout>
    <Head :title="t('nav.tokens')" />

    <h1 class="tok__title">{{ t('nav.tokens') }}</h1>

    <p v-if="!tenant" class="tok__meta">{{ t('dashboard.pickTenant') }}</p>

    <template v-else>
      <ListToolbar
        kind="tokens"
        path="/admin/tokens"
        :filters="filters"
        :filter-fields="filterFields"
        :views="views"
        :active-view-id="activeViewId"
      />

      <p v-if="!wallets.length" class="tok__meta">{{ t('tokens.none') }}</p>

      <ul v-else class="tok__list">
        <li v-for="row in wallets" :key="row.id">
          <VtGlassPanel class="tok__row">
            <div class="tok__who">
              <Link :href="`/admin/tokens/${row.id}`" class="tok__link">{{ row.customerName ?? t('tokens.unknownCustomer') }}</Link>
              <span class="tok__meta tok__code">{{ row.productKey }}</span>
              <ListOpenButton :name="row.customerName" @open="navigation.open(row.id)" />
            </div>
            <span class="tok__balance" :data-negative="row.balance < 0">{{ t('tokens.balance', { n: row.balance }) }}</span>
            <div class="tok__limits">
              <span v-if="row.overdraftLimit > 0" class="tok__meta">{{ t('tokens.overdraft', { n: row.overdraftLimit }) }}</span>
              <span v-if="row.lowBalance" class="tok__low">{{ t('tokens.low') }}</span>
            </div>
          </VtGlassPanel>
        </li>
      </ul>

      <Link v-if="nextCursor" :href="listHref('/admin/tokens', props.filters, { cursor: nextCursor })" class="tok__more">{{ t('tokens.more') }}</Link>

      <ListDrawer kind="tokens" :open="open" :drawer="drawer" @close="navigation.close()" />
    </template>
  </AdminLayout>
</template>

<style scoped>
.tok__title {
  margin: 0 0 var(--vt-space-5);
  font-family: var(--vt-font-display);
  font-size: var(--vt-type-display-l-size);
  font-weight: var(--vt-weight-semibold);
}

.tok__list {
  display: flex;
  flex-direction: column;
  gap: var(--vt-space-3);
  margin: 0;
  padding: 0;
  list-style: none;
}

.tok__row {
  display: grid;
  grid-template-columns: minmax(0, 2fr) minmax(0, 1fr) minmax(0, 1fr);
  gap: var(--vt-space-4);
  align-items: center;
  padding: var(--vt-space-4);
}

.tok__who,
.tok__limits {
  display: flex;
  flex-direction: column;
  gap: var(--vt-space-1);
  min-inline-size: 0;
}

.tok__link {
  color: var(--vt-text-primary);
  font-weight: var(--vt-weight-semibold);
  text-decoration: none;
}

.tok__code,
.tok__balance {
  font-family: var(--vt-font-mono);
  font-variant-numeric: tabular-nums;
}

.tok__balance[data-negative='true'] {
  color: var(--vt-status-danger);
}

.tok__low {
  color: var(--vt-status-warning);
  font-size: var(--vt-type-body-m-size);
}

.tok__meta {
  margin: 0;
  color: var(--vt-text-tertiary);
  font-size: var(--vt-type-body-m-size);
}

.tok__more {
  display: inline-block;
  margin-block-start: var(--vt-space-5);
  color: var(--vt-accent);
}

@media (max-width: 48rem) {
  .tok__row {
    grid-template-columns: minmax(0, 1fr);
  }
}
</style>
