<script setup lang="ts">
import { Head, Link, router } from '@inertiajs/vue3'
import { VtBadge, VtBanner, VtButton, VtCard, VtDataTable, VtEmptyState, VtPageHeader, VtModal, type VtDataColumn } from '@venture-co-group/ui'
import { computed, onBeforeUnmount, reactive, ref } from 'vue'
import { useI18n } from 'vue-i18n'
import { adminRequest, SignedOut } from '../Composables/adminRequest'
import AdminLayout from '../Layouts/AdminLayout.vue'

type TrialRow = { account: string; name: string; type: string; debit: string; credit: string }
type VatBucketRow = { treatment: string; country: string | null; rate: string | null; net: string; vat: string; documents: number }
type FiscalRow = { number: string; kind: string; issuedAt: string; document: string | null; total: string | null; tax: string | null; fiscal: boolean }
type RunRow = { provider: string; from: string; until: string; currency: string; state: string; provider_total: string; recorded_total: string; ledger_total: string | null; openItems: number }
type ExportRow = { id: string; period: string; format: string; status: string; createdAt: string }
type PeriodChoice = { label: string; closed: boolean; ended: boolean }
type StatementLineRow = { account: string; name: string; opening: string; debits: string; credits: string; closing: string }
type StatementView = { currency: string; lines: StatementLineRow[]; opening: string; debits: string; credits: string; closing: string; balances: boolean }
type StatementExportRow = { id: string; period: string; currency: string; format: string; status: string; createdAt: string }

// Every figure arrives formatted by the server; the page adds nothing up.
const props = defineProps<{
  tenant: string | null
  period?: string
  periods?: PeriodChoice[]
  provisional?: boolean
  watermark?: string | null
  livemode?: boolean
  periodStatus?: { closed: boolean; ended: boolean; covered: boolean; coveredUntil: string | null; openItems: number; closable: boolean }
  trialBalance?: { rows: TrialRow[]; totalDebit: string; totalCredit: string; balances: boolean; withheld: number }
  vat?: { buckets: VatBucketRow[]; totalNet: string; totalVat: string; ledgerNet: string; ledgerVat: string; agrees: boolean; undeterminable: string[] }
  nonBase?: { account: string; name: string; amount: string; kind: string }[]
  fiscal?: FiscalRow[]
  psp?: { fees: string; chargebacks: string; runs: RunRow[] }
  payout?: { status: string }
  exports?: ExportRow[]
  formats?: string[]
  statements?: StatementView[]
  statementWithheld?: boolean
  statementExports?: StatementExportRow[]
  statementFormats?: string[]
}>()

const { t } = useI18n()

const trialColumns = computed<VtDataColumn<TrialRow>[]>(() => [
  { key: 'account', label: t('reports.account'), mono: true },
  { key: 'name', label: t('reports.name') },
  { key: 'debit', label: t('reports.debit'), align: 'right', mono: true },
  { key: 'credit', label: t('reports.credit'), align: 'right', mono: true },
])
const vatColumns = computed<VtDataColumn<VatBucketRow & { key: string }>[]>(() => [
  { key: 'treatment', label: t('reports.treatment') },
  { key: 'country', label: t('reports.country') },
  { key: 'rate', label: t('reports.rate'), align: 'right', mono: true },
  { key: 'net', label: t('reports.net'), align: 'right', mono: true },
  { key: 'vat', label: t('reports.vat'), align: 'right', mono: true },
  { key: 'documents', label: t('reports.documents'), align: 'right', mono: true },
])
const nonBaseColumns = computed<VtDataColumn<{ account: string; name: string; amount: string; kind: string }>[]>(() => [
  { key: 'account', label: t('reports.account'), mono: true },
  { key: 'name', label: t('reports.name') },
  { key: 'amount', label: t('reports.amount'), align: 'right', mono: true },
  { key: 'kind', label: t('reports.why') },
])
const fiscalColumns = computed<VtDataColumn<FiscalRow>[]>(() => [
  { key: 'number', label: t('reports.number'), mono: true },
  { key: 'kind', label: t('reports.kind') },
  { key: 'issuedAt', label: t('reports.issuedAt'), mono: true },
  { key: 'total', label: t('reports.total'), align: 'right', mono: true },
  { key: 'tax', label: t('reports.tax'), align: 'right', mono: true },
])
const runColumns = computed<VtDataColumn<RunRow & { key: string }>[]>(() => [
  { key: 'provider', label: t('reports.provider') },
  { key: 'from', label: t('reports.from'), mono: true },
  { key: 'until', label: t('reports.until'), mono: true },
  { key: 'provider_total', label: t('reports.providerTotal'), align: 'right', mono: true },
  { key: 'recorded_total', label: t('reports.recordedTotal'), align: 'right', mono: true },
  { key: 'ledger_total', label: t('reports.ledgerTotal'), align: 'right', mono: true },
  { key: 'openItems', label: t('reports.openItems'), align: 'right', mono: true },
])

const statementColumns = computed<VtDataColumn<StatementLineRow>[]>(() => [
  { key: 'account', label: t('reports.account'), mono: true },
  { key: 'name', label: t('reports.name') },
  { key: 'opening', label: t('reports.statements.opening'), align: 'right', mono: true },
  { key: 'debits', label: t('reports.statements.debits'), align: 'right', mono: true },
  { key: 'credits', label: t('reports.statements.credits'), align: 'right', mono: true },
  { key: 'closing', label: t('reports.statements.closing'), align: 'right', mono: true },
])

const statementExportColumns = computed<VtDataColumn<StatementExportRow>[]>(() => [
  { key: 'currency', label: t('reports.statements.currency'), mono: true },
  { key: 'period', label: t('reports.period'), mono: true },
  { key: 'format', label: t('reports.statements.format'), mono: true },
  { key: 'status', label: t('reports.statements.status') },
])

// The status is a closed set from the backend; the screen shows its translation, never the raw value.
const statementExportRows = computed(() =>
  (props.statementExports ?? []).map((r) => ({ ...r, status: t(`reports.statements.states.${r.status}`) })),
)

const vatRows = computed(() => (props.vat?.buckets ?? []).map((b, i) => ({ ...b, key: String(i) })))
const runRows = computed(() => (props.psp?.runs ?? []).map((r, i) => ({ ...r, key: String(i) })))

// --- Files -----------------------------------------------------------------
type Poll = { status: 'queued' | 'ready' | 'failed' | 'expired'; download: string | null }
type FileState = { working: string | null; failed: boolean; download: string | null; timer?: ReturnType<typeof setTimeout> }

// The accounting report's files and the currency statements' files each keep their own state.
const files = reactive<FileState>({ working: null, failed: false, download: null })
const statementFiles = reactive<FileState>({ working: null, failed: false, download: null })

// Each poller has its own timer: starting a statement poll must not cancel the report poll.
onBeforeUnmount(() => {
  for (const state of [files, statementFiles]) {
    if (state.timer !== undefined) clearTimeout(state.timer)
  }
})

function giveUp(state: FileState): void {
  state.failed = true
  state.working = null
}

async function poll(url: string, state: FileState): Promise<void> {
  try {
    const answer = await adminRequest<Poll>('GET', url)

    if (answer === null || answer.status === 'failed' || answer.status === 'expired') {
      giveUp(state)
    } else if (answer.status === 'ready' && answer.download !== null) {
      state.download = answer.download
      state.working = null
    } else {
      state.timer = setTimeout(() => void poll(url, state), 2000)
    }
  } catch (e) {
    if (e instanceof SignedOut) window.location.reload()
    else giveUp(state)
  }
}

async function requestFrom(url: string, body: Record<string, string | undefined>, key: string, state: FileState): Promise<void> {
  state.working = key
  state.failed = false
  state.download = null

  try {
    const answer = await adminRequest<{ status: string; poll: string }>('POST', url, { body, write: true })

    if (answer === null) giveUp(state)
    else void poll(answer.poll, state)
  } catch (e) {
    if (e instanceof SignedOut) window.location.reload()
    else giveUp(state)
  }
}

const requestFile = (format: string): Promise<void> => requestFrom('/admin/reports/exports', { period: props.period, format }, format, files)
const requestStatement = (currency: string, format: string): Promise<void> =>
  requestFrom('/admin/reports/statements', { period: props.period, currency, format }, `${currency}:${format}`, statementFiles)

// --- Close -----------------------------------------------------------------
const confirming = ref(false)
const closing = ref(false)
const closeFailed = ref(false)

async function closePeriod(): Promise<void> {
  closing.value = true
  closeFailed.value = false

  try {
    const answer = await adminRequest<{ closed: boolean }>('POST', `/admin/reports/periods/${props.period}/close`, { write: true })

    if (answer?.closed === true) {
      confirming.value = false
      router.reload()
    } else {
      closeFailed.value = true
    }
  } catch (e) {
    if (e instanceof SignedOut) window.location.reload()
    else closeFailed.value = true
  } finally {
    closing.value = false
  }
}
</script>

<template>
  <AdminLayout>
    <Head :title="t('nav.reports')" />

    <VtPageHeader :title="t('nav.reports')" :description="t('reports.lede')" />

    <VtEmptyState v-if="!tenant" :heading-level="2" :title="t('dashboard.pickTenant')" icon="building" />

    <template v-else>
      <!-- The same words the files carry: a provisional figure gets quoted as
           the book of record unless the page says what it is. -->
      <VtBanner v-if="provisional" tone="warning" role="status" class="rep__gap">{{ watermark }} — {{ t('notice.provisional') }}</VtBanner>
      <VtBanner v-if="livemode === false" tone="info" role="status" class="rep__gap">{{ t('reports.testWorld') }}</VtBanner>

      <nav class="rep__periods" :aria-label="t('reports.period')">
        <VtButton
          v-for="p in periods"
          :key="p.label"
          :as="Link"
          :href="`/admin/reports?period=${p.label}`"
          :variant="p.label === period ? 'primary' : 'secondary'"
          size="sm"
        >
          {{ p.label }}
        </VtButton>
      </nav>

      <VtCard :title="t('reports.close')" :heading-level="2" :aria-label="t('reports.close')">
        <p class="rep__meta">
          <VtBadge v-if="periodStatus?.closed" tone="neutral">{{ t('reports.closed') }}</VtBadge>
          <VtBadge v-else-if="!periodStatus?.ended" tone="info">{{ t('reports.notEnded') }}</VtBadge>
          <VtBadge v-else-if="periodStatus?.closable" tone="success">{{ t('reports.closable') }}</VtBadge>
          <VtBadge v-else tone="warning">{{ t('reports.notReconciled', { open: periodStatus?.openItems ?? 0 }) }}</VtBadge>
        </p>
        <VtButton v-if="periodStatus?.closable" variant="primary" @click="confirming = true">{{ t('reports.closeAction') }}</VtButton>
      </VtCard>

      <VtCard :title="t('reports.files')" :heading-level="2" :aria-label="t('reports.files')">
        <div class="rep__row">
          <VtButton v-for="f in formats" :key="f" variant="secondary" icon="download" :loading="files.working === f" :disabled="files.working !== null" @click="requestFile(f)">
            {{ f.toUpperCase() }}
          </VtButton>
          <VtButton v-if="files.download" as="a" variant="primary" icon="download" :href="files.download" download>{{ t('reports.download') }}</VtButton>
        </div>
        <VtBanner v-if="files.failed" tone="danger" role="alert">{{ t('reports.exportFailed') }}</VtBanner>
      </VtCard>

      <!-- M7.11: one statement per currency, in the currency it was booked in. The
           server formats every figure; nothing is added up here. -->
      <VtCard :title="t('reports.statements.title')" :heading-level="2" :aria-label="t('reports.statements.title')">
        <p class="rep__meta">{{ t('reports.statements.note') }}</p>
        <VtBanner v-if="statementWithheld" tone="warning" role="status" class="rep__gap">{{ t('reports.statements.withheld') }}</VtBanner>
        <p v-if="!statements?.length" class="rep__meta">{{ t('reports.statements.none') }}</p>
        <VtCard v-for="s in statements" :key="s.currency" :title="s.currency" :heading-level="3" :flush="true" :aria-label="`${t('reports.statements.title')} ${s.currency}`">
          <VtDataTable :columns="statementColumns" :rows="s.lines" row-key="account" role="region" :aria-label="`${t('reports.statements.title')} ${s.currency}`" />
          <p class="rep__meta rep__pad">
            {{ t('reports.statements.totals', { opening: s.opening, debits: s.debits, credits: s.credits, closing: s.closing }) }}
            <VtBadge :tone="s.balances ? 'success' : 'danger'">{{ s.balances ? t('reports.balances') : t('reports.unbalanced') }}</VtBadge>
          </p>
          <div class="rep__row rep__pad">
            <VtButton
              v-for="f in statementFormats"
              :key="f"
              variant="secondary"
              icon="download"
              :loading="statementFiles.working === `${s.currency}:${f}`"
              :disabled="statementFiles.working !== null"
              @click="requestStatement(s.currency, f)"
            >
              {{ f.toUpperCase() }}
            </VtButton>
          </div>
        </VtCard>
        <div class="rep__row">
          <VtButton v-if="statementFiles.download" as="a" variant="primary" icon="download" :href="statementFiles.download" download>{{ t('reports.download') }}</VtButton>
        </div>
        <VtBanner v-if="statementFiles.failed" tone="danger" role="alert">{{ t('reports.exportFailed') }}</VtBanner>
        <template v-if="statementExports?.length">
          <p class="rep__meta">{{ t('reports.statements.recent') }}</p>
          <VtDataTable :columns="statementExportColumns" :rows="statementExportRows" row-key="id" role="region" :aria-label="t('reports.statements.recent')" />
        </template>
      </VtCard>

      <VtCard :title="t('reports.trialBalance')" :heading-level="2" :flush="(trialBalance?.rows.length ?? 0) > 0" :aria-label="t('reports.trialBalance')">
        <p v-if="!trialBalance?.rows.length" class="rep__meta">{{ t('reports.none') }}</p>
        <template v-else>
          <VtDataTable :columns="trialColumns" :rows="trialBalance.rows" row-key="account" role="region" :aria-label="t('reports.trialBalance')" />
          <p class="rep__meta rep__pad">
            {{ t('reports.totals', { debit: trialBalance.totalDebit, credit: trialBalance.totalCredit }) }}
            <VtBadge :tone="trialBalance.balances ? 'success' : 'danger'">{{ trialBalance.balances ? t('reports.balances') : t('reports.unbalanced') }}</VtBadge>
          </p>
        </template>
      </VtCard>

      <VtCard :title="t('reports.vatAnalytics')" :heading-level="2" :flush="vatRows.length > 0" :aria-label="t('reports.vatAnalytics')">
        <p v-if="!vatRows.length" class="rep__meta">{{ t('reports.none') }}</p>
        <template v-else>
          <VtDataTable :columns="vatColumns" :rows="vatRows" row-key="key" role="region" :aria-label="t('reports.vatAnalytics')">
            <template #cell="{ row, column, value }">
              <template v-if="column.key === 'treatment'">{{ t(`reports.treatments.${row.treatment}`) }}</template>
              <template v-else>{{ value ?? '—' }}</template>
            </template>
          </VtDataTable>
          <VtBanner v-for="id in vat?.undeterminable" :key="id" tone="warning" role="alert" class="rep__gap">{{ t('reports.baseUndeterminable', { document: id === '-' ? t('reports.noDocument') : id }) }}</VtBanner>
          <p class="rep__meta rep__pad">
            {{ t('reports.vatVsLedger', { vat: vat?.totalVat, ledger: vat?.ledgerVat }) }}
            <VtBadge :tone="vat?.agrees ? 'success' : 'danger'">{{ vat?.agrees ? t('reports.agrees') : t('reports.differs') }}</VtBadge>
          </p>
        </template>
      </VtCard>

      <!-- Not a VAT base, and never in the table above: its own card. -->
      <VtCard v-if="nonBase?.length" :title="t('reports.nonBaseTitle')" :heading-level="2" :flush="true" :aria-label="t('reports.nonBaseTitle')">
        <VtDataTable :columns="nonBaseColumns" :rows="nonBase" row-key="account" role="region" :aria-label="t('reports.nonBaseTitle')">
          <template #cell="{ row, column, value }">
            <template v-if="column.key === 'kind'">{{ t(`reports.nonBaseKinds.${row.kind}`) }}</template>
            <template v-else>{{ value ?? '—' }}</template>
          </template>
        </VtDataTable>
        <p class="rep__meta rep__pad">{{ t('reports.nonBaseNote') }}</p>
      </VtCard>

      <VtCard :title="t('reports.fiscal')" :heading-level="2" :flush="(fiscal?.length ?? 0) > 0" :aria-label="t('reports.fiscal')">
        <p v-if="!fiscal?.length" class="rep__meta">{{ t('reports.none') }}</p>
        <VtDataTable v-else :columns="fiscalColumns" :rows="fiscal" row-key="number" role="region" :aria-label="t('reports.fiscal')" />
      </VtCard>

      <VtCard :title="t('reports.psp')" :heading-level="2" :flush="runRows.length > 0" :aria-label="t('reports.psp')">
        <p class="rep__meta rep__pad">{{ t('reports.fees', { fees: psp?.fees, chargebacks: psp?.chargebacks }) }}</p>
        <VtDataTable v-if="runRows.length" :columns="runColumns" :rows="runRows" row-key="key" role="region" :aria-label="t('reports.psp')" />
        <p v-else class="rep__meta rep__pad">{{ t('reports.noRuns') }}</p>
        <!-- Not a zero: nothing records a payout yet. -->
        <VtBanner v-if="payout?.status === 'not_available'" tone="info" role="status">{{ t('reports.payoutNotAvailable') }}</VtBanner>
      </VtCard>
    </template>

    <VtModal :open="confirming" :title="t('reports.closeConfirmTitle', { period })" @close="confirming = false">
      <p class="rep__meta">{{ t('reports.closeConfirmBody') }}</p>
      <VtBanner v-if="closeFailed" tone="danger" role="alert">{{ t('reports.closeFailed') }}</VtBanner>
      <div class="rep__row">
        <VtButton variant="ghost" @click="confirming = false">{{ t('reports.cancel') }}</VtButton>
        <VtButton variant="primary" :loading="closing" :disabled="closing" @click="closePeriod">{{ t('reports.closeAction') }}</VtButton>
      </div>
    </VtModal>
  </AdminLayout>
</template>

<style scoped>
.rep__gap {
  margin-block-end: var(--vt-space-4);
}

.rep__periods,
.rep__row {
  display: flex;
  flex-wrap: wrap;
  align-items: center;
  gap: var(--vt-space-2);
  margin-block-end: var(--vt-space-4);
}

.rep__meta {
  margin: 0;
  color: var(--vt-text-tertiary);
  font: var(--vt-type-caption);
}

.rep__pad {
  padding: var(--vt-space-3) var(--vt-space-4);
}
</style>
