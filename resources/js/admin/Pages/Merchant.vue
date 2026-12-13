<script setup lang="ts">
import { Head, Link } from '@inertiajs/vue3'
import {
  VtBadge,
  VtCard,
  VtCardBrand,
  VtDataTable,
  VtEmptyState,
  VtKeyValue,
  VtPageHeader,
  type VtBadgeTone,
  type VtCardBrandName,
  type VtDataColumn,
} from '@venture-co-group/ui'
import { computed } from 'vue'
import { useI18n } from 'vue-i18n'
import AdminLayout from '../Layouts/AdminLayout.vue'
import { formatInstant } from '../Composables/formatInstant'
import { merchantPaymentTone, type MerchantPaymentRow, type MerchantPaymentStatus } from '../Composables/merchantPayments'

// Connect V6a: one merchant, read-only. The requirement codes are ventPay's
// own (never the provider's field names); no provider name or account id.
// Connect V6b (#169 (b)): a charge on a card ventPay cloned onto the merchant's
// account, made outside ventPay. An observation, never money — ventPay ids and
// the card's brand and last four only.
type OffPlatformCharge = { id: string; detectedAt: string; amount: string; state: string; cardBrand: string; cardLast4: string }
type Requirements = { currentlyDue: string[]; pastDue: string[]; eventuallyDue: string[]; pendingVerification: string[] }

const props = defineProps<{
  tenant: string
  merchant: {
    id: string
    externalRef: string
    displayName: string
    status: string
    chargesEnabled: boolean
    payoutsEnabled: boolean
    requirements: Requirements
    disabledReason: string | null
    currentDeadline: string | null
    country: string
    currency: string
    createdAt: string
  }
  payments: MerchantPaymentRow[]
  morePayments: boolean
  offPlatformCharges: OffPlatformCharge[]
  offPlatformCount: number
}>()

const { t, locale } = useI18n()

const tone = computed<VtBadgeTone>(() =>
  props.merchant.status === 'active' ? 'success' : ['restricted', 'rejected'].includes(props.merchant.status) ? 'danger' : 'warning',
)

const groups = computed(() =>
  (['pastDue', 'currentlyDue', 'eventuallyDue', 'pendingVerification'] as const).map((key) => ({ key, codes: props.merchant.requirements[key] })),
)

const BRANDS: readonly VtCardBrandName[] = ['visa', 'mastercard', 'amex', 'discover', 'jcb', 'unionpay']
const brandOf = (brand: string): VtCardBrandName => ((BRANDS as readonly string[]).includes(brand) ? (brand as VtCardBrandName) : 'unknown')

const offPlatformColumns = computed<VtDataColumn<OffPlatformCharge>[]>(() => [
  { key: 'detectedAt', label: t('merchant.offPlatformDetected'), mono: true },
  { key: 'cardLast4', label: t('merchant.offPlatformCard') },
  { key: 'state', label: t('merchantPayments.colStatus') },
  { key: 'amount', label: t('merchantPayments.colAmount'), align: 'right' },
])

const columns = computed<VtDataColumn<MerchantPaymentRow>[]>(() => [
  { key: 'createdAt', label: t('merchant.colDate'), mono: true },
  { key: 'status', label: t('merchantPayments.colStatus') },
  { key: 'amount', label: t('merchantPayments.colAmount'), align: 'right' },
])
</script>

<template>
  <AdminLayout>
    <Head :title="merchant.displayName" />

    <Link href="/admin/merchants" class="mch__back">{{ t('merchant.back') }}</Link>

    <VtPageHeader :title="merchant.displayName">
      <template #description>
        <span class="mch__lede">
          <VtBadge :tone="tone">{{ t(`merchantStatus.${merchant.status}`) }}</VtBadge>
          <code class="mch__code">{{ merchant.externalRef }}</code>
        </span>
      </template>
    </VtPageHeader>

    <div class="mch__layout">
      <div class="mch__main">
        <VtCard :title="t('merchant.requirements')" :heading-level="2" :aria-label="t('merchant.requirements')">
          <p v-if="groups.every((g) => !g.codes.length)" class="mch__meta">{{ t('merchants.nothingDue') }}</p>
          <template v-for="group in groups" :key="group.key">
            <VtKeyValue v-if="group.codes.length" :label="t(`merchant.req.${group.key}`)">
              <span class="mch__codes">
                <VtBadge v-for="code in group.codes" :key="code" :tone="group.key === 'pastDue' ? 'danger' : 'neutral'">{{ t(`requirementCode.${code}`) }}</VtBadge>
              </span>
            </VtKeyValue>
          </template>
          <VtKeyValue v-if="merchant.disabledReason" :label="t('merchant.disabledReason')" :value="t(`disabledReason.${merchant.disabledReason}`)" />
          <VtKeyValue v-if="merchant.currentDeadline" :label="t('merchant.deadline')" :value="formatInstant(merchant.currentDeadline, locale)" />
        </VtCard>

        <VtCard :title="t('merchant.payments')" :heading-level="2" :flush="payments.length > 0" :aria-label="t('merchant.payments')">
          <VtEmptyState v-if="!payments.length" :title="t('merchantPayments.none')" icon="wallet" />
          <VtDataTable v-else :columns="columns" :rows="payments" row-key="id" role="region" :aria-label="t('merchant.payments')">
            <template #cell="{ row, column, value }">
              <Link v-if="column.key === 'createdAt'" :href="`/admin/merchant-payments/${row.id}`" class="mch__link">{{ value }}</Link>
              <VtBadge v-else-if="column.key === 'status'" :tone="merchantPaymentTone(row.status)">{{ t(`merchantPaymentStatus.${row.status}`) }}</VtBadge>
              <span v-else class="mch__number">{{ row.amount }}</span>
            </template>
          </VtDataTable>
          <p v-if="morePayments" class="mch__meta">{{ t('merchant.morePayments') }}</p>
        </VtCard>
      </div>

      <div class="mch__side">
        <VtCard v-if="offPlatformCount > 0" :title="t('merchant.offPlatform')" :heading-level="2" flush :aria-label="t('merchant.offPlatform')">
          <p class="mch__flag">
            <VtBadge tone="warning">{{ t('merchant.offPlatformFlag', { count: offPlatformCount }, offPlatformCount) }}</VtBadge>
          </p>
          <p class="mch__meta">{{ t('merchant.offPlatformLede') }}</p>
          <VtDataTable :columns="offPlatformColumns" :rows="offPlatformCharges" row-key="id" role="region" :aria-label="t('merchant.offPlatform')">
            <template #cell="{ row, column }">
              <span v-if="column.key === 'detectedAt'" class="mch__number">{{ formatInstant(row.detectedAt, locale) }}</span>
              <VtCardBrand v-else-if="column.key === 'cardLast4'" :brand="brandOf(row.cardBrand)" :last4="row.cardLast4" :unknown-label="t('payment.cardUnknown')" :expiry-label="t('payment.cardExpiry')" />
              <VtBadge v-else-if="column.key === 'state'" :tone="merchantPaymentTone(row.state as MerchantPaymentStatus)">{{ t(`merchantPaymentStatus.${row.state}`) }}</VtBadge>
              <span v-else class="mch__number">{{ row.amount }}</span>
            </template>
          </VtDataTable>
        </VtCard>

        <VtCard :title="t('merchant.facts')" :heading-level="2" :aria-label="t('merchant.facts')">
          <VtKeyValue :label="t('merchant.charges')" :value="merchant.chargesEnabled ? t('drawer.yes') : t('drawer.no')" />
          <VtKeyValue :label="t('merchant.payouts')" :value="merchant.payoutsEnabled ? t('drawer.yes') : t('drawer.no')" />
          <VtKeyValue :label="t('merchant.country')" :value="merchant.country" />
          <VtKeyValue :label="t('merchant.currency')" :value="merchant.currency" />
          <VtKeyValue :label="t('merchant.created')" :value="merchant.createdAt" />
        </VtCard>
      </div>
    </div>
  </AdminLayout>
</template>

<style scoped>
.mch__back,
.mch__link {
  color: var(--vt-accent);
  font: var(--vt-type-body-s-medium);
}

.mch__lede,
.mch__codes {
  display: inline-flex;
  flex-wrap: wrap;
  align-items: center;
  gap: var(--vt-space-2);
}

.mch__code {
  color: var(--vt-text-secondary);
  font: var(--vt-type-mono-s);
}

.mch__layout {
  display: grid;
  grid-template-columns: minmax(0, 2fr) minmax(0, 1fr);
  align-items: start;
  gap: var(--vt-space-5);
}

.mch__main,
.mch__side {
  display: flex;
  flex-direction: column;
  gap: var(--vt-space-5);
  min-inline-size: 0;
}

.mch__flag {
  margin: 0 0 var(--vt-space-2);
}

.mch__number {
  font-variant-numeric: tabular-nums;
}

.mch__meta {
  margin: 0;
  color: var(--vt-text-secondary);
  font: var(--vt-type-caption);
}

@media (max-width: 64rem) {
  .mch__layout {
    grid-template-columns: minmax(0, 1fr);
  }
}
</style>
