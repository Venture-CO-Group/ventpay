<script setup lang="ts">
import { VtButton } from '@venture-co-group/ui'
import { ref } from 'vue'
import { useI18n } from 'vue-i18n'
import MoneyActionDialog, { type MoneyLimits } from './MoneyActionDialog.vue'

// The credit-note affordance of a billing document (UI v2 U9). Mounted by the
// document page with the backend's `credit` prop; null means nothing renders.
defineProps<{
  documentId: string
  credit: { creditable: string; creditableMinor: number; currency: string; reasonCodes: string[]; limits: MoneyLimits }
}>()

const { t } = useI18n()
const open = ref(false)
</script>

<template>
  <div class="cd">
    <VtButton variant="subtle" @click="open = true">{{ t('creditDialog.open') }}</VtButton>
    <MoneyActionDialog
      :open="open"
      kind="credit"
      bag="credit"
      :endpoint="`/admin/documents/${documentId}/credit`"
      :available="credit.creditable"
      :currency="credit.currency"
      :reason-codes="credit.reasonCodes"
      :limits="credit.limits"
      @close="open = false"
    />
  </div>
</template>
