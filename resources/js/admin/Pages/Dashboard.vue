<script setup lang="ts">
import { Head, Link, router } from '@inertiajs/vue3'
import {
  VtBadge,
  VtBanner,
  VtBarChart,
  VtButton,
  VtCard,
  VtCurrencyCard,
  VtEmptyState,
  VtFunnel,
  VtKeyValue,
  VtKpiHero,
  VtPageHeader,
  VtProgressBar,
  VtQuickActions,
  VtSparkline,
} from '@venture-co-group/ui'
import { computed, inject, ref } from 'vue'
import { useI18n } from 'vue-i18n'
import { UNREAD_ALARMS } from '../Composables/unreadAlarms'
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

// The bell's unread count, from the shell (M7.2): live with Reverb, polled without.
const unreadAlarms = inject(UNREAD_ALARMS, ref(0))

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

// The bar under a subscription state shows its share of the count — a count,
// not money, so the ratio is the progress bar's own scale.
const stateTone = (state: string): 'accent' | 'success' | 'warning' | 'danger' =>
  state === 'active' || state === 'trialing' ? 'success' : state === 'past_due' || state === 'unpaid' ? 'warning' : 'accent'
</script>

<template>
  <AdminLayout>
    <Head :title="t('dashboard.title')" />

    <VtPageHeader :title="t('dashboard.title')" :description="t('dashboard.lede')" />

    <!--
      NO TENANT, NO FIGURES. Everything below reads through row level
      security, which answers with nothing when no tenant is bound — so
      rendering the usual tiles here would show a confident, wrong zero.
    -->
    <VtCard v-if="!tenant" :title="t('dashboard.pickTenant')" :heading-level="2">
      <!--
        A plain form post, so this works without JavaScript and so the token
        the `web` group validates actually travels.
      -->
      <form method="post" action="/admin/tenant" class="dash__picker">
        <input type="hidden" name="_token" :value="csrf" />
        <ul class="dash__tenants">
          <li v-for="option in tenants ?? []" :key="option.id">
            <VtButton type="submit" variant="secondary" name="tenant" :value="option.id">
              {{ option.slug }}
              <!--
                HUMAN-QUEUE #80 (a): marked, not hidden and not blocked. The
                word travels, not only the tone.
              -->
              <VtBadge v-if="option.offboarded" tone="neutral">{{ t('dashboard.offboarded') }}</VtBadge>
            </VtButton>
          </li>
        </ul>
      </form>
    </VtCard>

    <template v-else-if="revenue && subscriptions && switches">
      <!--
        The notices come first, above every figure, because each one changes
        what the figures below mean.
      -->
      <div v-if="provisional || revenue.fxStale || revenue.unconvertible.length || unreadAlarms > 0" class="dash__notices">
        <VtBanner v-if="unreadAlarms > 0" tone="danger" role="status" data-testid="dashboard-alarms">{{ t('dashboard.alarmsOpen', { n: unreadAlarms }) }}</VtBanner>
        <VtBanner v-if="provisional" tone="warning" role="status">{{ t('notice.provisional') }}</VtBanner>
        <VtBanner v-if="revenue.fxStale" tone="warning" role="status">{{ t('notice.fxStale') }}</VtBanner>
        <VtBanner v-if="revenue.unconvertible.length" tone="warning" role="status">
          {{ t('notice.unconvertible', { currencies: revenue.unconvertible.join(', ') }) }}
        </VtBanner>
      </div>

      <div class="dash__grid">
        <div class="dash__main">
          <VtCard class="dash__herocard">
            <VtKpiHero v-if="hero" :label="t('dashboard.mrr')" :value="hero.mrr" :delta="delta" />
            <p v-if="hero" class="dash__meta dash__center">
              {{ t('dashboard.annualLine', { amount: hero.annual }) }}
              <template v-if="hero.delta"> · {{ t('dashboard.deltaOver', { amount: hero.delta.amount }) }}</template>
              · {{ t('dashboard.asOf', { moment: revenue.asOf }) }}
            </p>
            <VtQuickActions
              v-if="quickActions.length"
              class="dash__actions"
              :actions="quickActions"
              layout="grid"
              :label="t('dashboard.quickActions')"
              @action="goTo"
            />
          </VtCard>

          <section v-if="currencies?.length" :aria-label="t('dashboard.byCurrency')">
            <h2 class="dash__overline">{{ t('dashboard.byCurrency') }}</h2>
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

          <VtCard v-if="fx" :title="t('dashboard.fxAlerts')" :heading-level="2">
            <template v-if="fx.alerts.length" #badge>
              <VtBadge tone="warning">{{ t('dashboard.fxCount', { count: fx.alerts.length }) }}</VtBadge>
            </template>
            <p v-if="!fx.alerts.length" class="dash__meta">{{ t('dashboard.fxNone') }}</p>
            <div v-else class="dash__alerts">
              <VtBanner v-for="alert in fx.alerts" :key="`${alert.type}-${alert.currency}`" tone="warning" role="status">
                <template v-if="alert.type === 'move'">
                  <strong>{{ t('dashboard.fxMoveTitle', { currency: alert.currency, percent: alert.movePercent }) }}</strong>
                  · {{ t('dashboard.fxMoveBody', { limit: fx.stepPercent, date: alert.quoteDate }) }}
                </template>
                <template v-else-if="alert.quoteDate === null">
                  <strong>{{ t('dashboard.fxNeverTitle', { currency: alert.currency }) }}</strong>
                  · {{ t('dashboard.fxNeverBody') }}
                </template>
                <template v-else>
                  <strong>{{ t('dashboard.fxStaleTitle', { currency: alert.currency }) }}</strong>
                  · {{ t('dashboard.fxStaleBody', { date: alert.quoteDate, days: alert.ageDays, limit: fx.maxStaleDays }) }}
                </template>
              </VtBanner>
            </div>
          </VtCard>

          <VtCard :title="t('dashboard.switches')" :heading-level="2">
            <VtKeyValue v-for="(on, name) in switches" :key="name" :label="t(`switch.${name}`)">
              <!--
                The word, not only the tone: the one thing on this screen that
                says whether real money is moving.
              -->
              <VtBadge :tone="on ? 'success' : 'neutral'" :data-switch="name">{{ on ? t('switch.on') : t('switch.off') }}</VtBadge>
            </VtKeyValue>
          </VtCard>
        </div>

        <aside class="dash__aside">
          <VtCard v-if="hero" :title="t('dashboard.revenue30')" :heading-level="2">
            <p class="dash__meta dash__lead">{{ hero.revenue.total }}</p>
            <VtSparkline
              :points="hero.revenue.points"
              area
              marker
              :label="t('dashboard.revenueChart')"
              :empty-label="t('dashboard.noData')"
            />
          </VtCard>

          <VtCard :title="t('dashboard.stateBreakdown')" :heading-level="2">
            <p class="dash__meta dash__lead">
              {{ t('dashboard.subscriptions') }}: {{ subscriptions.total }} ·
              +{{ subscriptions.started }} {{ t('dashboard.started') }} ·
              −{{ subscriptions.ended }} {{ t('dashboard.ended') }}
            </p>
            <VtEmptyState v-if="Object.keys(subscriptions.byState).length === 0" :title="t('dashboard.noData')" icon="repeat" />
            <div v-for="(count, state) in subscriptions.byState" :key="state" class="dash__state">
              <VtKeyValue :label="stateLabel(String(state))" :value="count" />
              <VtProgressBar
                :value="count"
                :max="Math.max(subscriptions.total, 1)"
                :tone="stateTone(String(state))"
                :label="stateLabel(String(state))"
                :value-text="String(count)"
              />
            </div>
          </VtCard>

          <VtCard v-if="dunning" :title="t('dashboard.funnel')" :heading-level="2">
            <template v-if="canOpenDunning" #actions>
              <VtButton :as="Link" href="/admin/dunning" variant="ghost" size="sm" icon="chevron-right">{{ t('dashboard.funnelAll') }}</VtButton>
            </template>
            <p class="dash__meta dash__lead">
              {{ dunning.recoveryPercent === null ? t('dashboard.recoveryNone') : t('dashboard.recovery', { percent: dunning.recoveryPercent }) }}
            </p>
            <VtFunnel :stages="funnelStages" :label="t('dashboard.funnelLabel')" :conversion-label="t('dashboard.funnelConversion')" />
          </VtCard>

          <VtCard v-if="movement" :title="t('dashboard.movement')" :heading-level="2">
            <VtBarChart :series="movementSeries" :label="t('dashboard.movementChart')" :empty-label="t('dashboard.noData')" />
            <VtKeyValue :label="t('dashboard.movementNew')" :value="movement.new.formatted" />
            <VtKeyValue :label="t('dashboard.movementChurn')" :value="movement.churn.formatted" />
            <VtKeyValue :label="t('dashboard.movementNetLabel')" :value="movement.net.formatted" />
            <p class="dash__meta">{{ t('dashboard.movementNote') }}</p>
          </VtCard>
        </aside>
      </div>
    </template>
  </AdminLayout>
</template>

<style scoped>
.dash__notices,
.dash__alerts {
  display: grid;
  gap: var(--vt-space-3);
}

/* Figma "Pay · Home": the main column beside a narrower one. */
.dash__grid {
  display: grid;
  grid-template-columns: minmax(0, 2fr) minmax(0, 1fr);
  align-items: start;
  gap: var(--vt-space-6);
}

@media (max-width: 1199px) {
  .dash__grid {
    grid-template-columns: minmax(0, 1fr);
  }
}

.dash__main,
.dash__aside {
  display: flex;
  flex-direction: column;
  gap: var(--vt-space-6);
  min-inline-size: 0;
}

.dash__herocard :deep(.vt-card__body) {
  align-items: center;
  gap: var(--vt-space-5);
  padding-block: var(--vt-space-8);
}

.dash__center {
  text-align: center;
}

.dash__currencies {
  display: grid;
  grid-template-columns: repeat(auto-fit, minmax(min(100%, calc(var(--vt-space-8) * 6)), 1fr));
  gap: var(--vt-space-4);
}

.dash__overline {
  margin: 0 0 var(--vt-space-3);
  color: var(--vt-text-tertiary);
  font: var(--vt-type-overline);
  letter-spacing: var(--vt-type-overline-tracking);
  text-transform: uppercase;
}

.dash__meta {
  margin: 0;
  color: var(--vt-text-tertiary);
  font: var(--vt-type-caption);
}

.dash__lead {
  margin-block-start: calc(var(--vt-space-2) * -1);
}

.dash__state {
  display: flex;
  flex-direction: column;
  gap: var(--vt-space-2);
}

.dash__picker {
  margin: 0;
}

.dash__tenants {
  display: flex;
  flex-wrap: wrap;
  gap: var(--vt-space-3);
  margin: 0;
  padding: 0;
  list-style: none;
}

/* The quick actions span the hero card (the card centres its other children). */
.dash__actions {
  align-self: stretch;
}
</style>
