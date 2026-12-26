<script setup lang="ts">
import { Head, Link } from '@inertiajs/vue3'
import { VtBadge, VtBanner, VtCard, VtDataTable, VtKeyValue, VtPageHeader, type VtBadgeTone, type VtDataColumn } from '@venture-co-group/ui'
import { computed, onMounted, watch } from 'vue'
import { useI18n } from 'vue-i18n'
import AdminLayout from '../Layouts/AdminLayout.vue'
import MoneyRail, { type PaymentRailState } from '../Components/MoneyRail.vue'
import CreditDialog from '../Components/Money/CreditDialog.vue'
import PublicLinkRevoke from '../Components/PublicLinkRevoke.vue'
import { usePublicLinkToast } from '../Composables/usePublicLinkToast'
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
const props = defineProps<{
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
  // M7.7: whether a public link still answers (not revoked, inside its 90 days); the server
  // decides, the page only shows the button. `linkRevoked`: how many the last revoke withdrew.
  publicLink: { live: boolean }
  linkRevoked: number | null
}>()

const { t } = useI18n()

// The revoke's success comes back as the redirect's flash, on a page whose button is gone
// (that was the last live link): announced here, not by the button.
const { announceFlash } = usePublicLinkToast()
onMounted(() => announceFlash(props.linkRevoked))
watch(() => props.linkRevoked, (revoked) => announceFlash(revoked))

// The status and the fiscal state as a word and a tone: colour never carries them alone.
const STATUS_TONE: Record<string, VtBadgeTone> = { draft: 'neutral', open: 'warning', paid: 'success', void: 'neutral', uncollectible: 'danger', credited: 'neutral' }
const FISCAL_TONE: Record<string, VtBadgeTone> = { issued: 'success', pending: 'warning', failed: 'danger', abandoned: 'danger' }

// The shared DataTable: the design system's table, not a hand-built <table>.
type LineRow = Line & { kindLabel: string }
const lineRows = computed<LineRow[]>(() => props.lines.map((line) => ({ ...line, kindLabel: t(`lineKind.${line.kind}`) })))
const columns = computed<VtDataColumn<LineRow>[]>(() => [
  { key: 'lineNumber', label: '#' },
  { key: 'kindLabel', label: t('document.lines') },
  { key: 'quantity', label: t('document.quantity'), align: 'right', mono: true },
  { key: 'unitAmount', label: t('document.unitAmount'), align: 'right', mono: true },
  { key: 'amount', label: t('document.amount'), align: 'right', mono: true },
  { key: 'taxAmount', label: t('document.taxAmount'), align: 'right', mono: true },
])

type FiscalRow = Fiscal & { key: string; issued: string; lastError: string }
const fiscalRows = computed<FiscalRow[]>(() =>
  props.fiscal.map((record, index) => ({ ...record, key: String(index), issued: record.issuedAt ?? t('document.none'), lastError: record.lastErrorCode ?? t('document.none') })),
)
const fiscalColumns = computed<VtDataColumn<FiscalRow>[]>(() => [
  { key: 'kind', label: t('document.fiscal') },
  { key: 'state', label: t('documents.status') },
  { key: 'number', label: t('document.number'), mono: true },
  { key: 'issued', label: t('document.issued') },
  { key: 'attempts', label: t('document.attempts'), align: 'right', mono: true },
  { key: 'lastError', label: t('document.lastError'), mono: true },
])
</script>

<template>
  <AdminLayout>
    <Head :title="t('nav.documents')" />

    <Link href="/admin/documents" class="doc__back">← {{ t('document.back') }}</Link>

    <VtPageHeader :title="document.customerName ?? t('documents.unknownCustomer')">
      <template #description>
        <span class="doc__meta-line">
          <VtBadge :tone="STATUS_TONE[document.status] ?? 'neutral'" class="doc__status" :data-status="document.status">{{ t(`documentStatus.${document.status}`) }}</VtBadge>
          {{ t('documents.period', { from: document.periodStart, to: document.periodEnd }) }}
        </span>
      </template>
      <!-- UI v2 U9: the credit note, as its own component. -->
      <template v-if="credit || publicLink.live" #actions>
        <CreditDialog v-if="credit" :document-id="document.id" :credit="credit" />
        <PublicLinkRevoke v-if="publicLink.live" :document-id="document.id" />
      </template>
    </VtPageHeader>

    <VtBanner v-if="creditDone" tone="success" role="status" class="doc__done">{{ t('creditDialog.done', { amount: creditDone.amount }) }}</VtBanner>

    <div class="doc__grid">
      <VtCard :title="t('document.amounts')" :heading-level="2" as="section" :aria-label="t('document.amounts')">
        <VtKeyValue v-for="field in ['subtotal', 'discount', 'tax', 'total', 'credited'] as const" :key="field" :label="t(`document.${field}`)">
          <span class="doc__number">{{ document[field] }}</span>
        </VtKeyValue>
        <VtKeyValue :label="t('document.owed')">
          <span class="doc__number">{{ document.owed ?? t(`documents.owedLabel.${document.owedLabel}`) }}</span>
        </VtKeyValue>
        <template v-if="document.creditedAfterPayment">
          <!-- A fact, in the normal colour: whether it went back out, the
               payments screen shows. A warning here would ask for a payment
               that may already have been made. -->
          <VtKeyValue :label="t('document.creditedAfterPayment')"><span class="doc__number">{{ document.creditedAfterPayment }}</span></VtKeyValue>
          <p class="doc__hint">{{ t('document.refundsOnPayments') }}</p>
        </template>
        <VtKeyValue v-if="document.writtenOff" :label="t('document.writtenOffAmount')"><span class="doc__number">{{ document.writtenOff }}</span></VtKeyValue>
        <VtKeyValue v-if="document.taxAwaitingReversal" :label="t('document.taxAwaitingReversal')">
          <span class="doc__number doc__attention">{{ document.taxAwaitingReversal }}</span>
        </VtKeyValue>
      </VtCard>

      <VtCard :title="t('document.period')" :heading-level="2" :aria-label="t('document.period')">
        <VtKeyValue :label="t('document.period')">{{ t('documents.period', { from: document.periodStart, to: document.periodEnd }) }}</VtKeyValue>
        <VtKeyValue :label="t('document.finalized')">{{ document.finalizedAt ?? t('document.none') }}</VtKeyValue>
        <VtKeyValue v-if="document.voidedAt" :label="t('document.voided')">{{ document.voidedAt }}</VtKeyValue>
        <VtKeyValue v-if="document.writtenOffAt" :label="t('document.writtenOff')">{{ document.writtenOffAt }}</VtKeyValue>
        <VtKeyValue :label="t('document.customer')">
          <Link :href="`/admin/customers/${document.customerId}`" class="doc__link">{{ document.customerName ?? t('documents.unknownCustomer') }}</Link>
        </VtKeyValue>
      </VtCard>

      <VtCard :title="t('document.taxBreakdown')" :heading-level="2" :aria-label="t('document.taxBreakdown')">
        <!-- "Not decided" said in words: a draft without a determination has
             no tax YET, which is not the same as a zero-rated supply. -->
        <VtBanner v-if="!tax" tone="warning" role="status">{{ t('document.noDetermination') }}</VtBanner>
        <template v-else>
          <VtKeyValue :label="t('document.treatment')">{{ t(`taxTreatment.${tax.treatment}`) }}</VtKeyValue>
          <VtKeyValue v-if="tax.rate" :label="t('document.rate')"><span class="doc__number">{{ tax.rate }}</span></VtKeyValue>
          <!-- Under manual review there is no rate: the row's 0 would be a
               claim that the supply is taxed at nothing. -->
          <VtBanner v-if="!tax.rate" tone="warning" role="status">{{ t('document.awaitingReview') }}</VtBanner>
          <VtKeyValue v-if="tax.reference" :label="t('document.reference')">{{ tax.reference }}</VtKeyValue>
        </template>
      </VtCard>
    </div>

    <VtCard :title="t('document.lines')" :heading-level="2" flush>
      <VtDataTable :columns="columns" :rows="lineRows" row-key="lineNumber" role="region" :aria-label="t('document.lines')">
        <template #cell="{ row, column, value }">
          <template v-if="column.key === 'kindLabel'">
            {{ row.kindLabel }}
            <span class="doc__hint">{{ t('documents.period', { from: row.periodStart, to: row.periodEnd }) }}</span>
          </template>
          <template v-else>{{ value }}</template>
        </template>
      </VtDataTable>
    </VtCard>

    <!-- What was collected, and what actually went back: the answer to the
         "credited after payment" figure's question. -->
    <VtCard :title="t('documentPayments.title')" :heading-level="2" :aria-label="t('documentPayments.title')">
      <p v-if="!payments.length" class="doc__hint">{{ t('documentPayments.none') }}</p>
      <ul v-else class="doc__records">
        <li v-for="p in payments" :key="p.id" class="doc__record">
          <Link :href="`/admin/payments/${p.id}`" class="doc__link doc__number">{{ p.amount }}</Link>
          <MoneyRail :state="p.state" lifecycle="payment" />
          <span class="doc__hint">{{ t('documentPayments.refunded', { amount: p.refunded }) }}</span>
          <span v-if="p.attention" class="doc__hint doc__attention">
            {{ t('documentPayments.inMotion', { inFlight: p.refundsInFlight, withheld: p.withheld }) }}
          </span>
        </li>
      </ul>
    </VtCard>

    <VtCard :title="t('document.fiscal')" :heading-level="2" :flush="fiscal.length > 0">
      <VtBanner v-if="!fiscal.length" tone="warning" role="status">{{ t('document.noFiscal') }}</VtBanner>
      <VtDataTable v-else :columns="fiscalColumns" :rows="fiscalRows" row-key="key" role="region" :aria-label="t('document.fiscal')">
        <template #cell="{ row, column, value }">
          <span v-if="column.key === 'kind'" class="doc__strong">{{ t(`fiscalKind.${row.kind}`) }}</span>
          <VtBadge v-else-if="column.key === 'state'" :tone="FISCAL_TONE[row.state] ?? 'neutral'" :data-state="row.state">{{ t(`fiscalState.${row.state}`) }}</VtBadge>
          <template v-else-if="column.key === 'number'">{{ row.number ?? t('document.none') }}</template>
          <template v-else>{{ value }}</template>
        </template>
      </VtDataTable>
    </VtCard>
  </AdminLayout>
</template>

<style scoped>
.doc__back {
  align-self: flex-start;
  color: var(--vt-text-secondary);
  font: var(--vt-type-body-s);
  text-decoration: none;
}

.doc__back:hover {
  color: var(--vt-text-primary);
}

.doc__meta-line {
  display: inline-flex;
  flex-wrap: wrap;
  align-items: center;
  gap: var(--vt-space-2);
}

.doc__grid {
  display: grid;
  grid-template-columns: repeat(3, minmax(0, 1fr));
  align-items: start;
  gap: var(--vt-space-4);
}

.doc__number {
  font: var(--vt-type-mono-s);
  font-variant-numeric: tabular-nums;
}

.doc__attention {
  color: var(--vt-status-warning);
}

.doc__hint {
  display: block;
  margin: 0;
  color: var(--vt-text-tertiary);
  font: var(--vt-type-caption);
}

.doc__link {
  color: var(--vt-accent);
}

.doc__strong {
  font: var(--vt-type-body-s-medium);
}

.doc__records {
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
  align-items: center;
  gap: var(--vt-space-3);
}

@media (max-width: 64rem) {
  .doc__grid {
    grid-template-columns: minmax(0, 1fr);
  }
}
</style>
