<script setup lang="ts">
import { VtGlowLine } from '@venture-co-group/ui'
import { computed } from 'vue'
import { useI18n } from 'vue-i18n'

/**
 * The money rail (specifikáció 20.2) — ventPay's signature element.
 *
 * TWO LIFECYCLES, ONE SHAPE. A transaction runs
 * `authorized → captured → settled → paid out`; a subscription runs
 * `trial → active → dunning → canceled`. The rail draws whichever it is
 * given, because both answer the same question — how far along is this, and
 * is it in trouble.
 *
 * THE STATE COMES FROM THE SUBSCRIPTION, NOT FROM HERE. The rule is explicit
 * (`.claude/rules/frontend.md`): the rail's state derives from the
 * subscription's actual state, not from separate logic. So this component
 * takes the state it is given and MAPS it — it never decides what a
 * subscription is. A rail with its own opinion is a second source of truth
 * for the one thing a person is looking at it to learn, and the day the two
 * disagree the screen is lying confidently.
 *
 * MOVEMENT NEVER CARRIES INFORMATION ALONE. Every state has a word, a
 * position and a shape; the animation only ever makes an already-visible
 * state more noticeable. Under `prefers-reduced-motion` the animation stops
 * and NOTHING is lost — which is the test of whether it was carrying meaning
 * it should not have been.
 */
/**
 * EVERY `SubscriptionState` CASE, and a contract test measures that.
 *
 * The first version listed seven of the eight: `incomplete_expired` was
 * missing. TypeScript could not help, because the value arrives from the
 * server as a string and the call site cast it — so a subscription whose
 * first payment never succeeded and whose window then closed fell through
 * every `switch` here: no position (marker at zero), the HEALTHY colour, and
 * a raw i18n key where its name should be. A dead subscription drawn as a
 * new one, on the screen whose purpose is that somebody notices.
 *
 * Exported, so the list screen types its rows with it instead of casting.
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

const props = withDefaults(
  defineProps<{
    state: RailState
    /**
     * Which dunning attempt this is, when the subscription is in one.
     *
     * Drives how fast the amber pulses — the specification asks for a
     * frequency that rises with the dunning step, so that a screen full of
     * past-due subscriptions still shows WHICH ones are nearly out of
     * attempts.
     *
     * NOTHING PASSES IT YET, and that is worth saying out loud rather than
     * leaving to be discovered. `DunningProcesses` has no read that answers
     * "how many attempts for this subscription" — only `due()`, which walks
     * the queue — so the list screen has no honest source for the number.
     * Inventing one here would be the rail forming its own opinion, which is
     * the one thing this component may not do.
     *
     * It gets its source in M5.1c, with the dunning screen, which needs the
     * same read for its own rows. Until then every past-due rail pulses at
     * step 1: slower than the truth for some of them, never faster, and the
     * word and the position are correct for all of them.
     */
    step?: number
    label?: string
  }>(),
  { step: 0, label: undefined },
)

const { t } = useI18n()

/**
 * Where along the line this state sits.
 *
 * Not a percentage of anything measurable — a subscription has no "60% done".
 * It is the ORDER of the lifecycle, which is what the eye reads: further
 * right means further through.
 */
const progress = computed(() => {
  switch (props.state) {
    // BOTH AT THE START, because neither ever began — one is still waiting
    // for its first payment, the other stopped waiting. The colour separates
    // them, and the word always does.
    case 'incomplete':
    case 'incomplete_expired':
      return 0
    case 'trialing':
      return 25
    // PAUSED IS NOT ACTIVE, and the first version drew them in the same
    // place with only the colour to tell them apart. Behind active, because
    // a paused subscription is not progressing through anything.
    case 'paused':
      return 40
    case 'active':
      return 60
    case 'past_due':
      return 80
    case 'unpaid':
    case 'canceled':
      return 100
  }
})

/** Faint accent flow, amber while dunning, danger when it is over. */
const tone = computed(() => {
  switch (props.state) {
    case 'past_due':
      return 'warning'
    case 'unpaid':
      return 'danger'
    case 'canceled':
    case 'paused':
    case 'incomplete_expired':
      return 'muted'
    default:
      return 'accent'
  }
})

/**
 * Exhausted dunning breaks the line — a shape, not only a colour.
 *
 * `unpaid` is the state the specification calls exhausted: entitlement has
 * been withdrawn. A colour change alone would be invisible to a colour-blind
 * reader, and this is the one state on the screen that means a customer has
 * lost access.
 */
const broken = computed(() => props.state === 'unpaid')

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

const stateLabel = computed(() => props.label ?? t(`state.${props.state}`))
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
