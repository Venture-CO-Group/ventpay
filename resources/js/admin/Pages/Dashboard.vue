<script setup lang="ts">
import { Head } from '@inertiajs/vue3'
import { VtCard, VtTable } from '@venture-co-group/ui'
import { computed } from 'vue'
import { useI18n } from 'vue-i18n'
import AdminLayout from '../Layouts/AdminLayout.vue'

/**
 * Amounts arrive formatted. Nothing here divides, multiplies or rounds one —
 * `minor` exists so a bar can be scaled and for no other purpose (CLAUDE.md
 * §11: the front end does not calculate money).
 */
type Amount = { formatted: string; minor: number; currency: string }

const props = defineProps<{
  revenue: {
    asOf: string
    monthly: Amount
    annual: Amount
    byCurrency: Record<string, Amount>
    atRisk: Record<string, Amount>
    ending: Record<string, Amount>
    unconvertible: string[]
    fxQuoteDate: string | null
    fxStale: boolean
  }
  subscriptions: {
    byState: Record<string, number>
    total: number
    started: number
    ended: number
    activeAtWindowStart: number
    windowStart: string
    windowEnd: string
  }
  switches: Record<string, boolean>
  provisional: boolean
}>()

const { t, te } = useI18n()

const currencyRows = computed(() =>
  Object.entries(props.revenue.byCurrency).map(([currency, amount]) => ({
    currency,
    monthly: amount.formatted,
    atRisk: props.revenue.atRisk[currency]?.formatted ?? '—',
    ending: props.revenue.ending[currency]?.formatted ?? '—',
  })),
)

const currencyColumns = [
  { key: 'currency', label: 'currency' },
  { key: 'monthly', label: 'monthly' },
  { key: 'atRisk', label: 'atRisk' },
  { key: 'ending', label: 'ending' },
] as const

// A state the backend knows and the translations do not gets shown as itself
// rather than as a blank. An unlabelled row is a row somebody stops trusting.
const stateLabel = (state: string) => (te(`state.${state}`) ? t(`state.${state}`) : state)
</script>

<template>
  <AdminLayout>
    <Head :title="t('dashboard.title')" />

    <h1 class="dash__title">{{ t('dashboard.title') }}</h1>

    <!--
      The notices come first, above every figure, because each one changes
      what the figures below mean. Underneath them they would be a footnote
      to a number somebody has already read.
    -->
    <p v-if="provisional" class="dash__notice dash__notice--warn" role="status">
      {{ t('notice.provisional') }}
    </p>
    <p v-if="revenue.fxStale" class="dash__notice dash__notice--warn" role="status">
      {{ t('notice.fxStale') }}
    </p>
    <p v-if="revenue.unconvertible.length" class="dash__notice dash__notice--warn" role="status">
      {{ t('notice.unconvertible', { currencies: revenue.unconvertible.join(', ') }) }}
    </p>

    <div class="dash__grid">
      <VtCard class="dash__tile">
        <p class="dash__label">{{ t('dashboard.monthly') }}</p>
        <p class="dash__figure">{{ revenue.monthly.formatted }}</p>
        <p class="dash__meta">{{ t('dashboard.asOf', { moment: revenue.asOf }) }}</p>
      </VtCard>

      <VtCard class="dash__tile">
        <p class="dash__label">{{ t('dashboard.annual') }}</p>
        <p class="dash__figure">{{ revenue.annual.formatted }}</p>
      </VtCard>

      <VtCard class="dash__tile">
        <p class="dash__label">{{ t('dashboard.subscriptions') }}</p>
        <p class="dash__figure">{{ subscriptions.total }}</p>
        <p class="dash__meta">
          +{{ subscriptions.started }} {{ t('dashboard.started') }} ·
          −{{ subscriptions.ended }} {{ t('dashboard.ended') }}
        </p>
      </VtCard>
    </div>

    <section class="dash__section">
      <h2 class="dash__heading">{{ t('dashboard.subscriptions') }}</h2>
      <dl class="dash__states">
        <div v-for="(count, state) in subscriptions.byState" :key="state" class="dash__state">
          <dt class="dash__label">{{ stateLabel(String(state)) }}</dt>
          <dd class="dash__state-count">{{ count }}</dd>
        </div>
      </dl>
    </section>

    <section v-if="currencyRows.length" class="dash__section">
      <h2 class="dash__heading">{{ t('dashboard.byCurrency') }}</h2>
      <VtTable
        :columns="currencyColumns.map((c) => ({ ...c, label: t(`dashboard.${c.label}`) }))"
        :rows="currencyRows"
        :caption="t('dashboard.byCurrency')"
        glass
      />
    </section>

    <section class="dash__section">
      <h2 class="dash__heading">{{ t('dashboard.switches') }}</h2>
      <ul class="dash__switches">
        <li v-for="(on, name) in switches" :key="name" class="dash__switch">
          <span class="dash__label">{{ t(`switch.${name}`) }}</span>
          <!--
            The word, not only the colour. Colour alone would make the one
            thing on this screen that says whether real money is moving
            invisible to a colour-blind reader.
          -->
          <span :class="['dash__flag', on ? 'dash__flag--on' : 'dash__flag--off']">
            {{ on ? t('switch.on') : t('switch.off') }}
          </span>
        </li>
      </ul>
    </section>
  </AdminLayout>
</template>

<style scoped>
.dash__title {
  margin: 0 0 var(--vt-space-5);
  font-family: var(--vt-font-display);
  font-size: var(--vt-fs-h2);
  font-weight: var(--vt-weight-semibold);
}

.dash__notice {
  margin: 0 0 var(--vt-space-3);
  padding: var(--vt-space-3) var(--vt-space-4);
  border-radius: var(--vt-radius-md);
  font-size: var(--vt-fs-body-sm);
}

.dash__notice--warn {
  background: var(--vt-surface);
  border-inline-start: var(--vt-space-1) solid var(--vt-color-warning);
  color: var(--vt-text);
}

.dash__grid {
  display: grid;
  grid-template-columns: repeat(auto-fit, minmax(min(100%, var(--vt-space-32)), 1fr));
  gap: var(--vt-space-4);
  margin-block-end: var(--vt-space-6);
}

.dash__tile {
  padding: var(--vt-space-5);
}

.dash__label {
  margin: 0;
  color: var(--vt-text-muted);
  font-size: var(--vt-fs-caption);
  letter-spacing: var(--vt-tracking-wide);
  text-transform: uppercase;
}

.dash__figure {
  margin: var(--vt-space-2) 0 0;
  font-family: var(--vt-font-display);
  font-size: var(--vt-fs-h3);
  font-variant-numeric: tabular-nums;
}

.dash__meta {
  margin: var(--vt-space-2) 0 0;
  color: var(--vt-text-subtle);
  font-size: var(--vt-fs-body-sm);
}

.dash__section {
  margin-block-end: var(--vt-space-6);
}

.dash__heading {
  margin: 0 0 var(--vt-space-3);
  font-size: var(--vt-fs-h5);
  font-weight: var(--vt-weight-semibold);
}

.dash__states {
  display: flex;
  flex-wrap: wrap;
  gap: var(--vt-space-5);
  margin: 0;
}

.dash__state {
  min-inline-size: 0;
}

.dash__state-count {
  margin: var(--vt-space-1) 0 0;
  font-size: var(--vt-fs-h4);
  font-variant-numeric: tabular-nums;
}

.dash__switches {
  display: flex;
  flex-wrap: wrap;
  gap: var(--vt-space-4);
  margin: 0;
  padding: 0;
  list-style: none;
}

.dash__switch {
  display: flex;
  align-items: center;
  gap: var(--vt-space-2);
}

.dash__flag {
  padding: var(--vt-space-1) var(--vt-space-2);
  border-radius: var(--vt-radius-full);
  font-size: var(--vt-fs-caption);
}

.dash__flag--on {
  background: var(--vt-color-success);
  color: var(--vt-color-neutral-0);
}

.dash__flag--off {
  background: var(--vt-surface);
  color: var(--vt-text-muted);
}
</style>
