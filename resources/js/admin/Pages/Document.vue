<script setup lang="ts">
import { Head, Link } from '@inertiajs/vue3'
import { VtGlassPanel, VtTable, type VtColumn } from '@venture-co-group/ui'
import { computed } from 'vue'
import { useI18n } from 'vue-i18n'
import AdminLayout from '../Layouts/AdminLayout.vue'
import MoneyRail, { type PaymentRailState } from '../Components/MoneyRail.vue'
import CreditDialog from '../Components/Money/CreditDialog.vue'
import type { MoneyLimits } from '../Components/Money/MoneyActionDialog.vue'

type Line = {
  lineNumber: number
  kind: string
  quantity: number
  unitAmount: string
  amount: string
  taxAmount: string
  periodStart: string
  periodEnd: string
}

type Fiscal = {
  kind: string
  state: string
  number: string | null
  issuedAt: string | null
  attempts: number
  lastErrorCode: string | null
}

// Formatted strings, all of them — the page shows money, it never makes it.
defineProps<{
  document: {
    id: string
    customerId: string
    customerName: string | null
    status: string
    periodStart: string
    periodEnd: string
    finalizedAt: string | null
    voidedAt: string | null
    writtenOffAt: string | null
    subtotal: string
    discount: string
    tax: string
    total: string
    credited: string
    // Per status, from the server (`DocumentBalance`). Null = not applicable.
    owed: string | null
    owedLabel: 'not_yet' | 'written_off' | null
    creditedAfterPayment: string | null
    writtenOff: string | null
    taxAwaitingReversal: string | null
  }
  lines: Line[]
  tax: { treatment: string; rate: string | null; reference: string | null } | null
  fiscal: Fiscal[]
  payments: {
    id: string
    state: PaymentRailState
    amount: string
    settledAt: string | null
    refunded: string
    refundsInFlight: string
    withheld: string
    attention: boolean
  }[]
  // UI v2 U9: null when the document cannot be credited, the role may not, or
  // the tenant has left — the backend decides, the page only mounts the dialog.
  credit: { creditable: string; creditableMinor: number; currency: string; reasonCodes: string[]; limits: MoneyLimits } | null
  creditDone: { credited: boolean; amount: string } | null
}>()

const { t } = useI18n()

// VtTable, not a hand-built <table>: the component exists in the design
// system, and a local one would be exactly the parallel copy the frontend
// rules forbid.
const columns = computed<VtColumn<Line>[]>(() => [
  { key: 'lineNumber', label: '#' },
  { key: 'kind', label: t('document.lines') },
  { key: 'quantity', label: t('document.quantity'), align: 'right', mono: true },
  { key: 'unitAmount', label: t('document.unitAmount'), align: 'right', mono: true },
  { key: 'amount', label: t('document.amount'), align: 'right', mono: true },
  { key: 'taxAmount', label: t('document.taxAmount'), align: 'right', mono: true },
])
</script>

<template>
  <AdminLayout>
    <Head :title="t('nav.documents')" />

    <Link href="/admin/documents" class="doc__back">{{ t('document.back') }}</Link>

    <h1 class="doc__title">
      {{ document.customerName ?? t('documents.unknownCustomer') }}
      <span class="doc__status" :data-status="document.status">{{ t(`documentStatus.${document.status}`) }}</span>
    </h1>

    <!-- UI v2 U9: the credit note, as its own component. -->
    <p v-if="creditDone" class="doc__done" role="status">{{ t('creditDialog.done', { amount: creditDone.amount }) }}</p>
    <div v-if="credit" class="doc__actions">
      <CreditDialog :document-id="document.id" :credit="credit" />
    </div>

    <div class="doc__grid">
      <VtGlassPanel as="section" class="doc__panel" :aria-label="t('document.amounts')">
        <h2 class="doc__heading">{{ t('document.amounts') }}</h2>
        <dl class="doc__facts">
          <div v-for="field in ['subtotal', 'discount', 'tax', 'total', 'credited'] as const" :key="field" class="doc__fact">
            <dt class="doc__label">{{ t(`document.${field}`) }}</dt>
            <dd class="doc__value doc__number">{{ document[field] }}</dd>
          </div>
          <div class="doc__fact">
            <dt class="doc__label">{{ t('document.owed') }}</dt>
            <dd class="doc__value doc__number">
              {{ document.owed ?? t(`documents.owedLabel.${document.owedLabel}`) }}
            </dd>
          </div>
          <div v-if="document.creditedAfterPayment" class="doc__fact">
            <dt class="doc__label">{{ t('document.creditedAfterPayment') }}</dt>
            <!-- A fact, in the normal colour: whether it went back out, the
                 payments screen shows. A warning here would ask for a payment
                 that may already have been made. -->
            <dd class="doc__value doc__number">{{ document.creditedAfterPayment }}</dd>
            <dd class="doc__meta">{{ t('document.refundsOnPayments') }}</dd>
          </div>
          <div v-if="document.writtenOff" class="doc__fact">
            <dt class="doc__label">{{ t('document.writtenOffAmount') }}</dt>
            <dd class="doc__value doc__number">{{ document.writtenOff }}</dd>
          </div>
          <div v-if="document.taxAwaitingReversal" class="doc__fact">
            <dt class="doc__label">{{ t('document.taxAwaitingReversal') }}</dt>
            <dd class="doc__value doc__number doc__attention">{{ document.taxAwaitingReversal }}</dd>
          </div>
        </dl>
      </VtGlassPanel>

      <VtGlassPanel as="section" class="doc__panel" :aria-label="t('document.period')">
        <h2 class="doc__heading">{{ t('document.period') }}</h2>
        <dl class="doc__facts">
          <div class="doc__fact">
            <dt class="doc__label">{{ t('document.period') }}</dt>
            <dd class="doc__value">{{ t('documents.period', { from: document.periodStart, to: document.periodEnd }) }}</dd>
          </div>
          <div class="doc__fact">
            <dt class="doc__label">{{ t('document.finalized') }}</dt>
            <dd class="doc__value">{{ document.finalizedAt ?? t('document.none') }}</dd>
          </div>
          <div v-if="document.voidedAt" class="doc__fact">
            <dt class="doc__label">{{ t('document.voided') }}</dt>
            <dd class="doc__value">{{ document.voidedAt }}</dd>
          </div>
          <div v-if="document.writtenOffAt" class="doc__fact">
            <dt class="doc__label">{{ t('document.writtenOff') }}</dt>
            <dd class="doc__value">{{ document.writtenOffAt }}</dd>
          </div>
          <div class="doc__fact">
            <dt class="doc__label">{{ t('document.customer') }}</dt>
            <dd class="doc__value">
              <Link :href="`/admin/customers/${document.customerId}`" class="doc__link">
                {{ document.customerName ?? t('documents.unknownCustomer') }}
              </Link>
            </dd>
          </div>
        </dl>
      </VtGlassPanel>

      <VtGlassPanel as="section" class="doc__panel" :aria-label="t('document.taxBreakdown')">
        <h2 class="doc__heading">{{ t('document.taxBreakdown') }}</h2>
        <!-- "Not decided" said in words: a draft without a determination has
             no tax YET, which is not the same as a zero-rated supply. -->
        <p v-if="!tax" class="doc__missing">{{ t('document.noDetermination') }}</p>
        <dl v-else class="doc__facts">
          <div class="doc__fact">
            <dt class="doc__label">{{ t('document.treatment') }}</dt>
            <dd class="doc__value">{{ t(`taxTreatment.${tax.treatment}`) }}</dd>
          </div>
          <div v-if="tax.rate" class="doc__fact">
            <dt class="doc__label">{{ t('document.rate') }}</dt>
            <dd class="doc__value doc__number">{{ tax.rate }}</dd>
          </div>
          <!-- Under manual review there is no rate: the row's 0 would be a
               claim that the supply is taxed at nothing. -->
          <p v-if="!tax.rate" class="doc__missing">{{ t('document.awaitingReview') }}</p>
          <div v-if="tax.reference" class="doc__fact">
            <dt class="doc__label">{{ t('document.reference') }}</dt>
            <dd class="doc__value">{{ tax.reference }}</dd>
          </div>
        </dl>
      </VtGlassPanel>
    </div>

    <VtGlassPanel as="section" class="doc__panel doc__wide" :aria-label="t('document.lines')">
      <h2 class="doc__heading">{{ t('document.lines') }}</h2>
      <div class="doc__scroll">
        <VtTable :columns="columns" :rows="lines" :caption="t('document.lines')">
          <template #cell="{ row, column, value }">
            <template v-if="column.key === 'kind'">
              {{ t(`lineKind.${row.kind}`) }}
              <span class="doc__meta">{{ t('documents.period', { from: row.periodStart, to: row.periodEnd }) }}</span>
            </template>
            <template v-else>{{ value }}</template>
          </template>
        </VtTable>
      </div>
    </VtGlassPanel>

    <!-- What was collected, and what actually went back: the answer to the
         "credited after payment" figure's question. -->
    <VtGlassPanel as="section" class="doc__panel doc__wide" :aria-label="t('documentPayments.title')">
      <h2 class="doc__heading">{{ t('documentPayments.title') }}</h2>
      <p v-if="!payments.length" class="doc__meta">{{ t('documentPayments.none') }}</p>
      <ul v-else class="doc__fiscal">
        <li v-for="p in payments" :key="p.id" class="doc__record">
          <Link :href="`/admin/payments/${p.id}`" class="doc__link doc__number">{{ p.amount }}</Link>
          <MoneyRail :state="p.state" lifecycle="payment" />
          <span class="doc__meta">{{ t('documentPayments.refunded', { amount: p.refunded }) }}</span>
          <span v-if="p.attention" class="doc__meta doc__attention">
            {{ t('documentPayments.inMotion', { inFlight: p.refundsInFlight, withheld: p.withheld }) }}
          </span>
        </li>
      </ul>
    </VtGlassPanel>

    <VtGlassPanel as="section" class="doc__panel doc__wide" :aria-label="t('document.fiscal')">
      <h2 class="doc__heading">{{ t('document.fiscal') }}</h2>
      <p v-if="!fiscal.length" class="doc__missing">{{ t('document.noFiscal') }}</p>
      <ul v-else class="doc__fiscal">
        <li v-for="(record, index) in fiscal" :key="index" class="doc__record">
          <span class="doc__record-kind">{{ t(`fiscalKind.${record.kind}`) }}</span>
          <span :data-state="record.state" class="doc__record-state">{{ t(`fiscalState.${record.state}`) }}</span>
          <span class="doc__number">{{ record.number ?? t('document.none') }}</span>
          <span class="doc__meta">{{ t('document.issued') }}: {{ record.issuedAt ?? t('document.none') }}</span>
          <span class="doc__meta">{{ t('document.attempts') }}: {{ record.attempts }}</span>
          <span v-if="record.lastErrorCode" class="doc__meta doc__number">{{ t('document.lastError') }}: {{ record.lastErrorCode }}</span>
        </li>
      </ul>
    </VtGlassPanel>
  </AdminLayout>
</template>

<style scoped>
.doc__done {
  margin: 0 0 var(--vt-space-3);
  color: var(--vt-status-success);
  font-size: var(--vt-type-body-m-size);
}

.doc__actions {
  margin-block-end: var(--vt-space-4);
}

.doc__back {
  display: inline-block;
  margin-block-end: var(--vt-space-3);
  color: var(--vt-text-tertiary);
  font-size: var(--vt-type-body-m-size);
}

.doc__title {
  display: flex;
  flex-wrap: wrap;
  gap: var(--vt-space-3);
  align-items: baseline;
  margin: 0 0 var(--vt-space-5);
  font-family: var(--vt-font-display);
  font-size: var(--vt-type-display-l-size);
  font-weight: var(--vt-weight-semibold);
}

.doc__status,
.doc__record-state {
  font-family: var(--vt-font-body);
  font-size: var(--vt-type-caption-size);
  letter-spacing: var(--vt-type-overline-tracking);
  text-transform: uppercase;
}

.doc__status[data-status='open'] { color: var(--vt-accent); }
.doc__status[data-status='paid'] { color: var(--vt-status-success); }
.doc__status[data-status='uncollectible'] { color: var(--vt-status-danger); }
.doc__status[data-status='void'],
.doc__status[data-status='credited'],
.doc__status[data-status='draft'] { color: var(--vt-text-secondary); }

.doc__record-state[data-state='issued'] { color: var(--vt-status-success); }
.doc__record-state[data-state='pending'] { color: var(--vt-status-warning); }
.doc__record-state[data-state='failed'],
.doc__record-state[data-state='abandoned'] { color: var(--vt-status-danger); }

.doc__grid {
  display: grid;
  grid-template-columns: repeat(3, minmax(0, 1fr));
  gap: var(--vt-space-4);
  margin-block-end: var(--vt-space-4);
}

.doc__panel {
  padding: var(--vt-space-4);
}

.doc__wide {
  margin-block-end: var(--vt-space-4);
}

.doc__heading {
  margin: 0 0 var(--vt-space-4);
  font-size: var(--vt-type-body-m-size);
  font-weight: var(--vt-weight-semibold);
}

.doc__facts {
  display: flex;
  flex-direction: column;
  gap: var(--vt-space-3);
  margin: 0;
}

.doc__label {
  margin: 0;
  color: var(--vt-text-secondary);
  font-size: var(--vt-type-caption-size);
  letter-spacing: var(--vt-type-overline-tracking);
  text-transform: uppercase;
}

.doc__value {
  margin: var(--vt-space-1) 0 0;
  overflow-wrap: anywhere;
}

.doc__number {
  font-family: var(--vt-font-mono);
  font-variant-numeric: tabular-nums;
}

.doc__attention {
  color: var(--vt-status-warning);
}

.doc__missing {
  margin: 0;
  color: var(--vt-status-warning);
}

.doc__meta {
  display: block;
  color: var(--vt-text-tertiary);
  font-size: var(--vt-type-body-m-size);
}

.doc__link {
  color: var(--vt-accent);
}

.doc__scroll {
  overflow-x: auto;
}

.doc__fiscal {
  display: flex;
  flex-direction: column;
  gap: var(--vt-space-3);
  margin: 0;
  padding: 0;
  list-style: none;
}

.doc__record {
  display: flex;
  flex-wrap: wrap;
  gap: var(--vt-space-3);
  align-items: baseline;
}

.doc__record-kind {
  font-weight: var(--vt-weight-semibold);
}

@media (max-width: 64rem) {
  .doc__grid {
    grid-template-columns: minmax(0, 1fr);
  }
}
</style>
