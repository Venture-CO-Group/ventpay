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

type State = 'active' | 'awaiting_customer' | 'recovered' | 'exhausted' | 'stopped'

type Row = {
  id: string
  billingDocumentId: string
  customerId: string
  customerName: string | null
  state: State
  attempts: number
  plannedAttempts: number
  nextAttemptAt: string | null
  lastFailureCode: string | null
  startedAt: string
  endedAt: string | null
}

const props = defineProps<
  {
    tenant: string | null
    state?: State | null
    processes: Row[]
    nextCursor?: string | null
  } & ListExtras
>()

const navigation = useListNavigation('/admin/dunning', 'dunning')

const { t } = useI18n()

const stateOptions: State[] = ['active', 'awaiting_customer', 'recovered', 'exhausted', 'stopped']

const moreHref = (): string => listHref('/admin/dunning', props.filters, { cursor: props.nextCursor ?? null })
</script>

<template>
  <AdminLayout>
    <Head :title="t('nav.dunning')" />

    <h1 class="dun__title">{{ t('nav.dunning') }}</h1>

    <p v-if="!tenant" class="dun__empty">{{ t('dashboard.pickTenant') }}</p>

    <template v-else>
      <ListToolbar
        kind="dunning"
        path="/admin/dunning"
        :filters="filters"
        :filter-fields="filterFields"
        :views="views"
        :active-view-id="activeViewId"
      />

      <nav class="dun__filters" :aria-label="t('dunning.filter')">
        <Link :href="listHref('/admin/dunning', filters, { state: null })" class="dun__filter" :aria-current="!state ? 'page' : undefined">{{ t('dunning.all') }}</Link>
        <Link
          v-for="option in stateOptions"
          :key="option"
          :href="listHref('/admin/dunning', filters, { state: option })"
          class="dun__filter"
          :aria-current="state === option ? 'page' : undefined"
        >
          {{ t(`dunningState.${option}`) }}
        </Link>
      </nav>

      <p v-if="!processes.length" class="dun__empty">{{ t('dunning.none') }}</p>

      <ul v-else class="dun__list">
        <li v-for="row in processes" :key="row.id">
          <VtGlassPanel class="dun__row">
            <div class="dun__who">
              <Link :href="`/admin/dunning/${row.id}`" class="dun__link">{{ row.customerName ?? t('dunning.unknownCustomer') }}</Link>
              <span class="dun__meta">{{ t('dunning.since', { date: row.startedAt }) }}</span>
              <ListOpenButton :name="row.customerName" @open="navigation.open(row.id)" />
            </div>
            <span class="dun__state" :data-state="row.state">{{ t(`dunningState.${row.state}`) }}</span>
            <div class="dun__progress">
              <span class="dun__value">{{ t('dunning.attempts', { done: row.attempts, planned: row.plannedAttempts }) }}</span>
              <span v-if="row.nextAttemptAt" class="dun__meta">{{ t('dunning.next', { at: row.nextAttemptAt }) }}</span>
              <span v-if="row.lastFailureCode" class="dun__meta dun__code">{{ row.lastFailureCode }}</span>
            </div>
          </VtGlassPanel>
        </li>
      </ul>

      <Link v-if="nextCursor" :href="moreHref()" class="dun__more">{{ t('dunning.more') }}</Link>

      <ListDrawer kind="dunning" :open="open" :drawer="drawer" @close="navigation.close()" />
    </template>
  </AdminLayout>
</template>

<style scoped>
.dun__title {
  margin: 0 0 var(--vt-space-5);
  font-family: var(--vt-font-display);
  font-size: var(--vt-type-display-l-size);
  font-weight: var(--vt-weight-semibold);
}

.dun__filters {
  display: flex;
  flex-wrap: wrap;
  gap: var(--vt-space-2);
  margin-block-end: var(--vt-space-5);
}

.dun__filter {
  padding: var(--vt-space-1) var(--vt-space-3);
  border-radius: var(--vt-radius-full);
  color: var(--vt-text-tertiary);
  font-size: var(--vt-type-body-m-size);
  text-decoration: none;
}

.dun__filter[aria-current='page'] {
  background: var(--vt-surface-1);
  color: var(--vt-text-primary);
}

.dun__list {
  display: flex;
  flex-direction: column;
  gap: var(--vt-space-3);
  margin: 0;
  padding: 0;
  list-style: none;
}

.dun__row {
  display: grid;
  grid-template-columns: minmax(0, 2fr) minmax(0, 1fr) minmax(0, 2fr);
  gap: var(--vt-space-4);
  align-items: center;
  padding: var(--vt-space-4);
}

.dun__who,
.dun__progress {
  display: flex;
  flex-direction: column;
  gap: var(--vt-space-1);
  min-inline-size: 0;
}

.dun__link {
  color: var(--vt-text-primary);
  font-weight: var(--vt-weight-semibold);
  text-decoration: none;
}

.dun__meta {
  color: var(--vt-text-tertiary);
  font-size: var(--vt-type-body-m-size);
}

.dun__code {
  font-family: var(--vt-font-mono);
}

.dun__value {
  font-variant-numeric: tabular-nums;
}

.dun__state {
  font-size: var(--vt-type-caption-size);
  letter-spacing: var(--vt-type-overline-tracking);
  text-transform: uppercase;
}

.dun__state[data-state='active'],
.dun__state[data-state='awaiting_customer'] { color: var(--vt-status-warning); }
.dun__state[data-state='recovered'] { color: var(--vt-status-success); }
.dun__state[data-state='exhausted'] { color: var(--vt-status-danger); }
.dun__state[data-state='stopped'] { color: var(--vt-text-secondary); }

.dun__empty {
  color: var(--vt-text-tertiary);
}

.dun__more {
  display: inline-block;
  margin-block-start: var(--vt-space-5);
  color: var(--vt-accent);
}

@media (max-width: 48rem) {
  .dun__row {
    grid-template-columns: minmax(0, 1fr);
  }
}
</style>
