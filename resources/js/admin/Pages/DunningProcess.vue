<script setup lang="ts">
import { Head, Link, router, usePage } from '@inertiajs/vue3'
import { VtButton, VtField, VtGlassPanel, VtInput, VtRadio, VtTable, VtTextarea, type VtColumn } from '@venture-co-group/ui'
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
}>()

const { t } = useI18n()
const page = usePage()
const errors = computed(() => (page.props.errors ?? {}) as Record<string, string>)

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

const submit = (path: 'reschedule' | 'stop', data: Record<string, string>, key: { value: string }, done: () => void): void => {
  busy.value = true
  router.post(`/admin/dunning/${props.process.id}/${path}`, data, {
    headers: { 'Idempotency-Key': key.value },
    preserveScroll: true,
    onSuccess: () => {
      key.value = newKey()
      done()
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
  })

const stop = (): void => submit('stop', { reason: stopReason.value }, stopKey, () => {
  stopReason.value = ''
})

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

      <form v-if="overrides.reschedule" class="dp__form" @submit.prevent="reschedule">
        <h3 class="dp__subheading">{{ t('dunningOverride.reschedule') }}</h3>
        <div class="dp__choices">
          <VtRadio v-model="when" value="now" name="when">{{ t('dunningOverride.now') }}</VtRadio>
          <VtRadio v-model="when" value="at" name="when">{{ t('dunningOverride.at') }}</VtRadio>
        </div>
        <VtField
          v-if="when === 'at'"
          :label="t('dunningOverride.moment')"
          :hint="t('dunningOverride.momentHint', { days: overrides.maxDaysAhead })"
          :error="errors.at"
          required
        >
          <VtInput v-model="at" type="datetime-local" :invalid="!!errors.at" />
        </VtField>
        <VtField :label="t('dunningOverride.reason')" :hint="t('dunningOverride.reasonHint')" :error="errors.reason" required>
          <VtTextarea v-model="rescheduleReason" :rows="3" :invalid="!!errors.reason" />
        </VtField>
        <VtButton type="submit" :loading="busy" :disabled="busy">{{ t('dunningOverride.rescheduleSubmit') }}</VtButton>
      </form>

      <form v-if="overrides.stop" class="dp__form" @submit.prevent="stop">
        <h3 class="dp__subheading">{{ t('dunningOverride.stop') }}</h3>
        <p class="dp__meta">{{ t('dunningOverride.stopNote') }}</p>
        <VtField :label="t('dunningOverride.reason')" :hint="t('dunningOverride.reasonHint')" :error="errors.reason" required>
          <VtTextarea v-model="stopReason" :rows="3" :invalid="!!errors.reason" />
        </VtField>
        <VtButton type="submit" variant="subtle" :loading="busy" :disabled="busy">{{ t('dunningOverride.stopSubmit') }}</VtButton>
      </form>
    </VtGlassPanel>
  </AdminLayout>
</template>

<style scoped>
.dp__form {
  display: flex;
  flex-direction: column;
  gap: var(--vt-space-3);
  padding-block-start: var(--vt-space-3);
}

.dp__subheading {
  margin: 0;
  font-size: var(--vt-fs-body-sm);
  font-weight: var(--vt-weight-semibold);
}

.dp__choices {
  display: flex;
  gap: var(--vt-space-4);
}

.dp__back {
  display: inline-block;
  margin-block-end: var(--vt-space-3);
  color: var(--vt-text-subtle);
  font-size: var(--vt-fs-body-sm);
}

.dp__title {
  display: flex;
  flex-wrap: wrap;
  gap: var(--vt-space-3);
  align-items: baseline;
  margin: 0 0 var(--vt-space-5);
  font-family: var(--vt-font-display);
  font-size: var(--vt-fs-h2);
  font-weight: var(--vt-weight-semibold);
}

.dp__state,
.dp__step-mark {
  font-family: var(--vt-font-body);
  font-size: var(--vt-fs-caption);
  letter-spacing: var(--vt-tracking-wide);
  text-transform: uppercase;
}

.dp__state[data-state='exhausted'] { color: var(--vt-color-danger); }
.dp__state[data-state='recovered'] { color: var(--vt-color-success); }
.dp__state[data-state='active'],
.dp__state[data-state='awaiting_customer'] { color: var(--vt-color-warning); }

.dp__panel {
  display: flex;
  flex-direction: column;
  gap: var(--vt-space-3);
  margin-block-end: var(--vt-space-4);
  padding: var(--vt-space-4);
}

.dp__heading {
  margin: 0;
  font-size: var(--vt-fs-body);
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
  color: var(--vt-text-subtle);
}

.dp__step[data-status='done'],
.dp__step[data-status='next'],
.dp__step[data-status='not_needed'] {
  color: var(--vt-text);
}

.dp__step[data-status='next'] .dp__step-mark {
  color: var(--vt-color-warning);
}

.dp__step[data-status='cancelled'] {
  text-decoration: line-through;
}

.dp__next {
  margin: 0;
  color: var(--vt-color-warning);
}

.dp__code {
  font-family: var(--vt-font-mono);
  font-variant-numeric: tabular-nums;
}

.dp__meta {
  margin: 0;
  color: var(--vt-text-subtle);
  font-size: var(--vt-fs-body-sm);
}

.dp__link {
  color: var(--vt-accent);
}

.dp__scroll {
  overflow-x: auto;
}
</style>
