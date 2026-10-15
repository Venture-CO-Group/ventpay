<script setup lang="ts">
import { VtButton, VtField, VtInput, VtModal, VtSelect, VtTextarea } from '@venture-co-group/ui'
import { computed, ref } from 'vue'
import { useI18n } from 'vue-i18n'
import { useMoneyAction } from '../../Composables/useMoneyAction'

// The shared body of the refund and the credit dialogs (UI v2 U9, ADR 0005):
// an amount in minor units, a coded reason, and the person's own words. The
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

// Whole minor units only — the one check the screen makes, and it is a shape
// check on what was typed, not arithmetic on money.
const send = (): void => {
  amountInvalid.value = !/^[1-9]\d{0,11}$/.test(amount.value.trim())
  if (amountInvalid.value) return
  submit(
    { amount_minor: Number.parseInt(amount.value.trim(), 10), reason_code: reasonCode.value, reason: reason.value },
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
        :error="amountInvalid ? t('moneyAction.errors.amount') : errors.amount_minor"
        required
      >
        <VtInput v-model="amount" type="text" :invalid="amountInvalid || !!errors.amount_minor" />
      </VtField>
      <VtField :label="t('moneyAction.reasonCode')" :error="errors.reason_code" required>
        <VtSelect v-model="reasonCode" :options="options" />
      </VtField>
      <VtField :label="t('moneyAction.reason')" :hint="t('moneyAction.reasonHint')" :error="errors.reason" required>
        <VtTextarea v-model="reason" :rows="3" :invalid="!!errors.reason" />
      </VtField>

      <p v-if="offboarded" class="mad__refused" role="alert">{{ offboarded }}</p>
      <p v-if="refusal" class="mad__refused" role="alert">{{ refusal }}</p>

      <div class="mad__actions">
        <VtButton variant="ghost" type="button" @click="emit('close')">{{ t('moneyAction.cancel') }}</VtButton>
        <VtButton type="submit" :loading="busy" :disabled="busy">{{ t(`${kind}Dialog.submit`) }}</VtButton>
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
  color: var(--vt-text-subtle);
  font-size: var(--vt-fs-body-sm);
}

.mad__refused {
  margin: 0;
  color: var(--vt-color-warning);
  font-size: var(--vt-fs-body-sm);
}

.mad__actions {
  display: flex;
  gap: var(--vt-space-3);
  justify-content: flex-end;
}
</style>
