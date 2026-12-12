<script setup lang="ts">
import { Head, Link } from '@inertiajs/vue3'
import {
  VtBadge,
  VtBanner,
  VtCard,
  VtCardBrand,
  VtDataTable,
  VtEmptyState,
  VtKeyValue,
  VtPageHeader,
  type VtCardBrandName,
  type VtDataColumn,
} from '@venture-co-group/ui'
import { computed } from 'vue'
import { useI18n } from 'vue-i18n'
import AdminLayout from '../Layouts/AdminLayout.vue'
import RefundDialog from '../Components/Money/RefundDialog.vue'
import type { MoneyLimits } from '../Components/Money/MoneyActionDialog.vue'
import { merchantPaymentTone, type MerchantPaymentRow } from '../Composables/merchantPayments'

// Connect V6a: one guest payment to a merchant. The card is brand + last four
// (D1); no provider reference. The refund dialog is the platform one on the
// merchant endpoint: limits and the step-up are the server's.
type Refund = { id: string; amount: string; amountMinor: number; status: string; origin: string; reason: string | null; createdAt: string }

const props = defineProps<{
  tenant: string
  payment: MerchantPaymentRow & {
    merchantName: string | null
    platformFee: string
    platformFeeRefunded: string
    externalRef: string | null
    succeededAt: string | null
    card: { brand: string; last4: string } | null
  }
  refunds: Refund[]
  refund: { refundable: string; refundableMinor: number; currency: string; reasonCodes: string[]; limits: MoneyLimits } | null
  refundDone: { refunded: boolean; amount: string; state: string } | null
}>()

const { t } = useI18n()

const BRANDS: readonly VtCardBrandName[] = ['visa', 'mastercard', 'amex', 'discover', 'jcb', 'unionpay']
const cardBrand = computed<VtCardBrandName>(() => {
  const brand = props.payment.card?.brand ?? ''
  return (BRANDS as readonly string[]).includes(brand) ? (brand as VtCardBrandName) : 'unknown'
})

const refundColumns = computed<VtDataColumn<Refund>[]>(() => [
  { key: 'amount', label: t('merchantPayment.refundAmount'), align: 'right' },
  { key: 'status', label: t('merchantPayments.colStatus') },
  { key: 'origin', label: t('merchantPayment.refundOrigin') },
  { key: 'createdAt', label: t('merchant.colDate'), mono: true },
])
</script>

<template>
  <AdminLayout>
    <Head :title="t('nav.merchantPayments')" />

    <Link :href="`/admin/merchants/${payment.merchantId}`" class="mpy__back">{{ t('merchantPayment.back', { name: payment.merchantName ?? '—' }) }}</Link>

    <VtPageHeader :title="t(`merchantPurpose.${payment.purpose}`)">
      <template #description>
        <span class="mpy__lede">
          <strong class="mpy__number">{{ payment.amount }}</strong>
          <VtBadge :tone="merchantPaymentTone(payment.status)">{{ t(`merchantPaymentStatus.${payment.status}`) }}</VtBadge>
          <VtBadge v-if="payment.disputed" tone="danger">{{ t('merchantPayments.disputed') }}</VtBadge>
        </span>
      </template>
      <template v-if="refund" #actions>
        <RefundDialog :payment-id="payment.id" :refund="refund" :endpoint="`/admin/merchant-payments/${payment.id}/refund`" />
      </template>
    </VtPageHeader>

    <VtBanner v-if="refundDone" tone="success" role="status">{{ t('refundDialog.done', { amount: refundDone.amount }) }}</VtBanner>

    <div class="mpy__layout">
      <div class="mpy__main">
        <VtCard :aria-label="t('merchantPayment.amounts')">
          <VtKeyValue :label="t('merchantPayments.colAmount')"><span class="mpy__number">{{ payment.amount }}</span></VtKeyValue>
          <VtKeyValue :label="t('merchantPayment.refunded')"><span class="mpy__number">{{ payment.refunded }}</span></VtKeyValue>
          <VtKeyValue :label="t('merchantPayment.platformFee')"><span class="mpy__number">{{ payment.platformFee }}</span></VtKeyValue>
          <VtKeyValue :label="t('merchantPayment.platformFeeRefunded')"><span class="mpy__number">{{ payment.platformFeeRefunded }}</span></VtKeyValue>
          <VtKeyValue :label="t('merchantPayment.session')" :value="payment.offSession ? t('merchantPayments.offSession') : t('merchantPayment.onSession')" />
          <VtKeyValue :label="t('merchant.colDate')" :value="payment.createdAt" />
          <VtKeyValue :label="t('merchantPayment.succeeded')" :value="payment.succeededAt ?? '—'" />
          <VtKeyValue v-if="payment.failureCode" :label="t('merchantPayment.failure')"><code class="mpy__code">{{ payment.failureCode }}</code></VtKeyValue>
          <VtKeyValue v-if="payment.externalRef" :label="t('merchantPayment.externalRef')"><code class="mpy__code">{{ payment.externalRef }}</code></VtKeyValue>
        </VtCard>

        <VtCard :title="t('merchantPayment.refunds')" :heading-level="2" :flush="refunds.length > 0" :aria-label="t('merchantPayment.refunds')">
          <VtEmptyState v-if="!refunds.length" :title="t('merchantPayment.noRefunds')" icon="arrow-up-right" />
          <VtDataTable v-else :columns="refundColumns" :rows="refunds" row-key="id" role="region" :aria-label="t('merchantPayment.refunds')">
            <template #cell="{ row, column, value }">
              <template v-if="column.key === 'status'">{{ t(`merchantRefundStatus.${row.status}`) }}</template>
              <template v-else-if="column.key === 'origin'">{{ t(`merchantPayment.origin.${row.origin}`) }}</template>
              <span v-else-if="column.key === 'amount'" class="mpy__number">{{ value }}</span>
              <template v-else>{{ value }}</template>
            </template>
          </VtDataTable>
        </VtCard>
      </div>

      <div class="mpy__side">
        <VtCard :title="t('payment.card')" :heading-level="2" :aria-label="t('payment.card')">
          <VtCardBrand v-if="payment.card" :brand="cardBrand" :last4="payment.card.last4" :unknown-label="t('payment.cardUnknown')" :expiry-label="t('payment.cardExpiry')" />
          <p v-else class="mpy__meta">{{ t('payment.noCard') }}</p>
        </VtCard>
      </div>
    </div>
  </AdminLayout>
</template>

<style scoped>
.mpy__back {
  color: var(--vt-accent);
  font: var(--vt-type-body-s-medium);
}

.mpy__lede {
  display: inline-flex;
  flex-wrap: wrap;
  align-items: center;
  gap: var(--vt-space-2);
}

.mpy__layout {
  display: grid;
  grid-template-columns: minmax(0, 2fr) minmax(0, 1fr);
  align-items: start;
  gap: var(--vt-space-5);
}

.mpy__main,
.mpy__side {
  display: flex;
  flex-direction: column;
  gap: var(--vt-space-5);
  min-inline-size: 0;
}

.mpy__number {
  font-variant-numeric: tabular-nums;
}

.mpy__code {
  font: var(--vt-type-mono-s);
}

.mpy__meta {
  margin: 0;
  color: var(--vt-text-secondary);
  font: var(--vt-type-caption);
}

@media (max-width: 64rem) {
  .mpy__layout {
    grid-template-columns: minmax(0, 1fr);
  }
}
</style>
