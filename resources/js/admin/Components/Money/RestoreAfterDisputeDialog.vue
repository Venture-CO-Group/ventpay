<script setup lang="ts">
import { VtButton, VtField, VtModal, VtTextarea } from '@venture-co-group/ui'
import { computed, ref } from 'vue'
import { useI18n } from 'vue-i18n'
import { useMoneyAction } from '../../Composables/useMoneyAction'

// HUMAN-QUEUE #105 (b): the owner's button to put a subscription back into
// service after a lost dispute — the same Domain act as the console command,
// with a reason and an Idempotency-Key. Mounted only for an owner while a hold
// is open (the backend decides; the prop is null otherwise).
const props = defineProps<{ subscriptionId: string }>()

const { t } = useI18n()
const { busy, errors, submit } = useMoneyAction(() => `/admin/subscriptions/${props.subscriptionId}/restore-after-dispute`, 'restore')

const open = ref(false)
const reason = ref('')
const refusal = computed(() => (errors.value.action ? t(`restoreDialog.errors.${errors.value.action}`) : null))

const send = (): void => {
  submit({ reason: reason.value }, () => {
    reason.value = ''
    open.value = false
  })
}
</script>

<template>
  <div class="rad">
    <VtButton variant="ghost" @click="open = true">{{ t('restoreDialog.open') }}</VtButton>
    <VtModal :open="open" :title="t('restoreDialog.title')" @close="open = false">
      <form class="rad__form" @submit.prevent="send">
        <p class="rad__meta">{{ t('restoreDialog.note') }}</p>
        <VtField :label="t('moneyAction.reason')" :hint="t('moneyAction.reasonHint')" :error="errors.reason" required>
          <VtTextarea v-model="reason" :rows="3" :invalid="!!errors.reason" />
        </VtField>
        <p v-if="errors.tenant_offboarded" class="rad__refused" role="alert">{{ t('moneyAction.errors.tenant_offboarded') }}</p>
        <p v-if="refusal" class="rad__refused" role="alert">{{ refusal }}</p>
        <div class="rad__actions">
          <VtButton variant="ghost" type="button" @click="open = false">{{ t('moneyAction.cancel') }}</VtButton>
          <VtButton type="submit" :loading="busy" :disabled="busy">{{ t('restoreDialog.submit') }}</VtButton>
        </div>
      </form>
    </VtModal>
  </div>
</template>

<style scoped>
.rad__form {
  display: flex;
  flex-direction: column;
  gap: var(--vt-space-3);
}

.rad__meta {
  margin: 0;
  color: var(--vt-text-tertiary);
  font-size: var(--vt-type-body-m-size);
}

.rad__refused {
  margin: 0;
  color: var(--vt-status-warning);
  font-size: var(--vt-type-body-m-size);
}

.rad__actions {
  display: flex;
  gap: var(--vt-space-3);
  justify-content: flex-end;
}
</style>
