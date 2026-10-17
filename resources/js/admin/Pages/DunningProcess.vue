<script setup lang="ts">
import { Head, Link, router, usePage } from '@inertiajs/vue3'
import { VtBadge, VtBanner, VtButton, VtCard, VtDataTable, VtField, VtInput, VtModal, VtPageHeader, VtRadio, VtTextarea, type VtBadgeTone, type VtDataColumn } from '@venture-co-group/ui'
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

// The state and each step's status as a word and a tone: colour never carries them alone.
const STATE_TONE: Record<string, VtBadgeTone> = { active: 'warning', awaiting_customer: 'info', recovered: 'success', exhausted: 'danger', stopped: 'neutral' }
const STEP_TONE: Record<Planned['status'], VtBadgeTone> = { done: 'success', next: 'accent', planned: 'neutral', awaiting_customer: 'info', cancelled: 'neutral', not_needed: 'neutral' }

type AttemptRow = Attempt & { key: string }
const attemptRows = computed<AttemptRow[]>(() => props.attempts.map((attempt) => ({ ...attempt, key: String(attempt.attempt) })))
const columns = computed<VtDataColumn<AttemptRow>[]>(() => [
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

    <Link href="/admin/dunning" class="dp__back"><span aria-hidden="true">←</span> {{ t('dunningProcess.back') }}</Link>

    <VtPageHeader :title="process.customerName ?? t('dunning.unknownCustomer')">
      <template #description>
        <span class="dp__meta-line">
          <VtBadge :tone="STATE_TONE[process.state] ?? 'neutral'" class="dp__state" :data-state="process.state">{{ t(`dunningState.${process.state}`) }}</VtBadge>
          <Link :href="`/admin/documents/${process.billingDocumentId}`" class="dp__link">{{ t('dunningProcess.document') }}</Link>
        </span>
      </template>
    </VtPageHeader>

    <!-- Outside the override panel: after a stop the panel is gone, and the
         confirmation must not go with it. -->
    <VtBanner v-if="overridden" tone="success" role="status" class="dp__done">
      <template v-if="overridden.action === 'stop'">{{ t('dunningOverride.done.stop') }}</template>
      <template v-else-if="overridden.moved">{{ t('dunningOverride.done.rescheduleMoved', { at: overridden.at }) }}</template>
      <template v-else>{{ t('dunningOverride.done.reschedule', { at: overridden.at }) }}</template>
    </VtBanner>

    <VtCard :title="t('dunningProcess.schedule')" :heading-level="2" :aria-label="t('dunningProcess.schedule')">
      <!-- When the system will ACTUALLY try next — a deferral moves it off the
           nominal day, and the first version never showed it. -->
      <p v-if="process.nextAttemptAt" class="dp__next">{{ t('dunningProcess.nextAt', { at: process.nextAttemptAt }) }}</p>
      <ol class="dp__schedule">
        <li v-for="item in schedule" :key="item.step" class="dp__step" :data-status="item.status">
          <span class="dp__code">{{ t('dunningProcess.step', { n: item.step }) }}</span>
          <VtBadge :tone="STEP_TONE[item.status]" class="dp__step-mark">{{ t(`scheduleStatus.${item.status}`) }}</VtBadge>
          <time v-if="item.at" class="dp__code dp__time" :datetime="item.at">{{ item.at }}</time>
        </li>
      </ol>
    </VtCard>

    <VtCard :title="t('dunningProcess.attempts')" :heading-level="2" :flush="attempts.length > 0" :aria-label="t('dunningProcess.attempts')">
      <p v-if="!attempts.length" class="dp__meta">{{ t('dunningProcess.noAttempts') }}</p>
      <VtDataTable v-else :columns="columns" :rows="attemptRows" row-key="key" role="region" :aria-label="t('dunningProcess.attempts')">
        <template #cell="{ row, column, value }">
          <template v-if="column.key === 'outcome'">{{ t(`dunningOutcome.${row.outcome}`) }}</template>
          <template v-else>{{ value ?? t('dunningProcess.none') }}</template>
        </template>
      </VtDataTable>
    </VtCard>

    <VtCard v-if="overrides.reschedule || overrides.stop" :title="t('dunningOverride.title')" :heading-level="2" :aria-label="t('dunningOverride.title')">
      <p class="dp__meta">{{ t('dunningOverride.note') }}</p>

      <!--
        HUMAN-QUEUE #80 review (PR #100), (4): the prop disables the
        RESCHEDULE form before its own `X-Inertia` request ever goes out —
        `stop` is not a guarded write and stays enabled below. The same
        text also answers a `tenant_offboarded` error in the reschedule
        bag, the fallback for a stale page.
      -->
      <VtBanner v-if="overrides.reschedule && (tenantOffboarded || rescheduleErrors.tenant_offboarded)" tone="warning" role="status" class="dp__refused">
        {{ t('dunningOverride.tenantOffboarded') }}
      </VtBanner>

      <div class="dp__forms">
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
          <VtBanner v-if="overrideError(rescheduleErrors)" tone="danger" role="alert" class="dp__refused">{{ overrideError(rescheduleErrors) }}</VtBanner>
          <div class="dp__actions">
            <VtButton type="submit" :loading="busy" :disabled="busy || tenantOffboarded">{{ t('dunningOverride.rescheduleSubmit') }}</VtButton>
          </div>
        </form>

        <form v-if="overrides.stop" class="dp__form" @submit.prevent="confirmingStop = true">
          <h3 class="dp__subheading">{{ t('dunningOverride.stop') }}</h3>
          <p class="dp__meta">{{ t('dunningOverride.stopNote') }}</p>
          <VtField :label="t('dunningOverride.reason')" :hint="t('dunningOverride.reasonHint')" :error="stopErrors.reason" required>
            <VtTextarea v-model="stopReason" :rows="3" :invalid="!!stopErrors.reason" />
          </VtField>
          <VtBanner v-if="overrideError(stopErrors)" tone="danger" role="alert" class="dp__refused">{{ overrideError(stopErrors) }}</VtBanner>
          <div class="dp__actions">
            <VtButton type="submit" variant="secondary" :loading="busy" :disabled="busy">{{ t('dunningOverride.stopSubmit') }}</VtButton>
          </div>
        </form>
      </div>

      <VtModal :open="confirmingStop" :title="t('dunningOverride.confirmTitle')" @close="confirmingStop = false">
        <p class="dp__meta">{{ t('dunningOverride.confirmBody') }}</p>
        <div class="dp__choices">
          <VtButton variant="ghost" @click="confirmingStop = false">{{ t('dunningOverride.cancel') }}</VtButton>
          <VtButton variant="danger" :loading="busy" :disabled="busy" @click="stop">{{ t('dunningOverride.stopConfirm') }}</VtButton>
        </div>
      </VtModal>
    </VtCard>
  </AdminLayout>
</template>

<style scoped>
.dp__back {
  align-self: flex-start;
  color: var(--vt-text-secondary);
  font: var(--vt-type-body-s);
  text-decoration: none;
}

.dp__back:hover {
  color: var(--vt-text-primary);
}

.dp__meta-line {
  display: inline-flex;
  flex-wrap: wrap;
  align-items: center;
  gap: var(--vt-space-3);
}

.dp__link {
  color: var(--vt-accent);
}

.dp__next {
  margin: 0 0 var(--vt-space-3);
  font: var(--vt-type-body-s-medium);
}

.dp__schedule {
  display: flex;
  flex-direction: column;
  margin: 0;
  padding: 0;
  list-style: none;
}

.dp__step {
  display: flex;
  flex-wrap: wrap;
  align-items: center;
  gap: var(--vt-space-3);
  padding-block: var(--vt-space-2);
  border-block-end: thin solid var(--vt-border-subtle);
}

.dp__step:last-child {
  border-block-end: 0;
}

.dp__code {
  font: var(--vt-type-mono-s);
}

.dp__time {
  margin-inline-start: auto;
  color: var(--vt-text-secondary);
}

.dp__meta {
  margin: 0;
  color: var(--vt-text-secondary);
  font: var(--vt-type-body-s);
}

.dp__forms {
  display: grid;
  grid-template-columns: repeat(auto-fit, minmax(calc(var(--vt-space-12) * 6), 1fr));
  gap: var(--vt-space-6);
}

.dp__form {
  display: flex;
  flex-direction: column;
  gap: var(--vt-space-3);
}

.dp__subheading {
  margin: 0;
  font: var(--vt-type-heading-h3);
}

.dp__choices {
  display: flex;
  flex-wrap: wrap;
  gap: var(--vt-space-3);
}

.dp__actions {
  display: flex;
  justify-content: flex-end;
}
</style>
