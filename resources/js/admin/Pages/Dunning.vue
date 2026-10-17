<script setup lang="ts">
import { Head, Link, router } from '@inertiajs/vue3'
import { VtAvatar, VtBadge, VtButton, VtCard, VtChip, VtEmptyState, VtPageHeader, VtProgressBar, type VtBadgeTone } from '@venture-co-group/ui'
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

/** The state filter: a chip per state, each a server visit (the list is paged on the server). */
function filterBy(option: State | null): void {
  router.visit(listHref('/admin/dunning', props.filters, { state: option }))
}

// The state as a word and a tone: colour never carries it alone.
const TONE: Record<State, VtBadgeTone> = { active: 'warning', awaiting_customer: 'info', recovered: 'success', exhausted: 'danger', stopped: 'neutral' }
const BAR: Record<State, 'accent' | 'success' | 'warning' | 'danger'> = { active: 'warning', awaiting_customer: 'accent', recovered: 'success', exhausted: 'danger', stopped: 'accent' }
</script>

<template>
  <AdminLayout>
    <Head :title="t('nav.dunning')" />

    <VtPageHeader :title="t('nav.dunning')" :description="t('dunning.lede')" />

    <VtEmptyState v-if="!tenant" :heading-level="2" :title="t('dashboard.pickTenant')" icon="building" />

    <template v-else>
      <ListToolbar
        kind="dunning"
        path="/admin/dunning"
        :filters="filters"
        :filter-fields="filterFields"
        :views="views"
        :active-view-id="activeViewId"
      />

      <div class="dun__filters" role="group" :aria-label="t('dunning.filter')">
        <VtChip :selected="!state" :aria-current="!state ? 'page' : undefined" @update:selected="filterBy(null)">{{ t('dunning.all') }}</VtChip>
        <VtChip
          v-for="option in stateOptions"
          :key="option"
          :selected="state === option"
          :aria-current="state === option ? 'page' : undefined"
          @update:selected="filterBy(option)"
        >
          {{ t(`dunningState.${option}`) }}
        </VtChip>
      </div>

      <VtEmptyState v-if="!processes.length" :heading-level="2" :title="t('dunning.none')" icon="refresh" />

      <ul v-else class="dun__list">
        <li v-for="row in processes" :key="row.id">
          <VtCard class="dun__card">
            <div class="dun__head">
              <VtAvatar :name="row.customerName ?? t('dunning.unknownCustomer')" size="md" />
              <div class="dun__who">
                <Link :href="`/admin/dunning/${row.id}`" class="dun__link">{{ row.customerName ?? t('dunning.unknownCustomer') }}</Link>
                <span class="dun__meta">
                  <template v-if="row.lastFailureCode"><code class="dun__code">{{ row.lastFailureCode }}</code> · </template>{{ t('dunning.since', { date: row.startedAt }) }}
                </span>
              </div>
              <VtBadge :tone="TONE[row.state]" :data-state="row.state">{{ t(`dunningState.${row.state}`) }}</VtBadge>
            </div>
            <VtProgressBar
              :value="row.attempts"
              :max="Math.max(row.plannedAttempts, 1)"
              :tone="BAR[row.state]"
              :label="t('dunning.attempts', { done: row.attempts, planned: row.plannedAttempts })"
              :value-text="t('dunning.attempts', { done: row.attempts, planned: row.plannedAttempts })"
            />
            <div class="dun__foot">
              <span class="dun__meta">
                {{ t('dunning.attempts', { done: row.attempts, planned: row.plannedAttempts }) }}<template v-if="row.nextAttemptAt"> · {{ t('dunning.next', { at: row.nextAttemptAt }) }}</template>
              </span>
              <ListOpenButton :name="row.customerName" @open="navigation.open(row.id)" />
            </div>
          </VtCard>
        </li>
      </ul>

      <VtButton v-if="nextCursor" :as="Link" :href="moreHref()" variant="secondary" class="dun__more">{{ t('dunning.more') }}</VtButton>

      <ListDrawer kind="dunning" :open="open" :drawer="drawer" @close="navigation.close()" />
    </template>
  </AdminLayout>
</template>

<style scoped>
.dun__filters {
  display: flex;
  flex-wrap: wrap;
  gap: var(--vt-space-2);
}

.dun__list {
  display: flex;
  flex-direction: column;
  gap: var(--vt-space-3);
  margin: 0;
  padding: 0;
  list-style: none;
}

.dun__card :deep(.vt-card__body) {
  display: flex;
  flex-direction: column;
  gap: var(--vt-space-4);
}

.dun__head {
  display: flex;
  align-items: center;
  gap: var(--vt-space-3);
}

.dun__who {
  display: flex;
  flex: 1;
  flex-direction: column;
  gap: var(--vt-space-1);
  min-inline-size: 0;
}

.dun__link {
  color: var(--vt-text-primary);
  font: var(--vt-type-body-s-medium);
  text-decoration: none;
}

.dun__link:hover {
  color: var(--vt-accent-hover);
}

.dun__meta {
  color: var(--vt-text-tertiary);
  font: var(--vt-type-caption);
}

.dun__code {
  font: var(--vt-type-mono-s);
}

.dun__foot {
  display: flex;
  flex-wrap: wrap;
  align-items: center;
  justify-content: space-between;
  gap: var(--vt-space-3);
}

.dun__more {
  align-self: flex-start;
}
</style>
