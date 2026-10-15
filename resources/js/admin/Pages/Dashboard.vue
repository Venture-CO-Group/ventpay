<script setup lang="ts">
import { Head, Link, router } from '@inertiajs/vue3'
import {
  VtBarChart,
  VtCard,
  VtCurrencyCard,
  VtFunnel,
  VtKpiHero,
  VtQuickActions,
  VtSparkline,
} from '@venture-co-group/ui'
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
  // NULL amikor nincs bérlő kiválasztva. A képernyő ilyenkor NEM nullát
  // mutat: minden szám a row level security mögül jön, ami kötetlen bérlő
  // mellett semmivel válaszol — egy magabiztos nulla annak, akinek pont az a
  // dolga, hogy észrevegye a nullát.
  tenant: string | null
  // `offboarded` HUMAN-QUEUE #80 (a): a kivezetett bérlő jelölve jelenik meg
  // a választóban — nem rejtve, nem tiltva a kiválasztása.
  tenants?: { id: string; slug: string; offboarded: boolean }[]
  revenue?: {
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
  subscriptions?: {
    byState: Record<string, number>
    total: number
    started: number
    ended: number
    activeAtWindowStart: number
    windowStart: string
    windowEnd: string
  }
  switches?: Record<string, boolean>
  provisional?: boolean
  hero?: {
    mrr: string
    annual: string
    delta: { direction: 'up' | 'down' | 'flat'; display: string; amount: string } | null
    revenue: { total: string; days: string[]; points: number[] }
  }
  currencies?: {
    currency: string
    amount: string
    atRisk: string
    ending: string
    hufEquivalent: string | null
    quoteDate: string | null
    stale: boolean
  }[]
  movement?: {
    new: Amount
    churn: Amount
    net: Amount
    unconvertible: string[]
    fxStale: boolean
  }
  dunning?: {
    stages: { key: string; count: number }[]
    recoveryPercent: number | null
  }
  fx?: {
    maxStaleDays: number
    stepPercent: string
    alerts: {
      type: 'stale' | 'move'
      currency: string
      quoteDate: string | null
      ageDays: number | null
      movePercent: string | null
    }[]
  }
  quickActions?: { id: string; href: string }[]
}>()

const { t, te } = useI18n()

// Read from the meta tag Laravel's own layouts use. Not a prop: a CSRF token
// in the page payload would be carried in `history.state` along with it.
const csrf = document.querySelector<HTMLMetaElement>('meta[name="csrf-token"]')?.content ?? ''

const delta = computed(() =>
  props.hero?.delta
    ? {
        direction: props.hero.delta.direction,
        display: props.hero.delta.display,
        srLabel: t(`dashboard.delta${props.hero.delta.direction === 'up' ? 'Up' : props.hero.delta.direction === 'down' ? 'Down' : 'Flat'}`),
      }
    : undefined,
)

const quickActions = computed(() =>
  (props.quickActions ?? []).map((a) => ({ id: a.id, label: t(`dashboard.action.${a.id}`) })),
)
const goTo = (id: string) => {
  const target = props.quickActions?.find((a) => a.id === id)
  if (target) router.visit(target.href)
}

// `value` scales a bar; `displayValue` is what the backend formatted. Churn is
// drawn below the axis by sign only — the sign is not arithmetic on money.
const movementSeries = computed(() =>
  props.movement
    ? [
        { label: t('dashboard.movementNew'), value: props.movement.new.minor, displayValue: props.movement.new.formatted },
        { label: t('dashboard.movementChurn'), value: -props.movement.churn.minor, displayValue: props.movement.churn.formatted },
      ]
    : [],
)

const funnelStages = computed(() =>
  (props.dunning?.stages ?? []).map((stage) => ({
    label: t(`dashboard.stage.${stage.key}`),
    count: stage.count,
    displayCount: String(stage.count),
  })),
)

const canOpenDunning = computed(() => (props.quickActions ?? []).some((a) => a.id === 'dunning'))

// A state the backend knows and the translations do not gets shown as itself
// rather than as a blank. An unlabelled row is a row somebody stops trusting.
const stateLabel = (state: string) => (te(`state.${state}`) ? t(`state.${state}`) : state)
</script>

<template>
  <AdminLayout>
    <Head :title="t('dashboard.title')" />

    <h1 class="dash__title">{{ t('dashboard.title') }}</h1>

    <!--
      NO TENANT, NO FIGURES. Everything below reads through row level
      security, which answers with nothing when no tenant is bound — so
      rendering the usual tiles here would show a confident, wrong zero.
    -->
    <form v-if="!tenant" method="post" action="/admin/tenant" class="dash__picker">
      <!--
        A plain form post, so this works without JavaScript and so the token
        the `web` group validates actually travels. Inertia would send it too,
        but a tenant switch that needs the SPA to be alive is a worse failure
        mode than one that does not.
      -->
      <input type="hidden" name="_token" :value="csrf" />
      <p class="dash__meta">{{ t('dashboard.pickTenant') }}</p>
      <ul class="dash__tenants">
        <li v-for="option in tenants ?? []" :key="option.id">
          <button type="submit" name="tenant" :value="option.id" class="dash__tenant">
            {{ option.slug }}
            <!--
              HUMAN-QUEUE #80 (a): marked, not hidden and not blocked — the
              owner's decision keeps the tenant selectable, read-only screens
              keep working on it, only the money-moving writes refuse. The
              word travels, not only the colour (same rule as the switches
              below): a colour-blind reader needs this exactly as much.
            -->
            <span v-if="option.offboarded" class="dash__flag dash__flag--off">
              {{ t('dashboard.offboarded') }}
            </span>
          </button>
        </li>
      </ul>
    </form>

    <template v-else-if="revenue && subscriptions && switches">

    <!--
      The notices come first, above every figure, because each one changes
      what the figures below mean. Underneath them they would be a footnote
      to a number somebody has already read.
    -->
    <p v-if="tenant && provisional" class="dash__notice dash__notice--warn" role="status">
      {{ t('notice.provisional') }}
    </p>
    <p v-if="tenant && revenue?.fxStale" class="dash__notice dash__notice--warn" role="status">
      {{ t('notice.fxStale') }}
    </p>
    <p v-if="tenant && revenue?.unconvertible.length" class="dash__notice dash__notice--warn" role="status">
      {{ t('notice.unconvertible', { currencies: (revenue?.unconvertible ?? []).join(', ') }) }}
    </p>

    <VtKpiHero
      v-if="hero"
      class="dash__hero"
      :label="t('dashboard.mrr')"
      :value="hero.mrr"
      :delta="delta"
    >
      <template #sparkline>
        <p class="dash__label">{{ t('dashboard.revenue30') }} · {{ hero.revenue.total }}</p>
        <VtSparkline
          :points="hero.revenue.points"
          area
          marker
          :label="t('dashboard.revenueChart')"
          :empty-label="t('dashboard.noData')"
        />
      </template>
    </VtKpiHero>
    <p v-if="hero" class="dash__meta dash__hero-meta">
      {{ t('dashboard.annualLine', { amount: hero.annual }) }}
      <template v-if="hero.delta">
        · {{ t('dashboard.deltaOver', { amount: hero.delta.amount }) }}
      </template>
      · {{ t('dashboard.asOf', { moment: revenue.asOf }) }}
    </p>

    <VtQuickActions
      v-if="quickActions.length"
      class="dash__section"
      :actions="quickActions"
      layout="row"
      :label="t('dashboard.quickActions')"
      @action="goTo"
    />

    <section v-if="currencies?.length" class="dash__section" :aria-label="t('dashboard.byCurrency')">
      <h2 class="dash__heading">{{ t('dashboard.byCurrency') }}</h2>
      <div class="dash__currencies">
        <div v-for="card in currencies" :key="card.currency" class="dash__currency">
          <VtCurrencyCard
            :currency="card.currency"
            :amount="card.amount"
            :huf-equivalent="card.hufEquivalent ?? undefined"
            :stale-fx="card.stale"
            :stale-label="t('dashboard.staleRate')"
          />
          <p class="dash__meta">
            {{ t('dashboard.cardAtRisk', { amount: card.atRisk }) }} ·
            {{ t('dashboard.cardEnding', { amount: card.ending }) }}
          </p>
          <p v-if="card.quoteDate" class="dash__meta">{{ t('dashboard.cardQuote', { date: card.quoteDate }) }}</p>
          <p v-else-if="card.stale" class="dash__meta">{{ t('dashboard.cardNoEquivalent') }}</p>
        </div>
      </div>
    </section>

    <div class="dash__charts">
      <VtCard v-if="movement" class="dash__tile">
        <h2 class="dash__heading">{{ t('dashboard.movement') }}</h2>
        <VtBarChart
          :series="movementSeries"
          :label="t('dashboard.movementChart')"
          :empty-label="t('dashboard.noData')"
        />
        <p class="dash__meta">{{ t('dashboard.movementNet', { amount: movement.net.formatted }) }}</p>
        <p class="dash__meta">{{ t('dashboard.movementNote') }}</p>
      </VtCard>

      <VtCard v-if="dunning" class="dash__tile">
        <h2 class="dash__heading">{{ t('dashboard.funnel') }}</h2>
        <VtFunnel
          :stages="funnelStages"
          :label="t('dashboard.funnelLabel')"
          :conversion-label="t('dashboard.funnelConversion')"
        />
        <p class="dash__meta">
          {{
            dunning.recoveryPercent === null
              ? t('dashboard.recoveryNone')
              : t('dashboard.recovery', { percent: dunning.recoveryPercent })
          }}
        </p>
        <Link v-if="canOpenDunning" href="/admin/dunning" class="dash__link">{{ t('dashboard.funnelAll') }}</Link>
      </VtCard>
    </div>

    <VtCard v-if="fx" class="dash__tile dash__section">
      <h2 class="dash__heading">
        {{ t('dashboard.fxAlerts') }}
        <span v-if="fx.alerts.length" class="dash__flag dash__flag--warn">
          {{ t('dashboard.fxCount', { count: fx.alerts.length }) }}
        </span>
      </h2>
      <p v-if="!fx.alerts.length" class="dash__meta">{{ t('dashboard.fxNone') }}</p>
      <ul v-else class="dash__alerts">
        <li
          v-for="alert in fx.alerts"
          :key="`${alert.type}-${alert.currency}`"
          class="dash__notice dash__notice--warn"
          role="status"
        >
          <template v-if="alert.type === 'move'">
            <strong>{{ t('dashboard.fxMoveTitle', { currency: alert.currency, percent: alert.movePercent }) }}</strong>
            <span class="dash__meta">
              {{ t('dashboard.fxMoveBody', { limit: fx.stepPercent, date: alert.quoteDate }) }}
            </span>
          </template>
          <template v-else-if="alert.quoteDate === null">
            <strong>{{ t('dashboard.fxNeverTitle', { currency: alert.currency }) }}</strong>
            <span class="dash__meta">{{ t('dashboard.fxNeverBody') }}</span>
          </template>
          <template v-else>
            <strong>{{ t('dashboard.fxStaleTitle', { currency: alert.currency }) }}</strong>
            <span class="dash__meta">
              {{
                t('dashboard.fxStaleBody', {
                  date: alert.quoteDate,
                  days: alert.ageDays,
                  limit: fx.maxStaleDays,
                })
              }}
            </span>
          </template>
        </li>
      </ul>
    </VtCard>

    <section class="dash__section">
      <h2 class="dash__heading">{{ t('dashboard.stateBreakdown') }}</h2>
      <p class="dash__meta">
        {{ t('dashboard.subscriptions') }}: {{ subscriptions.total }} ·
        +{{ subscriptions.started }} {{ t('dashboard.started') }} ·
        −{{ subscriptions.ended }} {{ t('dashboard.ended') }}
      </p>
      <dl class="dash__states">
        <div v-for="(count, state) in subscriptions.byState" :key="state" class="dash__state">
          <dt class="dash__label">{{ stateLabel(String(state)) }}</dt>
          <dd class="dash__state-count">{{ count }}</dd>
        </div>
      </dl>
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
    </template>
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

.dash__hero {
  margin-block-end: var(--vt-space-2);
}

.dash__hero-meta {
  margin: 0 0 var(--vt-space-5);
}

.dash__currencies {
  display: grid;
  grid-template-columns: repeat(auto-fit, minmax(min(100%, var(--vt-space-32)), 1fr));
  gap: var(--vt-space-4);
}

.dash__charts {
  display: grid;
  grid-template-columns: repeat(auto-fit, minmax(min(100%, var(--vt-space-32)), 1fr));
  gap: var(--vt-space-4);
  margin-block-end: var(--vt-space-6);
}

.dash__alerts {
  display: grid;
  gap: var(--vt-space-2);
  margin: 0;
  padding: 0;
  list-style: none;
}

.dash__link {
  color: var(--vt-accent);
  font-size: var(--vt-fs-body-sm);
}

.dash__flag--warn {
  background: var(--vt-surface);
  color: var(--vt-color-warning);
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
  /* TODO @venture-co-group/design: --vt-on-success — this surface has no
     contrast-safe text token of its own (HUMAN-QUEUE #98). `--vt-color-neutral-0`
     is a stand-in, not a decision: it happens to read on today's success
     colour, and nothing ties the two together if either one moves. */
  color: var(--vt-color-neutral-0);
}

.dash__flag--off {
  background: var(--vt-surface);
  color: var(--vt-text-muted);
}
</style>
