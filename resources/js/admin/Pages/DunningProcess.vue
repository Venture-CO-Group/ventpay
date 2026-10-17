<script setup lang="ts">
import { Head, Link, router, usePage } from '@inertiajs/vue3'
import { VtButton, VtField, VtGlassPanel, VtInput, VtModal, VtRadio, VtTable, VtTextarea, type VtColumn } from '@venture-co-group/ui'
import { computed, ref } from 'vue'
import { useI18n } from 'vue-i18n'
import AdminLayout from '../Layouts/AdminLayout.vue'

type Attempt = { attempt: number; scheduledFor: string; attemptedAt: string; outcome: string; failureCode: string | null }
type Planned = {
  step: number
  at: string | null
  status: 'done' | 'next' | 'planned' | 'awaiting_customer' | 'cancelled' | 'not_needed'
}

const props = defineProps<{
  process: {
    id: string
    billingDocumentId: string
    customerId: string
    customerName: string | null
    state: string
    attempts: number
    nextAttemptAt: string | null
    lastFailureCode: string | null
    startedAt: string
    endedAt: string | null
  }
  attempts: Attempt[]
  // Computed by the same DunningSchedule that decides when the customer is
  // charged — the screen cannot show a plan the system is not following.
  schedule: Planned[]
  // Which override applies — decided by the backend with the write's own rules.
  overrides: { reschedule: boolean; stop: boolean; maxDaysAhead: number }
  // The override just done, as the write reported it — the moment in the
  // tenant's zone, and whether the weekend rule moved it.
  overridden: { action: 'reschedule' | 'stop'; at: string | null; moved: boolean } | null
  // HUMAN-QUEUE #80 review (PR #100), (4): disables the RESCHEDULE form —
  // `stop` stays enabled, it is not a guarded write (it only ever stops).
  tenantOffboarded: boolean
}>()

const { t } = useI18n()
const page = usePage()
// Each form its own error bag: an error on one must not light up the other.
// `tenant_offboarded` is the ONE central guard's own field (`RequireActiveTenant`),
// never written by this form — a fallback for a stale page, since the prop
// above already disables the form before this could ever be reached.
type Bag = Partial<Record<'reason' | 'at' | 'when' | 'override' | 'tenant_offboarded', string>>
const bags = computed(() => (page.props.errors ?? {}) as Record<string, Bag>)
const rescheduleErrors = computed<Bag>(() => bags.value.reschedule ?? {})
const stopErrors = computed<Bag>(() => bags.value.stop ?? {})
// The backend answers a refusal with a code; the words are the screen's.
const overrideError = (bag: Bag): string | null =>
  bag.override ? t(`dunningOverride.errors.${bag.override}`) : null
const confirmingStop = ref(false)

// The override. ONE key per intention: generated when the form is shown and
// kept across a retry of the same submission, renewed only after it succeeded
// — so a double click or a retried request is one write, not two.
const newKey = (): string => crypto.randomUUID()
const rescheduleKey = ref(newKey())
const stopKey = ref(newKey())
const when = ref<'now' | 'at'>('now')
const at = ref('')
const rescheduleReason = ref('')
const stopReason = ref('')
const busy = ref(false)

const submit = (path: 'reschedule' | 'stop', data: Record<string, string>, key: { value: string }, reset: () => void): void => {
  busy.value = true
  router.post(`/admin/dunning/${props.process.id}/${path}`, data, {
    headers: { 'Idempotency-Key': key.value },
    errorBag: path,
    preserveScroll: true,
    // A refusal or a validation error wrote nothing, and the server gave the
    // key back: the same key may be sent again once corrected. Only a write
    // that went through gets a new one.
    onSuccess: () => {
      // Belt and braces: with an error bag Inertia reports errors through
      // onError, but a page carrying errors is never a done write.
      if (Object.keys(bags.value[path] ?? {}).length > 0) {
        return
      }
      key.value = newKey()
      reset()
    },
    onFinish: () => {
      busy.value = false
    },
  })
}

const reschedule = (): void =>
  submit('reschedule', when.value === 'now'
    ? { when: 'now', reason: rescheduleReason.value }
    : { when: 'at', at: at.value, reason: rescheduleReason.value }, rescheduleKey, () => {
    rescheduleReason.value = ''
    when.value = 'now'
    at.value = ''
  })

// Stopping cannot be undone, so it is confirmed first.
const stop = (): void => {
  confirmingStop.value = false
  submit('stop', { reason: stopReason.value }, stopKey, () => {
    stopReason.value = ''
  })
}

const columns = computed<VtColumn<Attempt>[]>(() => [
  // The ROW number: skipped and deferred rows count here, not in the schedule.
  { key: 'attempt', label: t('dunningProcess.row') },
  { key: 'outcome', label: t('dunningProcess.outcome') },
  { key: 'failureCode', label: t('dunningProcess.failure'), mono: true },
  { key: 'scheduledFor', label: t('dunningProcess.scheduledFor'), mono: true },
  { key: 'attemptedAt', label: t('dunningProcess.attemptedAt'), mono: true },
])
</script>

<template>
  <AdminLayout>
    <Head :title="t('nav.dunning')" />

    <Link href="/admin/dunning" class="dp__back">{{ t('dunningProcess.back') }}</Link>

    <h1 class="dp__title">
      {{ process.customerName ?? t('dunning.unknownCustomer') }}
      <span class="dp__state" :data-state="process.state">{{ t(`dunningState.${process.state}`) }}</span>
    </h1>

    <!-- Outside the override panel: after a stop the panel is gone, and the
         confirmation must not go with it. -->
    <p v-if="overridden" class="dp__done" role="status">
      <template v-if="overridden.action === 'stop'">{{ t('dunningOverride.done.stop') }}</template>
      <template v-else-if="overridden.moved">{{ t('dunningOverride.done.rescheduleMoved', { at: overridden.at }) }}</template>
      <template v-else>{{ t('dunningOverride.done.reschedule', { at: overridden.at }) }}</template>
    </p>

    <VtGlassPanel as="section" class="dp__panel" :aria-label="t('dunningProcess.schedule')">
      <h2 class="dp__heading">{{ t('dunningProcess.schedule') }}</h2>
      <!-- When the system will ACTUALLY try next — a deferral moves it off the
           nominal day, and the first version never showed it. -->
      <p v-if="process.nextAttemptAt" class="dp__next">
        {{ t('dunningProcess.nextAt', { at: process.nextAttemptAt }) }}
      </p>
      <ol class="dp__schedule">
        <li v-for="item in schedule" :key="item.step" class="dp__step" :data-status="item.status">
          <span class="dp__step-mark">{{ t(`scheduleStatus.${item.status}`) }}</span>
          <span class="dp__code">{{ t('dunningProcess.step', { n: item.step }) }}</span>
          <time v-if="item.at" class="dp__code" :datetime="item.at">{{ item.at }}</time>
        </li>
      </ol>
      <p class="dp__meta">
        <Link :href="`/admin/documents/${process.billingDocumentId}`" class="dp__link">{{ t('dunningProcess.document') }}</Link>
      </p>
    </VtGlassPanel>

    <VtGlassPanel as="section" class="dp__panel" :aria-label="t('dunningProcess.attempts')">
      <h2 class="dp__heading">{{ t('dunningProcess.attempts') }}</h2>
      <p v-if="!attempts.length" class="dp__meta">{{ t('dunningProcess.noAttempts') }}</p>
      <div v-else class="dp__scroll">
        <VtTable :columns="columns" :rows="attempts" :caption="t('dunningProcess.attempts')">
          <template #cell="{ row, column, value }">
            <template v-if="column.key === 'outcome'">{{ t(`dunningOutcome.${row.outcome}`) }}</template>
            <template v-else>{{ value ?? t('dunningProcess.none') }}</template>
          </template>
        </VtTable>
      </div>
    </VtGlassPanel>
    <VtGlassPanel
      v-if="overrides.reschedule || overrides.stop"
      as="section"
      class="dp__panel"
      :aria-label="t('dunningOverride.title')"
    >
      <h2 class="dp__heading">{{ t('dunningOverride.title') }}</h2>
      <p class="dp__meta">{{ t('dunningOverride.note') }}</p>

      <!--
        HUMAN-QUEUE #80 review (PR #100), (4): the prop disables the
        RESCHEDULE form before its own `X-Inertia` request ever goes out —
        `stop` is not a guarded write and stays enabled below. The same
        text also answers a `tenant_offboarded` error in the reschedule
        bag, the fallback for a stale page.
      -->
      <p v-if="overrides.reschedule && (tenantOffboarded || rescheduleErrors.tenant_offboarded)" class="dp__refused" role="status">
        {{ t('dunningOverride.tenantOffboarded') }}
      </p>

      <form v-if="overrides.reschedule" class="dp__form" @submit.prevent="reschedule">
        <h3 class="dp__subheading">{{ t('dunningOverride.reschedule') }}</h3>
        <div class="dp__choices">
          <VtRadio v-model="when" value="now" name="when" :disabled="tenantOffboarded">{{ t('dunningOverride.now') }}</VtRadio>
          <VtRadio v-model="when" value="at" name="when" :disabled="tenantOffboarded">{{ t('dunningOverride.at') }}</VtRadio>
        </div>
        <VtField
          v-if="when === 'at'"
          :label="t('dunningOverride.moment')"
          :hint="t('dunningOverride.momentHint', { days: overrides.maxDaysAhead })"
          :error="rescheduleErrors.at"
          required
        >
          <VtInput v-model="at" type="datetime-local" :invalid="!!rescheduleErrors.at" :disabled="tenantOffboarded" />
        </VtField>
        <VtField :label="t('dunningOverride.reason')" :hint="t('dunningOverride.reasonHint')" :error="rescheduleErrors.reason" required>
          <VtTextarea v-model="rescheduleReason" :rows="3" :invalid="!!rescheduleErrors.reason" :disabled="tenantOffboarded" />
        </VtField>
        <p v-if="overrideError(rescheduleErrors)" class="dp__refused" role="alert">{{ overrideError(rescheduleErrors) }}</p>
        <VtButton type="submit" :loading="busy" :disabled="busy || tenantOffboarded">{{ t('dunningOverride.rescheduleSubmit') }}</VtButton>
      </form>

      <form v-if="overrides.stop" class="dp__form" @submit.prevent="confirmingStop = true">
        <h3 class="dp__subheading">{{ t('dunningOverride.stop') }}</h3>
        <p class="dp__meta">{{ t('dunningOverride.stopNote') }}</p>
        <VtField :label="t('dunningOverride.reason')" :hint="t('dunningOverride.reasonHint')" :error="stopErrors.reason" required>
          <VtTextarea v-model="stopReason" :rows="3" :invalid="!!stopErrors.reason" />
        </VtField>
        <p v-if="overrideError(stopErrors)" class="dp__refused" role="alert">{{ overrideError(stopErrors) }}</p>
        <VtButton type="submit" variant="ghost" :loading="busy" :disabled="busy">{{ t('dunningOverride.stopSubmit') }}</VtButton>
      </form>

      <VtModal :open="confirmingStop" :title="t('dunningOverride.confirmTitle')" @close="confirmingStop = false">
        <p class="dp__meta">{{ t('dunningOverride.confirmBody') }}</p>
        <div class="dp__choices">
          <VtButton variant="ghost" @click="confirmingStop = false">{{ t('dunningOverride.cancel') }}</VtButton>
          <VtButton variant="ghost" :loading="busy" :disabled="busy" @click="stop">{{ t('dunningOverride.stopConfirm') }}</VtButton>
        </div>
      </VtModal>
    </VtGlassPanel>
  </AdminLayout>
</template>

<style scoped>
.dp__done {
  margin: 0;
  color: var(--vt-status-success);
  font-size: var(--vt-type-body-m-size);
}

.dp__refused {
  margin: 0;
  color: var(--vt-status-warning);
  font-size: var(--vt-type-body-m-size);
}

.dp__form {
  display: flex;
  flex-direction: column;
  gap: var(--vt-space-3);
  padding-block-start: var(--vt-space-3);
}

.dp__subheading {
  margin: 0;
  font-size: var(--vt-type-body-m-size);
  font-weight: var(--vt-weight-semibold);
}

.dp__choices {
  display: flex;
  gap: var(--vt-space-4);
}

.dp__back {
  display: inline-block;
  margin-block-end: var(--vt-space-3);
  color: var(--vt-text-tertiary);
  font-size: var(--vt-type-body-m-size);
}

.dp__title {
  display: flex;
  flex-wrap: wrap;
  gap: var(--vt-space-3);
  align-items: baseline;
  margin: 0 0 var(--vt-space-5);
  font-family: var(--vt-font-display);
  font-size: var(--vt-type-display-l-size);
  font-weight: var(--vt-weight-semibold);
}

.dp__state,
.dp__step-mark {
  font-family: var(--vt-font-body);
  font-size: var(--vt-type-caption-size);
  letter-spacing: var(--vt-type-overline-tracking);
  text-transform: uppercase;
}

.dp__state[data-state='exhausted'] { color: var(--vt-status-danger); }
.dp__state[data-state='recovered'] { color: var(--vt-status-success); }
.dp__state[data-state='active'],
.dp__state[data-state='awaiting_customer'] { color: var(--vt-status-warning); }

.dp__panel {
  display: flex;
  flex-direction: column;
  gap: var(--vt-space-3);
  margin-block-end: var(--vt-space-4);
  padding: var(--vt-space-4);
}

.dp__heading {
  margin: 0;
  font-size: var(--vt-type-body-m-size);
  font-weight: var(--vt-weight-semibold);
}

.dp__schedule {
  display: flex;
  flex-direction: column;
  gap: var(--vt-space-2);
  margin: 0;
  padding: 0;
  list-style: none;
}

.dp__step {
  display: flex;
  flex-wrap: wrap;
  gap: var(--vt-space-3);
  align-items: baseline;
  color: var(--vt-text-tertiary);
}

.dp__step[data-status='done'],
.dp__step[data-status='next'],
.dp__step[data-status='not_needed'] {
  color: var(--vt-text-primary);
}

.dp__step[data-status='next'] .dp__step-mark {
  color: var(--vt-status-warning);
}

.dp__step[data-status='cancelled'] {
  text-decoration: line-through;
}

.dp__next {
  margin: 0;
  color: var(--vt-status-warning);
}

.dp__code {
  font-family: var(--vt-font-mono);
  font-variant-numeric: tabular-nums;
}

.dp__meta {
  margin: 0;
  color: var(--vt-text-tertiary);
  font-size: var(--vt-type-body-m-size);
}

.dp__link {
  color: var(--vt-accent);
}

.dp__scroll {
  overflow-x: auto;
}
</style>
