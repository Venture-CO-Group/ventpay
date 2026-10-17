<script setup lang="ts">
import { Head, Link, usePage } from '@inertiajs/vue3'
import { VtButton, VtField, VtGlassPanel, VtModal, VtTextarea } from '@venture-co-group/ui'
import { computed, ref, watch } from 'vue'
import { useI18n } from 'vue-i18n'
import AdminLayout from '../Layouts/AdminLayout.vue'
import AwaitingStep from '../Components/Integration/AwaitingStep.vue'
import ClientStep from '../Components/Integration/ClientStep.vue'
import EndpointStep from '../Components/Integration/EndpointStep.vue'
import ProbeStep from '../Components/Integration/ProbeStep.vue'
import RevealStep from '../Components/Integration/RevealStep.vue'
import ScopesStep from '../Components/Integration/ScopesStep.vue'
import { useWizardStep } from '../Composables/useWizardStep'
import {
  SETUP_SEQUENCE,
  activeStep,
  isTerminal,
  stepStatus,
  type IntegrationSetupDetail,
  type IntegrationSetupState,
} from '../Composables/integrationSetup'

const props = defineProps<{
  tenant: string | null
  setup: IntegrationSetupDetail
  scopeCatalogue: string[]
  ownerOnlyScopes: string[]
  // HUMAN-QUEUE #80 review (PR #100), SHOULD #3: disables the active
  // step's write form below — `abandon` stays enabled, it only revokes.
  tenantOffboarded: boolean
}>()

const { t } = useI18n()
const page = usePage()
const isOwner = computed(() => (page.props.identity as { isOwner?: boolean } | null)?.isOwner ?? false)

// A fallback for a stale page: `tenant_offboarded` is the ONE central
// guard's own field (`RequireActiveTenant`), never written by any of this
// setup's own steps — and each step answers in its OWN bag (`scopes`,
// `client`, `endpoint`, `wizard`), so this reads across all of them rather
// than guessing which one the active step happens to be.
const anyTenantOffboardedError = computed(() =>
  Object.values((page.props.errors as Record<string, Record<string, unknown>> | undefined) ?? {}).some(
    (bag) => !!bag?.tenant_offboarded,
  ),
)

// A LOCAL patch over the Inertia prop, for the one moment a response other
// than a full Inertia visit learns something new: the signing-key reveal
// (PR #99 review, item 3). Cleared the instant a REAL Inertia visit lands —
// its props are canonical again, and a patch older than that could only ever
// be wrong.
const overrides = ref<Partial<IntegrationSetupDetail>>({})
watch(
  () => props.setup,
  () => {
    overrides.value = {}
  },
)
// Named distinctly from the `setup` PROP (NIT, general reviewer): this is
// the merged value every template expression below reads, and a name
// identical to the prop's made the two easy to confuse mid-review.
const currentSetup = computed<IntegrationSetupDetail>(() => ({ ...props.setup, ...overrides.value }))

// The six NAMED stepper entries (ADR 0003 §2) — `named` itself happened on
// the list screen's "start" form, before this page ever existed.
const STEPS = SETUP_SEQUENCE.filter((s) => s !== 'named')
const active = computed(() => activeStep(currentSetup.value))

// The signing key (ADR 0003 "Titkok") — ONLY here, in this page's own
// component state. Never an Inertia prop (the server never sends it back),
// never the session, never `localStorage`. Cleared the moment this page is
// left (a Vue page component is torn down on every Inertia navigation to a
// different URL, which clears every ref it owns with it) OR the moment the
// admin confirms they have saved it (`acknowledgeRevealedKey`) — whichever
// comes first. Showing it never waits for a round trip: `onRevealed` merges
// the response's own facts into `overrides` directly.
const revealedKey = ref<{ key: string; keyVersion: number } | null>(null)
const copied = ref(false)
const copyRevealedKey = async (): Promise<void> => {
  if (revealedKey.value === null) return

  await navigator.clipboard.writeText(revealedKey.value.key)
  copied.value = true
  window.setTimeout(() => {
    copied.value = false
  }, 2000)
}
const acknowledgeRevealedKey = (): void => {
  revealedKey.value = null
}
const onRevealed = (payload: {
  key: string
  keyVersion: number
  version: number
  state: string
  signingKeyRevealedAt: string | null
}): void => {
  revealedKey.value = { key: payload.key, keyVersion: payload.keyVersion }
  overrides.value = {
    version: payload.version,
    state: payload.state as IntegrationSetupState,
    signingKeyVersion: payload.keyVersion,
    signingKeyRevealedAt: payload.signingKeyRevealedAt,
  }
}

// Abandon — available from any non-terminal state, with a mandatory reason
// (ADR 0003 §2). Its own bag, its own key, independent of whichever step
// form is on screen.
const abandoning = useWizardStep('abandon')
const confirmingAbandon = ref(false)
const abandonReason = ref('')
const submitAbandon = (): void => {
  abandoning.submit(
    `/admin/integrations/${currentSetup.value.id}/abandon`,
    { expected_version: currentSetup.value.version, reason: abandonReason.value },
    () => {
      confirmingAbandon.value = false
      abandonReason.value = ''
    },
  )
}
</script>

<template>
  <AdminLayout>
    <Head :title="currentSetup.appName ?? t('nav.integrations')" />

    <Link href="/admin/integrations" class="iset__back">{{ t('integrations.back') }}</Link>

    <h1 class="iset__title">
      {{ currentSetup.appName ?? t('integrations.list.unnamed') }}
      <span class="iset__state" :data-state="currentSetup.state">{{ t(`integrations.state.${currentSetup.state}`) }}</span>
    </h1>

    <p v-if="currentSetup.state === 'completed'" class="iset__done" role="status">
      {{ t('integrations.terminal.completed') }}
      <time v-if="currentSetup.completedAt" :datetime="currentSetup.completedAt">{{ currentSetup.completedAt }}</time>
    </p>
    <p v-else-if="currentSetup.state === 'abandoned'" class="iset__abandoned" role="status">
      {{ t('integrations.terminal.abandoned') }}
      <time v-if="currentSetup.abandonedAt" :datetime="currentSetup.abandonedAt">{{ currentSetup.abandonedAt }}</time>
    </p>

    <VtGlassPanel as="section" class="iset__panel" :aria-label="t('integrations.overview.title')">
      <h2 class="iset__heading">{{ t('integrations.overview.title') }}</h2>
      <dl class="iset__facts">
        <div class="iset__fact">
          <dt>{{ t('integrations.overview.prefix') }}</dt>
          <dd class="iset__code">{{ currentSetup.customerRefPrefix ?? t('integrations.overview.none') }}</dd>
        </div>
        <div class="iset__fact">
          <dt>{{ t('integrations.overview.scopes') }}</dt>
          <dd>{{ currentSetup.scopes.length ? currentSetup.scopes.join(', ') : t('integrations.overview.none') }}</dd>
        </div>
        <div class="iset__fact">
          <dt>{{ t('integrations.overview.planAllowList') }}</dt>
          <dd>{{ currentSetup.planAllowList?.length ? currentSetup.planAllowList.join(', ') : t('integrations.overview.planAllowListAll') }}</dd>
        </div>
        <div v-if="currentSetup.webhookEndpointId" class="iset__fact">
          <dt>{{ t('integrations.overview.events') }}</dt>
          <dd>{{ currentSetup.eventNames.join(', ') }}</dd>
        </div>
        <div v-if="currentSetup.signingKeyVersion" class="iset__fact">
          <dt>{{ t('integrations.overview.signingKey') }}</dt>
          <dd>
            {{ t('integrations.overview.signingKeyVersion', { version: currentSetup.signingKeyVersion }) }}
            <time v-if="currentSetup.signingKeyRevealedAt" :datetime="currentSetup.signingKeyRevealedAt">{{ currentSetup.signingKeyRevealedAt }}</time>
          </dd>
        </div>
        <div v-if="currentSetup.probeOutcome" class="iset__fact">
          <dt>{{ t('integrations.overview.probeOutcome') }}</dt>
          <dd>{{ t(`integrations.probe.outcome.${currentSetup.probeOutcome}`) }}</dd>
        </div>
      </dl>
    </VtGlassPanel>

    <!-- TODO @venture-co-group/ui: stepper/wizard-progress component — this
         ol/li, tokens only, stands in for one the package does not have yet
         (reported, not built as a silent parallel — CLAUDE.md §11). The
         stepper itself is orientation only; the interactive form below is
         the one place an action actually happens. -->
    <ol class="iset__stepper" :aria-label="t('integrations.stepper')">
      <li
        v-for="step in STEPS"
        :key="step"
        class="iset__step"
        :data-status="stepStatus(step, currentSetup)"
        :aria-current="stepStatus(step, currentSetup) === 'current' ? 'step' : undefined"
      >
        <span class="iset__stepMark">{{ t(`integrations.stepStatus.${stepStatus(step, currentSetup)}`) }}</span>
        <span>{{ t(`integrations.steps.${step}`) }}</span>
      </li>
    </ol>

    <!-- The signing key, shown exactly once, however far the wizard has
         since moved on — cleared by leaving this page OR by the explicit
         "I have saved it" acknowledgement below (PR #99 review, item 3): the
         secret is never dismissed by itself, and nothing here waits on a
         second request to show the fact that it was read.
         TODO @venture-co-group/ui: a one-time secret + copy component — this
         stands in for one the package does not have yet. -->
    <VtGlassPanel v-if="revealedKey" as="section" class="iset__panel iset__secret" :aria-label="t('integrations.reveal.revealedTitle')">
      <h2 class="iset__heading">{{ t('integrations.reveal.revealedTitle') }}</h2>
      <p class="iset__warning">{{ t('integrations.reveal.revealedWarning') }}</p>
      <code class="iset__secretValue">{{ revealedKey.key }}</code>
      <p class="iset__meta">{{ t('integrations.reveal.keyVersion', { version: revealedKey.keyVersion }) }}</p>
      <div class="iset__choices">
        <VtButton type="button" variant="ghost" size="sm" @click="copyRevealedKey">
          {{ copied ? t('integrations.reveal.copied') : t('integrations.reveal.copy') }}
        </VtButton>
        <VtButton type="button" size="sm" @click="acknowledgeRevealedKey">
          {{ t('integrations.reveal.acknowledge') }}
        </VtButton>
      </div>
    </VtGlassPanel>

    <!-- EVERYTHING below that could start another request is gated on the
         secret being gone (security re-review, 2026-10-02, item 1):
         `useWizardStep`'s `router.post` carries no `preserveState`, so a
         click on "Run probe", "Abandon this setup" or anything else here
         remounts this whole page component — and a remount resets
         `revealedKey` to `null` along with every other local ref, losing an
         unsaved secret for good. Showing the next step, the persistent
         client panel and the abandon button ONLY once the admin has
         acknowledged the key removes the chance to lose it by accident,
         rather than asking `router.post` to behave differently (NOT a
         `preserveState` route — item 1's own instruction: the two panels
         showing at once is the actual problem, not the remount itself). -->
    <template v-if="revealedKey === null">
      <!--
        HUMAN-QUEUE #80 review (PR #100), SHOULD #3: the active step's write
        form is replaced by this notice rather than rendered — "disable the
        write controls" for every step without threading the flag through
        six separate components. `abandon`, below, stays enabled.
      -->
      <VtGlassPanel v-if="active && (tenantOffboarded || anyTenantOffboardedError)" as="section" class="iset__panel">
        <p class="iset__warning" role="status">{{ t('integrations.tenantOffboarded') }}</p>
      </VtGlassPanel>
      <VtGlassPanel v-else-if="active" as="section" class="iset__panel">
        <ScopesStep
          v-if="active === 'scoped'"
          :setup="currentSetup"
          :is-owner="isOwner"
          :scope-catalogue="scopeCatalogue"
          :owner-only-scopes="ownerOnlyScopes"
        />
        <ClientStep v-else-if="active === 'client_registered'" :setup="currentSetup" />
        <EndpointStep v-else-if="active === 'endpoint_registered'" :setup="currentSetup" />
        <RevealStep v-else-if="active === 'key_revealed'" :setup="currentSetup" @revealed="onRevealed" />
        <ProbeStep v-else-if="active === 'tested'" :setup="currentSetup" />
        <AwaitingStep v-else-if="active === 'awaiting_ventsso' || active === 'completed'" :setup="currentSetup" :is-owner="isOwner" />
      </VtGlassPanel>

      <!-- Also shown once the service client exists, for as long as it
           remains pending — not only while its own step is active. Never on
           a TERMINAL setup (PR #99 review, item 2): an abandoned setup's
           client was revoked, and a completed one's credential is already
           active — "pending ventSSO" and its to-do list would misdescribe
           both. -->
      <VtGlassPanel
        v-if="currentSetup.serviceClientId && active !== 'client_registered' && !isTerminal(currentSetup.state)"
        as="section"
        class="iset__panel"
      >
        <ClientStep :setup="currentSetup" />
      </VtGlassPanel>

      <VtButton v-if="!isTerminal(currentSetup.state)" type="button" variant="ghost" @click="confirmingAbandon = true">
        {{ t('integrations.abandon.action') }}
      </VtButton>
    </template>

    <VtModal :open="confirmingAbandon" :title="t('integrations.abandon.confirmTitle')" @close="confirmingAbandon = false">
      <p class="iset__meta">{{ t('integrations.abandon.confirmBody') }}</p>
      <VtField :label="t('integrations.abandon.reason')" :hint="t('integrations.abandon.reasonHint')" :error="abandoning.errors.value.reason" required>
        <VtTextarea v-model="abandonReason" :rows="3" :invalid="!!abandoning.errors.value.reason" />
      </VtField>
      <p v-if="abandoning.versionConflict.value" class="iset__conflictInline" role="alert">
        {{ t('integrations.versionConflict.message') }}
        <VtButton type="button" variant="ghost" size="sm" @click="abandoning.reload">{{ t('integrations.versionConflict.reload') }}</VtButton>
      </p>
      <p v-else-if="abandoning.code.value" class="iset__error" role="alert">{{ t(`integrations.abandon.errors.${abandoning.code.value}`) }}</p>
      <div class="iset__choices">
        <VtButton variant="ghost" @click="confirmingAbandon = false">{{ t('integrations.abandon.cancel') }}</VtButton>
        <VtButton
          variant="ghost"
          :loading="abandoning.busy.value"
          :disabled="abandoning.busy.value"
          @click="submitAbandon"
        >
          {{ t('integrations.abandon.submit') }}
        </VtButton>
      </div>
    </VtModal>
  </AdminLayout>
</template>

<style scoped>
.iset__back {
  display: inline-block;
  margin-block-end: var(--vt-space-3);
  color: var(--vt-text-tertiary);
  font-size: var(--vt-type-body-m-size);
}

.iset__title {
  display: flex;
  flex-wrap: wrap;
  gap: var(--vt-space-3);
  align-items: baseline;
  margin: 0 0 var(--vt-space-5);
  font-family: var(--vt-font-display);
  font-size: var(--vt-type-display-l-size);
  font-weight: var(--vt-weight-semibold);
}

.iset__state {
  font-family: var(--vt-font-body);
  font-size: var(--vt-type-caption-size);
  letter-spacing: var(--vt-type-overline-tracking);
  text-transform: uppercase;
  color: var(--vt-text-tertiary);
}

.iset__state[data-state='completed'] { color: var(--vt-status-success); }
.iset__state[data-state='abandoned'] { color: var(--vt-text-secondary); }
.iset__state[data-state='awaiting_ventsso'] { color: var(--vt-status-warning); }

.iset__done {
  margin: 0 0 var(--vt-space-4);
  color: var(--vt-status-success);
}

.iset__abandoned {
  margin: 0 0 var(--vt-space-4);
  color: var(--vt-text-secondary);
}

.iset__panel {
  display: flex;
  flex-direction: column;
  gap: var(--vt-space-3);
  margin-block-end: var(--vt-space-4);
  padding: var(--vt-space-4);
}

.iset__heading {
  margin: 0;
  font-size: var(--vt-type-body-m-size);
  font-weight: var(--vt-weight-semibold);
}

.iset__facts {
  display: flex;
  flex-direction: column;
  gap: var(--vt-space-2);
  margin: 0;
}

.iset__fact {
  display: flex;
  flex-wrap: wrap;
  justify-content: space-between;
  gap: var(--vt-space-3);
}

.iset__fact dt {
  color: var(--vt-text-tertiary);
  font-size: var(--vt-type-body-m-size);
}

.iset__fact dd {
  margin: 0;
  font-size: var(--vt-type-body-m-size);
  text-align: right;
}

.iset__code {
  font-family: var(--vt-font-mono);
}

.iset__stepper {
  display: flex;
  flex-wrap: wrap;
  gap: var(--vt-space-4);
  margin: 0 0 var(--vt-space-4);
  padding: 0;
  list-style: none;
}

.iset__step {
  display: flex;
  flex-direction: column;
  gap: var(--vt-space-1);
  color: var(--vt-text-secondary);
  font-size: var(--vt-type-body-m-size);
}

.iset__step[data-status='done'],
.iset__step[data-status='current'] {
  color: var(--vt-text-primary);
}

.iset__stepMark {
  font-size: var(--vt-type-caption-size);
  letter-spacing: var(--vt-type-overline-tracking);
  text-transform: uppercase;
  color: var(--vt-text-tertiary);
}

.iset__step[data-status='current'] .iset__stepMark {
  color: var(--vt-status-warning);
}

.iset__secret {
  box-shadow: var(--vt-elevation-card);
}

.iset__warning {
  margin: 0;
  color: var(--vt-status-warning);
  font-size: var(--vt-type-body-m-size);
}

.iset__secretValue {
  display: block;
  overflow-wrap: anywhere;
  font-family: var(--vt-font-mono);
  font-size: var(--vt-type-body-m-size);
}

.iset__meta {
  margin: 0;
  color: var(--vt-text-tertiary);
  font-size: var(--vt-type-body-m-size);
}

.iset__error {
  margin: 0;
  color: var(--vt-status-danger);
  font-size: var(--vt-type-body-m-size);
}

.iset__conflictInline {
  display: flex;
  flex-wrap: wrap;
  align-items: center;
  gap: var(--vt-space-2);
  margin: 0;
  color: var(--vt-status-warning);
  font-size: var(--vt-type-body-m-size);
}

.iset__choices {
  display: flex;
  gap: var(--vt-space-2);
  justify-content: flex-end;
}
</style>
