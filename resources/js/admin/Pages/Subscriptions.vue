<script setup lang="ts">
import { Head, Link, router } from '@inertiajs/vue3'
import { VtCard, VtChip, VtDataTable, VtEmptyState, VtPageHeader, type VtDataColumn } from '@venture-co-group/ui'
import { computed } from 'vue'
import { useI18n } from 'vue-i18n'
import AdminLayout from '../Layouts/AdminLayout.vue'
import MoneyRail, { type RailState } from '../Components/MoneyRail.vue'
import ListDrawer from '../Components/Lists/ListDrawer.vue'
import ListOpenButton from '../Components/Lists/ListOpenButton.vue'
import ListToolbar from '../Components/Lists/ListToolbar.vue'
import type { ListExtras } from '../Composables/lists'
import { listHref, useListNavigation } from '../Composables/useListNavigation'

type Row = {
  id: string
  // TYPED, NOT CAST. The first version said `state: string` and wrote
  // `:state="row.state as never"` at the call site — which is how the rail
  // came to be missing a state without `vue-tsc` saying a word. The cast
  // silenced the one check that would have caught it.
  state: RailState
  // The open dunning's attempt count, or null — the rail's pulse step.
  dunningStep: number | null
  currency: string
  intervalCount: number
  intervalUnit: 'day' | 'week' | 'month' | 'year'
  periodEnd: string
  cancelAtPeriodEnd: boolean
  endedAt: string | null
}

const props = defineProps<
  {
    tenant: string | null
    state?: string | null
    subscriptions: Row[]
    nextCursor?: string | null
  } & ListExtras
>()

const navigation = useListNavigation('/admin/subscriptions', 'subscriptions')

const { t } = useI18n()

// The states worth filtering by, in lifecycle order. Not every state the
// enum has: `incomplete_expired` is a dead end nobody browses to, and a
// filter list that mirrors an enum is a list nobody reads.
const stateOptions = ['trialing', 'active', 'past_due', 'unpaid', 'paused', 'canceled'] as const
const chooseState = (option: string | null): void => router.visit(listHref('/admin/subscriptions', props.filters, { state: option }))

// Unified UI v2 (Figma "Pay · Subscriptions"): one DataTable; the rail stays the state.
const columns = computed<VtDataColumn<Row>[]>(() => [
  { key: 'state', label: t('subscriptions.colState') },
  { key: 'intervalUnit', label: t('subscriptions.interval') },
  { key: 'periodEnd', label: t('subscriptions.periodEnd') },
])
</script>

<template>
  <AdminLayout>
    <Head :title="t('nav.subscriptions')" />

    <VtPageHeader :title="t('nav.subscriptions')" :description="t('subscriptions.lede')" />

    <VtEmptyState v-if="!tenant" :title="t('dashboard.pickTenant')" icon="repeat" :heading-level="2" />

    <template v-else>
      <ListToolbar
        kind="subscriptions"
        path="/admin/subscriptions"
        :filters="filters"
        :filter-fields="filterFields"
        :views="views"
        :active-view-id="activeViewId"
      />

      <div class="subs__filters" role="group" :aria-label="t('subscriptions.filter')">
        <VtChip :selected="!state" @update:selected="chooseState(null)">{{ t('subscriptions.all') }}</VtChip>
        <VtChip v-for="option in stateOptions" :key="option" :selected="state === option" @update:selected="chooseState(option)">
          {{ t(`state.${option}`) }}
        </VtChip>
      </div>

      <VtEmptyState v-if="!subscriptions.length" :title="t('subscriptions.none')" icon="repeat" :heading-level="2" />

      <VtCard v-else flush>
        <VtDataTable :columns="columns" :rows="subscriptions" row-key="id" role="region" :aria-label="t('nav.subscriptions')">
          <template #cell="{ row, column }">
            <div v-if="column.key === 'state'" class="subs__rail">
              <!--
                The state goes straight through. No condition, no threshold,
                no "past due for more than N days" — the rail shows what the
                subscription IS.
              -->
              <MoneyRail :state="row.state" :step="row.dunningStep ?? 0" />
              <ListOpenButton @open="navigation.open(row.id)" />
            </div>
            <span v-else-if="column.key === 'intervalUnit'">{{ t(`interval.${row.intervalUnit}`, row.intervalCount) }} · {{ row.currency }}</span>
            <span v-else class="subs__period">
              {{ row.periodEnd }}
              <!--
                A separate fact, not a state. A subscription set to end at
                period end is still active today — collapsing the two would
                lose exactly the difference somebody is scanning for.
              -->
              <span v-if="row.cancelAtPeriodEnd && !row.endedAt" class="subs__ending">{{ t('subscriptions.ending') }}: {{ t('subscriptions.atPeriodEnd') }}</span>
            </span>
          </template>
        </VtDataTable>
      </VtCard>

      <Link v-if="nextCursor" :href="listHref('/admin/subscriptions', props.filters, { cursor: nextCursor })" class="subs__more">
        {{ t('subscriptions.more') }}
      </Link>

      <ListDrawer kind="subscriptions" :open="open" :drawer="drawer" @close="navigation.close()" />
    </template>
  </AdminLayout>
</template>

<style scoped>
.subs__filters {
  display: flex;
  flex-wrap: wrap;
  gap: var(--vt-space-2);
}

.subs__rail {
  display: flex;
  flex-direction: column;
  align-items: flex-start;
  gap: var(--vt-space-1);
  min-inline-size: calc(var(--vt-space-12) * 5);
}

.subs__period {
  display: flex;
  flex-direction: column;
  gap: var(--vt-space-1);
}

.subs__ending {
  color: var(--vt-status-warning);
  font: var(--vt-type-caption);
}

.subs__more {
  align-self: flex-start;
  color: var(--vt-accent);
  font: var(--vt-type-body-s-medium);
}
</style>
