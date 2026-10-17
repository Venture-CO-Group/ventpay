<script setup lang="ts">
import { Head, Link, router } from '@inertiajs/vue3'
import {
  VtCardBrand,
  VtGlassPanel,
  VtMoneyRail,
  VtStatusButton,
  VtTable,
  type VtCardBrandName,
  type VtColumn,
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

type RailStepProp = { key: string; state: VtMoneyRailStep['state']; at: string | null }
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
    at: step.at ? formatInstant(step.at, locale.value) : t('payment.railUnknownTime'),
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

const attemptColumns = computed<VtColumn<Attempt>[]>(() => [
  { key: 'ordinal', label: '#' },
  { key: 'state', label: t('payment.attempts') },
  { key: 'offSession', label: t('payment.offSession') },
  { key: 'failureCode', label: t('payment.failure'), mono: true },
  { key: 'attemptedAt', label: t('payment.opened'), mono: true },
])

const refundColumns = computed<VtColumn<Refund>[]>(() => [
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

    <h1 class="pay__title">{{ payment.customerName ?? t('payments.unknownCustomer') }}</h1>

    <!-- UI v2 U9: the refund and the restore, as separate components. -->
    <p v-if="refundDone" class="pay__done" role="status">{{ t('refundDialog.done', { amount: refundDone.amount }) }}</p>
    <p v-if="restoreDone" class="pay__done" role="status">{{ t('restoreDialog.done') }}</p>
    <div v-if="refund || restore" class="pay__actions">
      <RefundDialog v-if="refund" :payment-id="payment.id" :refund="refund" />
      <RestoreAfterDisputeDialog v-if="restore" :subscription-id="restore.subscriptionId" />
    </div>

    <VtGlassPanel as="section" class="pay__panel" :aria-label="t('payment.amount')">
      <VtMoneyRail :steps="railSteps" :label="t('payment.railLabel')" :state-labels="railStateLabels" />
      <dl class="pay__facts">
        <div class="pay__fact">
          <dt class="pay__label">{{ t('payment.amount') }}</dt>
          <dd class="pay__value pay__number">{{ payment.amount }}</dd>
        </div>
        <div class="pay__fact">
          <dt class="pay__label">{{ t('payment.refunded') }}</dt>
          <dd class="pay__value pay__number">{{ payment.refunded }}</dd>
        </div>
        <div class="pay__fact">
          <dt class="pay__label">{{ t('payment.refundsInFlight') }}</dt>
          <dd class="pay__value pay__number">{{ payment.refundsInFlight }}</dd>
        </div>
        <div class="pay__fact">
          <dt class="pay__label">{{ t('payment.withheld') }}</dt>
          <dd class="pay__value pay__number">{{ payment.withheld }}</dd>
        </div>
        <div class="pay__fact">
          <dt class="pay__label">{{ t('payment.opened') }}</dt>
          <dd class="pay__value">{{ payment.createdAt ?? t('payment.none') }}</dd>
        </div>
        <div class="pay__fact">
          <dt class="pay__label">{{ t('payment.settled') }}</dt>
          <dd class="pay__value">{{ payment.settledAt ?? t('payment.none') }}</dd>
        </div>
        <div v-if="payment.failureCode" class="pay__fact">
          <dt class="pay__label">{{ t('payment.failure') }}</dt>
          <dd class="pay__value pay__number">{{ payment.failureCode }}</dd>
        </div>
        <div class="pay__fact">
          <dt class="pay__label">{{ t('payment.document') }}</dt>
          <dd class="pay__value">
            <Link :href="`/admin/documents/${payment.billingDocumentId}`" class="pay__link">{{ t('payment.document') }}</Link>
          </dd>
        </div>
      </dl>
    </VtGlassPanel>

    <div class="pay__grid">
      <VtGlassPanel as="section" class="pay__panel" :aria-label="t('payment.card')">
        <h2 class="pay__heading">{{ t('payment.card') }}</h2>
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
        <p v-else class="pay__empty">{{ t('payment.noCard') }}</p>
      </VtGlassPanel>

      <VtGlassPanel as="section" class="pay__panel" :aria-label="t('payment.fees')">
        <h2 class="pay__heading">{{ t('payment.fees') }}</h2>
        <dl v-if="fees" class="pay__facts pay__facts--stack">
          <div v-if="fees.psp" class="pay__fact">
            <dt class="pay__label">{{ t('payment.feeAmount') }}</dt>
            <dd class="pay__value pay__number">{{ fees.psp }}</dd>
          </div>
          <div v-if="fees.net" class="pay__fact">
            <dt class="pay__label">{{ t('payment.feeNet') }}</dt>
            <dd class="pay__value pay__number">{{ fees.net }}</dd>
          </div>
          <div v-if="fees.dispute" class="pay__fact">
            <dt class="pay__label">{{ t('payment.feeDispute') }}</dt>
            <dd class="pay__value pay__number">{{ fees.dispute }}</dd>
          </div>
        </dl>
        <p v-else class="pay__empty">{{ t('payment.feesPending') }}</p>
      </VtGlassPanel>

      <VtGlassPanel as="section" class="pay__panel" :aria-label="t('payment.fx')">
        <h2 class="pay__heading">{{ t('payment.fx') }}</h2>
        <dl v-if="fx" class="pay__facts pay__facts--stack">
          <div class="pay__fact">
            <dt class="pay__label">{{ t('payment.fxRate') }}</dt>
            <dd class="pay__value pay__number">
              {{ t('payment.fxRateValue', { unit: fx.unit, currency: fx.currency, rate: fx.rate }) }}
            </dd>
          </div>
          <div class="pay__fact">
            <dt class="pay__label">{{ t('payment.fxSource') }}</dt>
            <dd class="pay__value pay__number">{{ fx.source }}</dd>
          </div>
          <div class="pay__fact">
            <dt class="pay__label">{{ t('payment.fxDate') }}</dt>
            <dd class="pay__value pay__number">{{ fx.quoteDate }}</dd>
          </div>
          <p class="pay__meta">{{ t('payment.fxNote') }}</p>
        </dl>
        <p v-else class="pay__empty">{{ t('payment.fxNone') }}</p>
      </VtGlassPanel>

      <VtGlassPanel as="section" class="pay__panel" :aria-label="t('payment.pdf')">
        <h2 class="pay__heading">{{ t('payment.pdf') }}</h2>
        <VtStatusButton :status="pdf.status" :labels="pdfLabels" @click="openDocument" />
        <p v-if="pdf.number" class="pay__meta pay__number">{{ t('payment.pdfNumber', { number: pdf.number }) }}</p>
      </VtGlassPanel>
    </div>

    <VtGlassPanel as="section" class="pay__panel" :aria-label="t('payment.attempts')">
      <h2 class="pay__heading">{{ t('payment.attempts') }}</h2>
      <p v-if="!attempts.length" class="pay__empty">{{ t('payment.noAttempts') }}</p>
      <div v-else class="pay__scroll">
        <VtTable :columns="attemptColumns" :rows="attempts" :caption="t('payment.attempts')">
          <template #cell="{ row, column, value }">
            <template v-if="column.key === 'state'">{{ t(`paymentState.${row.state}`) }}</template>
            <template v-else-if="column.key === 'offSession'">
              {{ row.offSession ? t('payment.offSession') : t('payment.onSession') }}
            </template>
            <template v-else>{{ value ?? t('payment.none') }}</template>
          </template>
        </VtTable>
      </div>
    </VtGlassPanel>

    <VtGlassPanel as="section" class="pay__panel" :aria-label="t('payment.refunds')">
      <h2 class="pay__heading">{{ t('payment.refunds') }}</h2>
      <p v-if="!refunds.length" class="pay__empty">{{ t('payment.noRefunds') }}</p>
      <div v-else class="pay__scroll">
        <VtTable :columns="refundColumns" :rows="refunds" :caption="t('payment.refunds')">
          <template #cell="{ row, column, value }">
            <template v-if="column.key === 'state'">{{ t(`paymentState.${row.state}`) }}</template>
            <template v-else>{{ value ?? t('payment.none') }}</template>
          </template>
        </VtTable>
      </div>
    </VtGlassPanel>

    <VtGlassPanel as="section" class="pay__panel" :aria-label="t('payment.disputes')">
      <h2 class="pay__heading">{{ t('payment.disputes') }}</h2>
      <p v-if="!disputes.length" class="pay__empty">{{ t('payment.noDisputes') }}</p>
      <ul v-else class="pay__disputes">
        <li v-for="(dispute, index) in disputes" :key="index" class="pay__dispute">
          <span class="pay__dispute-state" :data-state="dispute.state">{{ t(`disputeState.${dispute.state}`) }}</span>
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
    </VtGlassPanel>
  </AdminLayout>
</template>

<style scoped>
.pay__done {
  margin: 0 0 var(--vt-space-3);
  color: var(--vt-status-success);
  font-size: var(--vt-type-body-m-size);
}

.pay__actions {
  display: flex;
  flex-wrap: wrap;
  gap: var(--vt-space-3);
  margin-block-end: var(--vt-space-4);
}

.pay__back {
  display: inline-block;
  margin-block-end: var(--vt-space-3);
  color: var(--vt-text-tertiary);
  font-size: var(--vt-type-body-m-size);
}

.pay__title {
  margin: 0 0 var(--vt-space-5);
  font-family: var(--vt-font-display);
  font-size: var(--vt-type-display-l-size);
  font-weight: var(--vt-weight-semibold);
}

.pay__panel {
  display: flex;
  flex-direction: column;
  gap: var(--vt-space-4);
  margin-block-end: var(--vt-space-4);
  padding: var(--vt-space-4);
}

.pay__heading {
  margin: 0;
  font-size: var(--vt-type-body-m-size);
  font-weight: var(--vt-weight-semibold);
}

.pay__facts {
  display: grid;
  grid-template-columns: repeat(3, minmax(0, 1fr));
  gap: var(--vt-space-3);
  margin: 0;
}

.pay__grid {
  display: grid;
  grid-template-columns: repeat(2, minmax(0, 1fr));
  gap: var(--vt-space-4);
  margin-block-end: var(--vt-space-4);
  align-items: start;
}

.pay__grid .pay__panel {
  margin-block-end: 0;
}

.pay__facts--stack {
  grid-template-columns: minmax(0, 1fr);
}

.pay__label {
  margin: 0;
  color: var(--vt-text-secondary);
  font-size: var(--vt-type-caption-size);
  letter-spacing: var(--vt-type-overline-tracking);
  text-transform: uppercase;
}

.pay__value {
  margin: var(--vt-space-1) 0 0;
  overflow-wrap: anywhere;
}

.pay__number {
  font-family: var(--vt-font-mono);
  font-variant-numeric: tabular-nums;
}

.pay__link {
  color: var(--vt-accent);
}

.pay__empty,
.pay__meta {
  color: var(--vt-text-tertiary);
  font-size: var(--vt-type-body-m-size);
}

.pay__attention {
  color: var(--vt-status-warning);
}

/* A breakpoint, not a size token: the width at which two panels stop fitting. */
@media (max-width: 48rem) {
  .pay__grid {
    grid-template-columns: minmax(0, 1fr);
  }
}

.pay__scroll {
  overflow-x: auto;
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
  gap: var(--vt-space-3);
  align-items: baseline;
}

.pay__dispute-state {
  font-size: var(--vt-type-caption-size);
  letter-spacing: var(--vt-type-overline-tracking);
  text-transform: uppercase;
}

.pay__dispute-state[data-state='lost'] { color: var(--vt-status-danger); }
.pay__dispute-state[data-state='won'] { color: var(--vt-status-success); }
.pay__dispute-state[data-state='needs_response'],
.pay__dispute-state[data-state='warning_needs_response'] { color: var(--vt-status-warning); }

@media (max-width: 48rem) {
  .pay__facts {
    grid-template-columns: minmax(0, 1fr);
  }
}
</style>
