<script setup lang="ts">
import { VtGlowLine } from '@venture-co-group/ui'
import { computed } from 'vue'
import { useI18n } from 'vue-i18n'

/**
 * The money rail (specifikáció 20.2) — ventPay's signature element.
 *
 * TWO LIFECYCLES, ONE SHAPE. A subscription runs
 * `trial → active → dunning → canceled`; a payment runs from waiting for a
 * method, through processing, to settled or failed. The rail draws whichever
 * it is given, because both answer the same question — how far along is
 * this, and is it in trouble.
 *
 * THE STATE COMES FROM THE RECORD, NOT FROM HERE (`.claude/rules/frontend.md`).
 * The component MAPS the state it is given; it never decides what a
 * subscription or a payment is. A rail with its own opinion is a second
 * source of truth for the one thing a person is looking at it to learn.
 *
 * MOVEMENT NEVER CARRIES INFORMATION ALONE. Every state has a word, a
 * position and a tone; the animation only makes an already-visible state
 * more noticeable. Under `prefers-reduced-motion` it stops and NOTHING is
 * lost.
 */

/**
 * EVERY `SubscriptionState` CASE — a contract test ties this union to the
 * PHP enum. The first version listed seven of the eight; `incomplete_expired`
 * fell through every `switch`, and a dead subscription was drawn as a new one
 * in the healthy colour.
 */
export type RailState =
  | 'incomplete'
  | 'incomplete_expired'
  | 'trialing'
  | 'active'
  | 'past_due'
  | 'unpaid'
  | 'paused'
  | 'canceled'

/** EVERY `PaymentState` CASE — tied to the PHP enum the same way. */
export type PaymentRailState =
  | 'requires_payment_method'
  | 'requires_confirmation'
  | 'requires_action'
  | 'processing'
  | 'succeeded'
  | 'failed'
  | 'canceled'
  | 'unknown'

type Tone = 'accent' | 'warning' | 'danger' | 'muted'
type Mark = { position: 0 | 25 | 40 | 60 | 80 | 100; tone: Tone; broken?: true }

/**
 * TABLES, NOT SWITCHES. A `Record<State, Mark>` makes the compiler refuse a
 * state without a position or a tone — the check the first version lacked,
 * where a missing `case` meant "marker at zero, healthy colour". The
 * position is the ORDER of the lifecycle, not a measurement: further right
 * means further through.
 */
const subscriptionRail: Record<RailState, Mark> = {
  // Both at the start: neither ever began. The tone and the word separate them.
  incomplete: { position: 0, tone: 'accent' },
  incomplete_expired: { position: 0, tone: 'muted' },
  trialing: { position: 25, tone: 'accent' },
  // Paused is not active: behind it, and not in the healthy colour.
  paused: { position: 40, tone: 'muted' },
  active: { position: 60, tone: 'accent' },
  past_due: { position: 80, tone: 'warning' },
  // Exhausted dunning: entitlement withdrawn — the line BREAKS, a shape and
  // not only a colour, for a reader who cannot tell red from amber.
  unpaid: { position: 100, tone: 'danger', broken: true },
  canceled: { position: 100, tone: 'muted' },
}

const paymentRail: Record<PaymentRailState, Mark> = {
  // Also where a payment lands after a DECLINED card — trouble, not neutral.
  requires_payment_method: { position: 0, tone: 'warning' },
  requires_confirmation: { position: 0, tone: 'accent' },
  // The customer has to act (3-D Secure, a bank redirect): work for someone.
  requires_action: { position: 25, tone: 'warning' },
  processing: { position: 60, tone: 'accent' },
  succeeded: { position: 100, tone: 'accent' },
  failed: { position: 100, tone: 'danger', broken: true },
  canceled: { position: 100, tone: 'muted' },
  // The outcome is not known — a timeout, a provider silence. Not success,
  // and said in the warning colour until reconciliation settles it.
  unknown: { position: 60, tone: 'warning' },
}

const props = withDefaults(
  defineProps<{
    state: RailState | PaymentRailState
    lifecycle?: 'subscription' | 'payment'
    /**
     * Which dunning attempt this is, for a past-due subscription — the pulse
     * quickens with it (specifikáció 20.2). NOTHING PASSES IT YET:
     * `DunningProcesses` has no per-subscription read; the dunning screen
     * (M5.1c-3) brings one. Until then a past-due rail pulses at step 1 —
     * slower than the truth for some, never faster.
     */
    step?: number
    label?: string
  }>(),
  { lifecycle: 'subscription', step: 0, label: undefined },
)

const { t } = useI18n()

/**
 * The mark for this state. A state from the OTHER lifecycle is not a quiet
 * miss: it is a caller bug, drawn as unknown in the warning colour rather
 * than as a healthy line at zero.
 */
const mark = computed<Mark>(() => {
  const table: Record<string, Mark> = props.lifecycle === 'payment' ? paymentRail : subscriptionRail

  // Own keys only: a plain object answers `constructor` from its prototype.
  const found = Object.hasOwn(table, props.state) ? table[props.state] : undefined

  return found ?? { position: 60, tone: 'warning' }
})

const progress = computed(() => mark.value.position)
const tone = computed(() => mark.value.tone)
const broken = computed(() => mark.value.broken === true)

/**
 * The pulse period, shortening as the dunning step climbs.
 *
 * Floored, because a pulse fast enough to flicker is a hazard rather than a
 * signal — and beyond the fourth attempt the message is the same anyway:
 * this one is nearly out of road.
 */
const pulseStep = computed(() => {
  if (props.state !== 'past_due') {
    return undefined
  }

  // A DATA ATTRIBUTE, not an inline style. The obvious form is
  // `:style="{ animationDuration: … }"` — and that is a hardcoded value
  // wearing a binding, which the token contract test forbids for the same
  // reason it forbids the literal: the duration would live in a component
  // instead of in the design system.
  return String(Math.min(Math.max(props.step, 1), 4))
})

const stateLabel = computed(() =>
  props.label ?? t(props.lifecycle === 'payment' ? `paymentState.${props.state}` : `state.${props.state}`),
)
</script>

<template>
  <div
    class="rail"
    :class="[`rail--${tone}`, { 'rail--broken': broken }]"
    role="img"
    :aria-label="t('rail.aria', { state: stateLabel })"
  >
    <div class="rail__line">
      <VtGlowLine class="rail__glow" :animated="!broken" :data-step="pulseStep" />
      <span class="rail__marker" :data-progress="progress" />
    </div>

    <!--
      THE WORD, ALWAYS. The line is the signature; the text is what makes it
      information. Remove the animation and this still says everything.
    -->
    <span class="rail__label">{{ stateLabel }}</span>
  </div>
</template>

<style scoped>
.rail {
  display: flex;
  align-items: center;
  gap: var(--vt-space-3);
  min-inline-size: 0;
}

.rail__line {
  position: relative;
  flex: 1 1 auto;
  min-inline-size: 0;
}

.rail__glow {
  display: block;
  inline-size: 100%;
  animation-duration: var(--vt-duration-glow);
}

/*
 * Faster with every dunning attempt. Four steps and no more: a pulse quick
 * enough to flicker is a hazard rather than a signal, and past the fourth
 * attempt the message does not change — this one is nearly out of road.
 */
.rail__glow[data-step='1'] { animation-duration: var(--vt-duration-glow); }
.rail__glow[data-step='2'] { animation-duration: var(--vt-duration-slow); }
.rail__glow[data-step='3'] { animation-duration: var(--vt-duration-base); }
.rail__glow[data-step='4'] { animation-duration: var(--vt-duration-fast); }

/*
 * The marker's position is the state's place in the lifecycle. Driven by a
 * data attribute rather than an inline style, because an inline style is a
 * hardcoded value wearing a binding — and the contract test forbids both.
 */
.rail__marker {
  position: absolute;
  inset-block-start: 50%;
  inline-size: var(--vt-space-2);
  block-size: var(--vt-space-2);
  border-radius: var(--vt-radius-full);
  background: currentColor;
  transform: translate(-50%, -50%);
  transition: inset-inline-start var(--vt-duration-base) var(--vt-ease-standard);
}

.rail__marker[data-progress='0'] { inset-inline-start: 0%; }
.rail__marker[data-progress='25'] { inset-inline-start: 25%; }
.rail__marker[data-progress='40'] { inset-inline-start: 40%; }
.rail__marker[data-progress='60'] { inset-inline-start: 60%; }
.rail__marker[data-progress='80'] { inset-inline-start: 80%; }
.rail__marker[data-progress='100'] { inset-inline-start: 100%; }

.rail__label {
  flex: 0 0 auto;
  font-size: var(--vt-fs-caption);
  letter-spacing: var(--vt-tracking-wide);
  text-transform: uppercase;
}

.rail--accent { color: var(--vt-accent); }
.rail--warning { color: var(--vt-color-warning); }
.rail--danger { color: var(--vt-color-danger); }
.rail--muted { color: var(--vt-text-muted); }

/* Exhausted dunning: the line is interrupted, visibly, without colour. */
.rail--broken .rail__line::after {
  content: '';
  position: absolute;
  inset-block: 0;
  inset-inline-start: 50%;
  inline-size: var(--vt-space-2);
  background: var(--vt-bg);
}

/*
 * THE WHOLE POINT, AND THE TEST OF THE DESIGN. Movement stops, and nothing
 * is lost: the word, the marker's position and the break are all still there.
 * If anything disappeared here, it was carrying meaning that movement should
 * never have carried.
 */
@media (prefers-reduced-motion: reduce) {
  .rail__glow,
  .rail__marker {
    animation: none;
    transition: none;
  }
}
</style>
