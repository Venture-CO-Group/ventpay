<script setup lang="ts">
import { VtBanner, VtButton, VtField, VtInput, VtModal, VtSelect, VtTextarea } from '@venture-co-group/ui'
import { computed, onBeforeUnmount, ref } from 'vue'
import { useI18n } from 'vue-i18n'
import { useMoneyAction } from '../../Composables/useMoneyAction'

// The shared body of the refund and the credit dialogs (UI v2 U9, ADR 0005):
// an amount as decimal text, a coded reason, and the person's own words. The
// limits are a HINT from the backend; the server asks again on every submit.
export type MoneyLimits = { perTransaction: string | null; daily: string | null; remainingToday: string | null; threshold: string }

const props = defineProps<{
  open: boolean
  endpoint: string
  bag: string
  // 'refund' | 'credit': the i18n section holding the dialog's own words.
  kind: 'refund' | 'credit'
  // What is still refundable / creditable, as the backend formatted it.
  available: string
  currency: string
  reasonCodes: string[]
  limits: MoneyLimits
}>()

const emit = defineEmits<{ close: [] }>()

const { t } = useI18n()
const { busy, errors, submit } = useMoneyAction(() => props.endpoint, props.bag)

const amount = ref('')
const reasonCode = ref(props.reasonCodes[0] ?? 'other')
const reason = ref('')
const amountInvalid = ref(false)

const options = computed(() => props.reasonCodes.map((code) => ({ value: code, label: t(`moneyAction.reasonCodes.${code}`) })))
const refusal = computed(() => (errors.value.action ? t(`moneyAction.errors.${errors.value.action}`) : null))
const offboarded = computed(() => (errors.value.tenant_offboarded ? t('moneyAction.errors.tenant_offboarded') : null))

// Decimal TEXT ("12" or "12.50"), sent as typed: the server reads it with the
// currency's exponent. The one check here is a shape check on what was typed,
// not arithmetic on money — the screen never turns it into a number.
// THE STEP-UP (ADR 0005): above the threshold the server answers with where
// to prove a fresh second factor. It opens in its own window so this form —
// its values and its Idempotency-Key — stays as it is; when that window says
// "satisfied", the SAME request goes again, and the server lets exactly it
// through once.
const stepUpUrl = computed(() => (errors.value.action === 'step_up_required' ? (errors.value.step_up_url ?? null) : null))
const waitingForStepUp = ref(false)
const popupBlocked = ref(false)
let stepUpWindow: Window | null = null

const onStepUpMessage = (event: MessageEvent): void => {
  if (event.origin !== window.location.origin || event.source !== stepUpWindow) return
  const data = event.data as { type?: string; outcome?: string } | null
  if (!data || data.type !== 'ventpay.step_up') return
  waitingForStepUp.value = false
  if (data.outcome === 'satisfied') send()
}

const confirmStepUp = (): void => {
  // Only this site's own step-up page, whatever the error bag says.
  if (!stepUpUrl.value || !stepUpUrl.value.startsWith('/admin/step-up/')) return
  popupBlocked.value = false
  const opened = window.open(stepUpUrl.value, 'ventpay-step-up', 'popup,width=520,height=720')
  if (!opened) {
    popupBlocked.value = true
    return
  }
  stepUpWindow = opened
  waitingForStepUp.value = true
  window.addEventListener('message', onStepUpMessage)
  // Closed without an answer: the button comes back.
  const watch = window.setInterval(() => {
    if (opened.closed) {
      window.clearInterval(watch)
      waitingForStepUp.value = false
    }
  }, 500)
}

onBeforeUnmount(() => window.removeEventListener('message', onStepUpMessage))

const send = (): void => {
  amountInvalid.value = !/^\d{1,16}(?:[.,]\d+)?$/.test(amount.value.trim())
  if (amountInvalid.value) return
  submit(
    { amount: amount.value.trim(), reason_code: reasonCode.value, reason: reason.value },
    () => {
      amount.value = ''
      reason.value = ''
      emit('close')
    },
  )
}
</script>

<template>
  <VtModal :open="open" :title="t(`${kind}Dialog.title`)" @close="emit('close')">
    <form class="mad" @submit.prevent="send">
      <p class="mad__meta">{{ t(`${kind}Dialog.available`, { amount: available }) }}</p>
      <p v-if="limits.perTransaction !== null" class="mad__meta">
        {{ t('moneyAction.limits', { perTransaction: limits.perTransaction, remaining: limits.remainingToday }) }}
      </p>
      <p class="mad__meta">{{ t('moneyAction.stepUp', { threshold: limits.threshold }) }}</p>

      <VtField
        :label="t('moneyAction.amount', { currency })"
        :hint="t('moneyAction.amountHint')"
        :error="amountInvalid ? t('moneyAction.errors.amount') : errors.amount"
        required
      >
        <VtInput v-model="amount" type="text" inputmode="decimal" :invalid="amountInvalid || !!errors.amount" />
      </VtField>
      <VtField :label="t('moneyAction.reasonCode')" :error="errors.reason_code" required>
        <VtSelect v-model="reasonCode" :options="options" />
      </VtField>
      <VtField :label="t('moneyAction.reason')" :hint="t('moneyAction.reasonHint')" :error="errors.reason" required>
        <VtTextarea v-model="reason" :rows="3" :invalid="!!errors.reason" />
      </VtField>

      <VtBanner v-if="offboarded" tone="danger" role="alert">{{ offboarded }}</VtBanner>
      <VtBanner v-if="refusal" tone="danger" role="alert">{{ refusal }}</VtBanner>
      <VtBanner v-if="popupBlocked" tone="danger" role="alert">{{ t('moneyAction.stepUpPopupBlocked') }}</VtBanner>
      <p v-if="waitingForStepUp" class="mad__meta" role="status">{{ t('moneyAction.stepUpWaiting') }}</p>

      <div class="mad__actions">
        <VtButton variant="ghost" type="button" @click="emit('close')">{{ t('moneyAction.cancel') }}</VtButton>
        <VtButton v-if="stepUpUrl" type="button" :disabled="busy || waitingForStepUp" @click="confirmStepUp">{{ t('moneyAction.stepUpConfirm') }}</VtButton>
        <VtButton v-else type="submit" :loading="busy" :disabled="busy">{{ t(`${kind}Dialog.submit`) }}</VtButton>
      </div>
    </form>
  </VtModal>
</template>

<style scoped>
.mad {
  display: flex;
  flex-direction: column;
  gap: var(--vt-space-3);
}

.mad__meta {
  margin: 0;
  color: var(--vt-text-secondary);
  font: var(--vt-type-caption);
}


.mad__actions {
  display: flex;
  gap: var(--vt-space-3);
  justify-content: flex-end;
}
</style>
