<script setup lang="ts">
import { Head, Link, router } from '@inertiajs/vue3'
import {
  VtBadge,
  VtBanner,
  VtCard,
  VtCardBrand,
  VtDataTable,
  VtEmptyState,
  VtKeyValue,
  VtMoneyRail,
  VtPageHeader,
  VtStatusButton,
  type VtBadgeTone,
  type VtCardBrandName,
  type VtDataColumn,
  type VtMoneyRailStep,
  type VtStatusButtonState,
} from '@venture-co-group/ui'
import { computed } from 'vue'
import { useI18n } from 'vue-i18n'
import AdminLayout from '../Layouts/AdminLayout.vue'
import RefundDialog from '../Components/Money/RefundDialog.vue'
import RestoreAfterDisputeDialog from '../Components/Money/RestoreAfterDisputeDialog.vue'
import type { MoneyLimits } from '../Components/Money/MoneyActionDialog.vue'
import { formatInstant } from '../Composables/formatInstant'
import { type PaymentRailState } from '../Components/MoneyRail.vue'

type Attempt = { ordinal: number; offSession: boolean; state: PaymentRailState; failureCode: string | null; attemptedAt: string }
type Refund = { amount: string; state: PaymentRailState; reasonCode: string; failureCode: string | null; refundedAt: string | null; reversedAt: string | null }
type Dispute = {
  state: string
  amount: string
  withheld: boolean
  reason: string | null
  openedAt: string
  respondBy: string | null
  resolvedAt: string | null
}

// `expectedOn` is the gateway's expected day, already formatted by the server
// (M7.12); present only on a step whose time is not known yet.
type RailStepProp = { key: string; state: VtMoneyRailStep['state']; at: string | null; expectedOn: string | null }
type CardProp = { brand: string | null; lastFour: string | null; expiry: string | null; detached: boolean }
type FeesProp = { psp: string | null; net: string | null; dispute: string | null }
type FxProp = { currency: string; unit: number; rate: string; source: string; quoteDate: string }
type PdfProp = { status: VtStatusButtonState; number: string | null }

const BRANDS: readonly VtCardBrandName[] = ['visa', 'mastercard', 'amex', 'discover', 'jcb', 'unionpay']

// Named fields only — no provider reference, no idempotency key.
const props = defineProps<{
  payment: {
    id: string
    billingDocumentId: string
    customerId: string
    customerName: string | null
    state: PaymentRailState
    amount: string
    refunded: string
    refundsInFlight: string
    withheld: string
    failureCode: string | null
    settledAt: string | null
    createdAt: string | null
  }
  // The rail's steps, oldest first. Times are the server's; amounts below are
  // formatted by the server too — this page adds nothing up.
  rail: RailStepProp[]
  card: CardProp | null
  fees: FeesProp | null
  fx: FxProp | null
  pdf: PdfProp
  attempts: Attempt[]
  refunds: Refund[]
  disputes: Dispute[]
  // UI v2 U9: null when nothing can be refunded, the role may not, or the
  // tenant has left — the backend decides, the page only mounts the dialogs.
  refund: { refundable: string; refundableMinor: number; currency: string; reasonCodes: string[]; limits: MoneyLimits } | null
  // HUMAN-QUEUE #105 (b): owner only, while a lost dispute's hold is open.
  restore: { subscriptionId: string } | null
  refundDone: { refunded: boolean; amount: string; state: string } | null
  restoreDone: { restored: boolean } | null
}>()

const { t, locale } = useI18n()

const railSteps = computed<VtMoneyRailStep[]>(() =>
  props.rail.map((step) => ({
    key: step.key,
    label: t(`payment.step.${step.key}`),
    state: step.state,
    at: step.at
      ? formatInstant(step.at, locale.value)
      : step.expectedOn
        ? t('payment.expectedOn', { date: step.expectedOn })
        : t('payment.railUnknownTime'),
  })),
)

const railStateLabels = computed(() => ({
  done: t('payment.stepState.done'),
  current: t('payment.stepState.current'),
  pending: t('payment.stepState.pending'),
  failed: t('payment.stepState.failed'),
}))

const cardBrand = computed<VtCardBrandName>(() => {
  const brand = props.card?.brand ?? ''
  return (BRANDS as readonly string[]).includes(brand) ? (brand as VtCardBrandName) : 'unknown'
})

const pdfLabels = computed(() => ({
  idle: t('payment.pdfStatus.idle'),
  pending: t('payment.pdfStatus.pending'),
  success: t('payment.pdfStatus.success'),
  error: t('payment.pdfStatus.error'),
  disabled: t('payment.pdfStatus.disabled'),
}))

// There is no PDF endpoint to link to (no `/v1` one exists, and the admin does
// not serve the file): the button states the invoice's state and opens the
// document page, where the fiscal records live.
function openDocument(): void {
  router.visit(`/admin/documents/${props.payment.billingDocumentId}`)
}

const attemptColumns = computed<VtDataColumn<Attempt>[]>(() => [
  { key: 'ordinal', label: '#' },
  { key: 'state', label: t('payment.attempts') },
  { key: 'offSession', label: t('payment.offSession') },
  { key: 'failureCode', label: t('payment.failure'), mono: true },
  { key: 'attemptedAt', label: t('payment.opened'), mono: true },
])

// The DataTable keys its rows; a refund has no id on this page, so the position is it.
type RefundRow = Refund & { key: number }
const refundRows = computed<RefundRow[]>(() => props.refunds.map((row, key) => ({ ...row, key })))

// A dispute's state as a badge: the word always, the tone only underlines it.
function disputeTone(state: string): VtBadgeTone {
  if (state === 'lost') return 'danger'
  if (state === 'won') return 'success'
  if (state === 'needs_response' || state === 'warning_needs_response') return 'warning'

  return 'neutral'
}

const refundColumns = computed<VtDataColumn<RefundRow>[]>(() => [
  { key: 'amount', label: t('payment.amount'), align: 'right', mono: true },
  { key: 'state', label: t('payment.refunds') },
  { key: 'reasonCode', label: t('payment.reasonCode'), mono: true },
  { key: 'refundedAt', label: t('payment.settled'), mono: true },
  { key: 'reversedAt', label: t('payment.cameBack'), mono: true },
])
</script>

<template>
  <AdminLayout>
    <Head :title="t('nav.payments')" />

    <Link href="/admin/payments" class="pay__back">{{ t('payment.back') }}</Link>

    <VtPageHeader :title="payment.customerName ?? t('payments.unknownCustomer')">
      <template #description>
        <span class="pay__lede">
          <strong class="pay__number">{{ payment.amount }}</strong>
          <VtBadge :tone="payment.state === 'succeeded' ? 'success' : payment.state === 'failed' ? 'danger' : 'neutral'">{{ t(`paymentState.${payment.state}`) }}</VtBadge>
          <span v-if="payment.failureCode">{{ payment.failureCode }}</span>
        </span>
      </template>
      <template v-if="refund || restore" #actions>
        <!-- UI v2 U9: the refund and the restore, as separate components. -->
        <RefundDialog v-if="refund" :payment-id="payment.id" :refund="refund" />
        <RestoreAfterDisputeDialog v-if="restore" :subscription-id="restore.subscriptionId" />
      </template>
    </VtPageHeader>

    <VtBanner v-if="refundDone" tone="success" role="status">{{ t('refundDialog.done', { amount: refundDone.amount }) }}</VtBanner>
    <VtBanner v-if="restoreDone" tone="success" role="status">{{ t('restoreDialog.done') }}</VtBanner>

    <div class="pay__layout">
      <div class="pay__main">
        <VtCard :aria-label="t('payment.amount')">
          <VtMoneyRail :steps="railSteps" :label="t('payment.railLabel')" :state-labels="railStateLabels" />
          <div class="pay__facts">
            <VtKeyValue :label="t('payment.amount')"><span class="pay__number">{{ payment.amount }}</span></VtKeyValue>
            <VtKeyValue :label="t('payment.refunded')"><span class="pay__number">{{ payment.refunded }}</span></VtKeyValue>
            <VtKeyValue :label="t('payment.refundsInFlight')"><span class="pay__number">{{ payment.refundsInFlight }}</span></VtKeyValue>
            <VtKeyValue :label="t('payment.withheld')"><span class="pay__number">{{ payment.withheld }}</span></VtKeyValue>
            <VtKeyValue :label="t('payment.opened')" :value="payment.createdAt ?? t('payment.none')" />
            <VtKeyValue :label="t('payment.settled')" :value="payment.settledAt ?? t('payment.none')" />
            <VtKeyValue v-if="payment.failureCode" :label="t('payment.failure')"><code class="pay__code">{{ payment.failureCode }}</code></VtKeyValue>
            <VtKeyValue :label="t('payment.document')">
              <Link :href="`/admin/documents/${payment.billingDocumentId}`" class="pay__link">{{ t('payment.document') }}</Link>
            </VtKeyValue>
          </div>
        </VtCard>

        <VtCard :title="t('payment.attempts')" :heading-level="2" :flush="attempts.length > 0" :aria-label="t('payment.attempts')">
          <VtEmptyState v-if="!attempts.length" :title="t('payment.noAttempts')" icon="refresh" />
          <VtDataTable v-else :columns="attemptColumns" :rows="attempts" row-key="ordinal" role="region" :aria-label="t('payment.attempts')">
            <template #cell="{ row, column, value }">
              <template v-if="column.key === 'state'">{{ t(`paymentState.${row.state}`) }}</template>
              <template v-else-if="column.key === 'offSession'">
                {{ row.offSession ? t('payment.offSession') : t('payment.onSession') }}
              </template>
              <template v-else>{{ value ?? t('payment.none') }}</template>
            </template>
          </VtDataTable>
        </VtCard>

        <VtCard :title="t('payment.refunds')" :heading-level="2" :flush="refunds.length > 0" :aria-label="t('payment.refunds')">
          <VtEmptyState v-if="!refunds.length" :title="t('payment.noRefunds')" icon="arrow-up-right" />
          <VtDataTable v-else :columns="refundColumns" :rows="refundRows" row-key="key" role="region" :aria-label="t('payment.refunds')">
            <template #cell="{ row, column, value }">
              <template v-if="column.key === 'state'">{{ t(`paymentState.${row.state}`) }}</template>
              <template v-else>{{ value ?? t('payment.none') }}</template>
            </template>
          </VtDataTable>
        </VtCard>

        <VtCard :title="t('payment.disputes')" :heading-level="2" :aria-label="t('payment.disputes')">
          <VtEmptyState v-if="!disputes.length" :title="t('payment.noDisputes')" icon="alert" />
          <ul v-else class="pay__disputes">
            <li v-for="(dispute, index) in disputes" :key="index" class="pay__dispute">
              <VtBadge :tone="disputeTone(dispute.state)" :data-state="dispute.state">{{ t(`disputeState.${dispute.state}`) }}</VtBadge>
              <span class="pay__number">{{ dispute.amount }}</span>
              <!-- Said by the server: held now, or not. The same amount reads
                   differently on an early inquiry, a lost dispute and a won one. -->
              <span class="pay__meta" :class="{ pay__attention: dispute.withheld }">
                {{ dispute.withheld ? t('payment.disputeWithheld') : t('payment.disputeNotWithheld') }}
              </span>
              <span v-if="dispute.reason" class="pay__meta">{{ t(`disputeReason.${dispute.reason}`) }}</span>
              <span class="pay__meta">{{ t('payment.opened') }}: {{ dispute.openedAt }}</span>
              <span v-if="dispute.respondBy && !dispute.resolvedAt" class="pay__meta pay__attention">
                {{ t('payment.respondBy') }}: {{ dispute.respondBy }}
              </span>
              <span v-if="dispute.resolvedAt" class="pay__meta">{{ t('payment.resolved') }}: {{ dispute.resolvedAt }}</span>
            </li>
          </ul>
        </VtCard>
      </div>

      <div class="pay__side">
        <VtCard :title="t('payment.card')" :heading-level="2" :aria-label="t('payment.card')">
          <template v-if="card">
            <VtCardBrand
              :brand="cardBrand"
              :last4="card.lastFour ?? '0000'"
              :expiry="card.expiry ?? undefined"
              :unknown-label="t('payment.cardUnknown')"
              :expiry-label="t('payment.cardExpiry')"
            />
            <p v-if="card.detached" class="pay__meta pay__attention">{{ t('payment.cardDetached') }}</p>
          </template>
          <p v-else class="pay__meta">{{ t('payment.noCard') }}</p>
        </VtCard>

        <VtCard :title="t('payment.fees')" :heading-level="2" :aria-label="t('payment.fees')">
          <template v-if="fees">
            <VtKeyValue v-if="fees.psp" :label="t('payment.feeAmount')"><span class="pay__number">{{ fees.psp }}</span></VtKeyValue>
            <VtKeyValue v-if="fees.net" :label="t('payment.feeNet')"><span class="pay__number">{{ fees.net }}</span></VtKeyValue>
            <VtKeyValue v-if="fees.dispute" :label="t('payment.feeDispute')"><span class="pay__number">{{ fees.dispute }}</span></VtKeyValue>
          </template>
          <p v-else class="pay__meta">{{ t('payment.feesPending') }}</p>
        </VtCard>

        <VtCard :title="t('payment.fx')" :heading-level="2" :aria-label="t('payment.fx')">
          <template v-if="fx">
            <VtKeyValue :label="t('payment.fxRate')">
              <span class="pay__number">{{ t('payment.fxRateValue', { unit: fx.unit, currency: fx.currency, rate: fx.rate }) }}</span>
            </VtKeyValue>
            <VtKeyValue :label="t('payment.fxSource')" :value="fx.source" />
            <VtKeyValue :label="t('payment.fxDate')" :value="fx.quoteDate" />
            <p class="pay__meta">{{ t('payment.fxNote') }}</p>
          </template>
          <p v-else class="pay__meta">{{ t('payment.fxNone') }}</p>
        </VtCard>

        <VtCard :title="t('payment.pdf')" :heading-level="2" :aria-label="t('payment.pdf')">
          <VtStatusButton :status="pdf.status" :labels="pdfLabels" @click="openDocument" />
          <p v-if="pdf.number" class="pay__meta pay__number">{{ t('payment.pdfNumber', { number: pdf.number }) }}</p>
        </VtCard>
      </div>
    </div>
  </AdminLayout>
</template>

<style scoped>
.pay__back {
  align-self: flex-start;
  color: var(--vt-text-secondary);
  font: var(--vt-type-body-s);
}

.pay__lede {
  display: inline-flex;
  flex-wrap: wrap;
  align-items: center;
  gap: var(--vt-space-2);
}

/* The payment's money and history on the left, its instrument and paperwork on the right. */
.pay__layout {
  display: grid;
  grid-template-columns: minmax(0, 2fr) minmax(0, 1fr);
  align-items: start;
  gap: var(--vt-space-5);
}

.pay__main,
.pay__side {
  display: flex;
  flex-direction: column;
  gap: var(--vt-space-5);
  min-inline-size: 0;
}

.pay__facts {
  display: flex;
  flex-direction: column;
  margin-block-start: var(--vt-space-4);
}

.pay__number {
  font-variant-numeric: tabular-nums;
}

.pay__code {
  font: var(--vt-type-mono-s);
}

.pay__link {
  color: var(--vt-accent);
}

.pay__meta {
  margin: 0;
  color: var(--vt-text-secondary);
  font: var(--vt-type-caption);
}

.pay__attention {
  color: var(--vt-status-warning);
}

.pay__disputes {
  display: flex;
  flex-direction: column;
  gap: var(--vt-space-3);
  margin: 0;
  padding: 0;
  list-style: none;
}

.pay__dispute {
  display: flex;
  flex-wrap: wrap;
  align-items: center;
  gap: var(--vt-space-2);
}

.pay__dispute + .pay__dispute {
  padding-block-start: var(--vt-space-3);
  border-block-start: thin solid var(--vt-border-subtle);
}

@media (max-width: 64rem) {
  .pay__layout {
    grid-template-columns: minmax(0, 1fr);
  }
}
</style>
