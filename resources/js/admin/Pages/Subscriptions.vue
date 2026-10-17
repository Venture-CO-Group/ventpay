<script setup lang="ts">
import { Head, Link } from '@inertiajs/vue3'
import { VtGlassPanel } from '@venture-co-group/ui'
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
</script>

<template>
  <AdminLayout>
    <Head :title="t('nav.subscriptions')" />

    <h1 class="subs__title">{{ t('nav.subscriptions') }}</h1>

    <p v-if="!tenant" class="subs__empty">{{ t('dashboard.pickTenant') }}</p>

    <template v-else>
      <ListToolbar
        kind="subscriptions"
        path="/admin/subscriptions"
        :filters="filters"
        :filter-fields="filterFields"
        :views="views"
        :active-view-id="activeViewId"
      />

      <nav class="subs__filters" :aria-label="t('subscriptions.filter')">
        <Link :href="listHref('/admin/subscriptions', filters, { state: null })" class="subs__filter" :aria-current="!state ? 'page' : undefined">
          {{ t('subscriptions.all') }}
        </Link>
        <Link
          v-for="option in stateOptions"
          :key="option"
          :href="listHref('/admin/subscriptions', filters, { state: option })"
          class="subs__filter"
          :aria-current="state === option ? 'page' : undefined"
        >
          {{ t(`state.${option}`) }}
        </Link>
      </nav>

      <p v-if="!subscriptions.length" class="subs__empty">{{ t('subscriptions.none') }}</p>

      <ul v-else class="subs__list">
        <li v-for="row in subscriptions" :key="row.id">
          <VtGlassPanel class="subs__row">
            <div class="subs__rail">
              <!--
                The state goes straight through. No condition, no threshold,
                no "past due for more than N days" — the rail shows what the
                subscription IS.
              -->
              <MoneyRail :state="row.state" :step="row.dunningStep ?? 0" />
              <ListOpenButton @open="navigation.open(row.id)" />
            </div>

            <dl class="subs__facts">
              <div class="subs__fact">
                <dt class="subs__label">{{ t('subscriptions.interval') }}</dt>
                <dd class="subs__value">{{ t(`interval.${row.intervalUnit}`, row.intervalCount) }} · {{ row.currency }}</dd>
              </div>
              <div class="subs__fact">
                <dt class="subs__label">{{ t('subscriptions.periodEnd') }}</dt>
                <dd class="subs__value">{{ row.periodEnd }}</dd>
              </div>
              <div v-if="row.cancelAtPeriodEnd && !row.endedAt" class="subs__fact">
                <dt class="subs__label">{{ t('subscriptions.ending') }}</dt>
                <!--
                  A separate fact, not a state. A subscription set to end at
                  period end is still active today — collapsing the two would
                  lose exactly the difference somebody is scanning for.
                -->
                <dd class="subs__value">{{ t('subscriptions.atPeriodEnd') }}</dd>
              </div>
            </dl>
          </VtGlassPanel>
        </li>
      </ul>

      <Link v-if="nextCursor" :href="listHref('/admin/subscriptions', props.filters, { cursor: nextCursor })" class="subs__more">
        {{ t('subscriptions.more') }}
      </Link>

      <ListDrawer kind="subscriptions" :open="open" :drawer="drawer" @close="navigation.close()" />
    </template>
  </AdminLayout>
</template>

<style scoped>
.subs__title {
  margin: 0 0 var(--vt-space-5);
  font-family: var(--vt-font-display);
  font-size: var(--vt-type-display-l-size);
  font-weight: var(--vt-weight-semibold);
}

.subs__filters {
  display: flex;
  flex-wrap: wrap;
  gap: var(--vt-space-2);
  margin-block-end: var(--vt-space-5);
}

.subs__filter {
  padding: var(--vt-space-1) var(--vt-space-3);
  border-radius: var(--vt-radius-full);
  color: var(--vt-text-tertiary);
  font-size: var(--vt-type-body-m-size);
  text-decoration: none;
}

.subs__filter[aria-current='page'] {
  background: var(--vt-surface-1);
  color: var(--vt-text-primary);
}

.subs__list {
  display: flex;
  flex-direction: column;
  gap: var(--vt-space-3);
  margin: 0;
  padding: 0;
  list-style: none;
}

.subs__row {
  display: grid;
  grid-template-columns: minmax(0, 2fr) minmax(0, 3fr);
  gap: var(--vt-space-4);
  align-items: center;
  padding: var(--vt-space-4);
}

.subs__rail {
  min-inline-size: 0;
}

.subs__facts {
  display: flex;
  flex-wrap: wrap;
  gap: var(--vt-space-5);
  margin: 0;
}

.subs__label {
  margin: 0;
  color: var(--vt-text-secondary);
  font-size: var(--vt-type-caption-size);
  letter-spacing: var(--vt-type-overline-tracking);
  text-transform: uppercase;
}

.subs__value {
  margin: var(--vt-space-1) 0 0;
  font-variant-numeric: tabular-nums;
}

.subs__empty {
  color: var(--vt-text-tertiary);
}

.subs__more {
  display: inline-block;
  margin-block-start: var(--vt-space-5);
  color: var(--vt-accent);
}

@media (max-width: 48rem) {
  .subs__row {
    grid-template-columns: minmax(0, 1fr);
  }
}
</style>
