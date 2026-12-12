<script setup lang="ts">
import { VtButton } from '@venture-co-group/ui'
import { ref } from 'vue'
import { useI18n } from 'vue-i18n'
import MoneyActionDialog, { type MoneyLimits } from './MoneyActionDialog.vue'

// The refund affordance of a payment (UI v2 U9): the button and its dialog.
// Mounted by the payment page with the backend's `refund` prop; when the prop
// is null (nothing refundable, not allowed, tenant offboarded) nothing renders.
// Connect V6a: a merchant payment's refund is the same dialog on its own
// endpoint (`/admin/merchant-payments/{id}/refund`), with the `/v1` reasons.
const props = defineProps<{
  paymentId: string
  refund: { refundable: string; refundableMinor: number; currency: string; reasonCodes: string[]; limits: MoneyLimits }
  endpoint?: string
}>()

const { t } = useI18n()
const open = ref(false)
</script>

<template>
  <div class="rd">
    <VtButton variant="ghost" @click="open = true">{{ t('refundDialog.open') }}</VtButton>
    <MoneyActionDialog
      :open="open"
      kind="refund"
      bag="refund"
      :endpoint="props.endpoint ?? `/admin/payments/${paymentId}/refund`"
      :available="refund.refundable"
      :currency="refund.currency"
      :reason-codes="refund.reasonCodes"
      :limits="refund.limits"
      @close="open = false"
    />
  </div>
</template>
